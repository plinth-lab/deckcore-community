<?php

namespace Plinth\DeckCore\Core\Form;

use Plinth\DeckCore\Core\Support\OptionItems;

/** Describes one column inside a repeatable structured-row form value. */
class StructuredRowField
{
    private $schema = [];

    public static function make($type, $key, $label)
    {
        return new self($type, $key, $label);
    }

    public function __construct($type, $key, $label)
    {
        $this->schema = [
            'key' => (string)$key,
            'label' => (string)$label,
            'type' => (string)$type,
        ];
        if ($type === 'textarea') {
            $this->schema['multiline'] = true;
        }
        if ($type === 'number') {
            $this->schema['valueType'] = 'number';
        }
    }

    public function required($required = true)
    {
        $this->schema['required'] = (bool)$required;
        return $this;
    }

    /** Keep a configured row value visible while excluding it from inline editing. */
    public function readonly($readonly = true)
    {
        $this->schema['readonly'] = (bool)$readonly;
        return $this;
    }

    public function storageKey($storageKey = true)
    {
        $this->schema['storageKey'] = (bool)$storageKey;
        return $this;
    }

    public function multiline($multiline = true)
    {
        $this->schema['multiline'] = (bool)$multiline;
        return $this;
    }

    public function complex($complex = true)
    {
        $this->schema['complex'] = (bool)$complex;
        return $this;
    }

    public function storageMode($storageMode)
    {
        $this->schema['storageMode'] = (string)$storageMode;
        return $this;
    }

    public function defaultValue($value)
    {
        $this->schema['defaultValue'] = $value;
        return $this;
    }

    public function valueType($valueType)
    {
        $this->schema['valueType'] = (string)$valueType;
        return $this;
    }

    public function width($width)
    {
        $this->schema['width'] = (int)$width;
        return $this;
    }

    public function height($height)
    {
        if ($height === 'auto') {
            $this->schema['height'] = 'auto';
            return $this;
        }
        $this->schema['height'] = (int)$height;
        return $this;
    }

    public function autoHeight($enabled = true)
    {
        $this->schema['autoHeight'] = (bool)$enabled;
        return $this;
    }

    public function options(array $options)
    {
        $this->schema['options'] = OptionItems::normalize($options);
        return $this;
    }

    public function optionsApi($api)
    {
        $this->schema['optionsApi'] = (string)$api;
        return $this;
    }

    public function dependsOn($fieldKey)
    {
        if (!isset($this->schema['dependsOn'])) {
            $this->schema['dependsOn'] = [];
        }
        $this->schema['dependsOn'][] = (string)$fieldKey;
        return $this;
    }

    public function remoteOnDependencyChange($enabled = true)
    {
        $this->schema['remoteOnDependencyChange'] = (bool)$enabled;
        return $this;
    }

    public function multiple($multiple = true)
    {
        $this->schema['multiple'] = (bool)$multiple;
        return $this;
    }

    public function optionPanelMaxWidth($width)
    {
        $this->schema['optionPanel'] = [
            'maxWidth' => max(120, (int)$width),
        ];
        return $this;
    }

    public function freeInput($freeInput = true)
    {
        $this->schema['freeInput'] = (bool)$freeInput;
        return $this;
    }

    public function treeDefaultExpandedKeys(array $keys)
    {
        if (!isset($this->schema['tree']) || !is_array($this->schema['tree'])) {
            $this->schema['tree'] = [];
        }
        $this->schema['tree']['defaultExpandedKeys'] = array_values($keys);
        return $this;
    }

    public function treeDefaultExpandAll($enabled = true)
    {
        if (!isset($this->schema['tree']) || !is_array($this->schema['tree'])) {
            $this->schema['tree'] = [];
        }
        $this->schema['tree']['defaultExpandAll'] = (bool)$enabled;
        return $this;
    }

    public function visibleWhen(array $conditions, $logic = 'and')
    {
        $this->schema['visibleWhen'] = [
            'logic' => $logic === 'or' ? 'or' : 'and',
            'conditions' => array_values($conditions),
        ];
        return $this;
    }

    public function clearWhenHidden($clearWhenHidden = true)
    {
        $this->schema['clearWhenHidden'] = (bool)$clearWhenHidden;
        return $this;
    }

    public function toArray()
    {
        return $this->schema;
    }
}
