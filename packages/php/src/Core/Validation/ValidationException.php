<?php

namespace Plinth\DeckCore\Core\Validation;

/** Validation failure carrying field-safe context for a structured API response. */
class ValidationException extends \Exception
{
    private $context;

    public function __construct(string $message, array $context = [], int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->context = $context;
    }

    public function getContext(): array
    {
        return $this->context;
    }

    public function getInvalidValues(): array
    {
        return isset($this->context['invalidValues']) ? $this->context['invalidValues'] : [];
    }

    public function getAllowedValues(): array
    {
        return isset($this->context['allowedValues']) ? $this->context['allowedValues'] : [];
    }

    public function getFieldKey(): string
    {
        return isset($this->context['fieldKey']) ? $this->context['fieldKey'] : '';
    }

    public function getErrors(): array
    {
        return isset($this->context['errors']) ? $this->context['errors'] : [];
    }
}
