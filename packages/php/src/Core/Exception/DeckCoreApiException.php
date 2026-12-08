<?php

namespace Plinth\DeckCore\Core\Exception;

/** User-safe API failure carrying a stable code, HTTP status, details and retryability. */
class DeckCoreApiException extends \RuntimeException
{
    private $errorCode;
    private $httpStatus;
    private $details;
    private $retryable;

    public function __construct($errorCode, $message, $httpStatus = 400, array $details = [], $retryable = false)
    {
        parent::__construct((string)$message);
        $this->errorCode = (string)$errorCode;
        $this->httpStatus = max(400, (int)$httpStatus);
        $this->details = $details;
        $this->retryable = (bool)$retryable;
    }

    /**
     * Build a forbidden response with a stable package error code.
     *
     * @param string $message
     * @param string $code
     * @return self
     */
    public static function forbidden($message, $code = 'FORBIDDEN')
    {
        return new self($code, $message, 403);
    }

    public static function validation($message, array $fields = [])
    {
        return new self('VALIDATION_FAILED', $message, 422, ['fields' => $fields], false);
    }

    public function errorCode()
    {
        return $this->errorCode;
    }

    public function httpStatus()
    {
        return $this->httpStatus;
    }

    public function details()
    {
        return $this->details;
    }

    public function retryable()
    {
        return $this->retryable;
    }
}
