<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/** Carries all user-correctable field-configuration errors in one response. */
class FieldConfigValidationException extends \InvalidArgumentException
{
    private $errors;

    public function __construct(array $errors)
    {
        $message = 'DeckCore field config validation failed';
        foreach ($errors as $error) {
            if (is_array($error)) {
                $error = reset($error);
            }
            if ((string)$error !== '') {
                $message = (string)$error;
                break;
            }
        }
        parent::__construct($message);
        $this->errors = $errors;
    }

    public function errors()
    {
        return $this->errors;
    }
}
