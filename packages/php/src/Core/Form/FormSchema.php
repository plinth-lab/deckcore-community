<?php

namespace Plinth\DeckCore\Core\Form;

/** Serializes a complete modal or embedded form without performing persistence. */
class FormSchema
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
            'layout' => 'modal',
            'sections' => [],
            'edit' => [
                'diffConfirm' => true,
                'conflictPolicy' => 'reject',
            ],
        ];
    }

    public function layout($layout)
    {
        $this->schema['layout'] = $layout;
        return $this;
    }

    public function width($width)
    {
        $this->schema['width'] = (int)$width;
        return $this;
    }

    public function section(Section $section)
    {
        $this->schema['sections'][] = $section->toArray();
        return $this;
    }

    public function diffConfirm($diffApi = '')
    {
        if (is_bool($diffApi)) {
            if (!$diffApi) {
                return $this->disableDiffConfirm();
            }
            $diffApi = '';
        }
        $this->schema['edit'] = [
            'diffConfirm' => true,
            'conflictPolicy' => 'reject',
        ];
        if ($diffApi !== '') {
            $this->schema['edit']['diffApi'] = $diffApi;
        }
        return $this;
    }

    public function disableDiffConfirm()
    {
        $this->schema['edit'] = [
            'diffConfirm' => false,
            'conflictPolicy' => 'reject',
        ];
        return $this;
    }

    public function bulkCreate($templateApi, $previewApi, $commitApi, $permission)
    {
        $this->schema['bulkCreate'] = [
            'enabled' => true,
            'templateApi' => $templateApi,
            'previewApi' => $previewApi,
            'commitApi' => $commitApi,
            'permission' => $permission,
        ];
        return $this;
    }

    public function toArray()
    {
        return $this->schema;
    }
}
