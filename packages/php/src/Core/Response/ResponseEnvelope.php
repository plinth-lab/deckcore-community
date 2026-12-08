<?php

namespace Plinth\DeckCore\Core\Response;

/** Stable API envelope shared by host adapters and the Vue runtime. */
class ResponseEnvelope
{
    private $payload = [];

    public static function success(array $data = [], $message = 'ok', $traceId = '')
    {
        return new self(1, $message, $data, [], $traceId);
    }

    public static function error($message, array $extra = [], $traceId = '')
    {
        return new self(0, $message, [], $extra, $traceId);
    }

    public static function failure($errorCode, $message, array $details = [], $retryable = false, $traceId = '')
    {
        return new self(0, $message, [], [
            'error' => array_merge([
                'code' => (string)$errorCode,
                'retryable' => (bool)$retryable,
            ], $details),
        ], $traceId);
    }

    public function __construct($code, $message, array $data = [], array $extra = [], $traceId = '')
    {
        $this->payload = [
            'ret' => (int)$code,
            'msg' => $message,
            'content' => $data,
        ];


        foreach ($extra as $key => $value) {
            $this->payload[$key] = $value;
        }

        if ($traceId !== '') {
            $this->payload['traceId'] = $traceId;
        }
    }

    public function toArray()
    {
        return $this->payload;
    }
}
