<?php

namespace Plinth\DeckCore\Core\Form;

/** Groups form fields for display; visibility and validation remain field-level contracts. */
class Section
{
    private $schema = [];

    public static function make($key, $title)
    {
        return new self($key, $title);
    }

    public function __construct($key, $title)
    {
        $this->schema = [
            'key' => $key,
            'title' => $title,
            'fields' => [],
        ];
    }

    public function field(Field $field)
    {
        $this->schema['fields'][] = $field->toArray();
        return $this;
    }

    public function toArray()
    {
        return $this->schema;
    }
}
