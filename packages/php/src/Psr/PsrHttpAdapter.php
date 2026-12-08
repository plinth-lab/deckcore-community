<?php

namespace Plinth\DeckCore\Psr;

use Plinth\DeckCore\Core\Http\HttpDispatcher;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;

/**
 * Framework-agnostic PSR-7 / PSR-17 HTTP adapter.
 *
 * Bridges any PSR-7 ServerRequestInterface / ResponseInterface stack (Slim,
 * Symfony PSR-7 bridge, Laravel, Mezzio, Spiral, Nyholm, Guzzle) with
 * DeckCore's RequestContext, ResponseSpec, and HttpDispatcher — using duck-typing
 * so psr/http-message is NOT required as a hard Composer dependency.
 */
class PsrHttpAdapter
{
    /**
     * Convert a PSR-7 ServerRequestInterface into a DeckCore RequestContext.
     *
     * @param object $psrRequest
     * @return RequestContext
     */
    public static function fromServerRequest($psrRequest)
    {
        return RequestContext::fromPsrRequest($psrRequest);
    }

    /**
     * Convert a DeckCore ResponseSpec into a PSR-7 ResponseInterface using a
     * PSR-17 ResponseFactoryInterface (any object with createResponse($status)).
     *
     * @param ResponseSpec $spec
     * @param object $responseFactory PSR-17 ResponseFactoryInterface
     * @return object PSR-7 ResponseInterface
     */
    public static function toPsrResponse(ResponseSpec $spec, $responseFactory)
    {
        if (!is_object($responseFactory) || !method_exists($responseFactory, 'createResponse')) {
            throw new \InvalidArgumentException('PSR-17 response factory must implement createResponse($status).');
        }

        $response = $responseFactory->createResponse($spec->status());
        $headers = $spec->headers();

        if ($spec->type() === ResponseSpec::TYPE_FILE) {
            $path = $spec->filePath();
            if ($path === '' || !is_file($path) || !is_readable($path)) {
                $response = $responseFactory->createResponse(404);
                return $response;
            }
            $headers['Content-Length'] = (string)filesize($path);
        }

        if (method_exists($response, 'withHeader')) {
            foreach ($headers as $name => $value) {
                $response = $response->withHeader((string)$name, (string)$value);
            }
        }

        $body = method_exists($response, 'getBody') ? $response->getBody() : null;
        if (is_object($body) && method_exists($body, 'write')) {
            if ($spec->type() === ResponseSpec::TYPE_STREAM && $spec->streamCallback() !== null) {
                ob_start();
                try {
                    call_user_func($spec->streamCallback());
                    $buffered = ob_get_clean();
                } catch (\Throwable $e) {
                    ob_end_clean();
                    throw $e;
                }
                if (is_string($buffered) && $buffered !== '') {
                    $body->write($buffered);
                }
            } else {
                $rendered = $spec->renderBody();
                if ($rendered !== '') {
                    $body->write($rendered);
                }
            }
        }

        return $response;
    }

    /**
     * Dispatch a PSR-7 ServerRequest through a DeckCore HttpDispatcher and return a PSR-7 Response.
     *
     * @param HttpDispatcher $dispatcher
     * @param object $psrRequest
     * @param object $responseFactory
     * @return object
     */
    public static function handle(HttpDispatcher $dispatcher, $psrRequest, $responseFactory)
    {
        $context = self::fromServerRequest($psrRequest);
        $spec = $dispatcher->dispatch($context);
        return self::toPsrResponse($spec, $responseFactory);
    }

    /**
     * Emit a ResponseSpec directly via native PHP SAPI (standalone PHP without a framework).
     *
     * @param ResponseSpec $spec
     * @return void
     */
    public static function emit(ResponseSpec $spec)
    {
        $spec->sendSapi();
    }
}
