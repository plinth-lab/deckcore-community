<?php

namespace Plinth\DeckCore\Core\Form;

/** Builds the nested column contract used by repeatable table-like form controls. */
class StructuredRowsBuilder
{
    private $fields = [];

    public function text($key, $label)
    {
        return $this->addField(StructuredRowField::make('text', $key, $label));
    }

    public function textarea($key, $label)
    {
        return $this->addField(StructuredRowField::make('textarea', $key, $label));
    }

    public function number($key, $label)
    {
        return $this->addField(StructuredRowField::make('number', $key, $label));
    }

    public function select($key, $label)
    {
        return $this->addField(StructuredRowField::make('select', $key, $label));
    }

    public function multiSelect($key, $label)
    {
        return $this->addField(StructuredRowField::make('select', $key, $label)->multiple());
    }

    public function radio($key, $label)
    {
        return $this->addField(StructuredRowField::make('radio', $key, $label));
    }

    public function checkbox($key, $label)
    {
        return $this->addField(StructuredRowField::make('checkbox', $key, $label));
    }

    public function upload($key, $label)
    {
        return $this->addField(StructuredRowField::make('upload', $key, $label));
    }

    public function hidden($key, $label)
    {
        return $this->addField(StructuredRowField::make('hidden', $key, $label));
    }

    private function addField(StructuredRowField $field)
    {
        $this->fields[] = $field;
        return $field;
    }

    public function toArray()
    {
        $fields = [];
        foreach ($this->fields as $field) {
            $fields[] = $field->toArray();
        }
        return $fields;
    }
}
