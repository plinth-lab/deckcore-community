<?php
namespace Plinth\DeckCore\php\src\Core\Action;

/** Legacy fluent action base retained for schema compatibility; it never executes business code. */
abstract class BaseAction
{
    protected $type;
    protected $label;
    protected $config = [];

    public function __construct($type, $label = null)
    {
        $this->type = $type;
        $this->label = $label ?? ucfirst($type);
    }

    public function label($label) {
        $this->label = $label;
        return $this;
    }

    public function icon($icon) {
        $this->config['icon'] = $icon;
        return $this;
    }

    public function buttonType($type = 'primary') {
        $this->config['buttonType'] = $type;
        return $this;
    }

    public function confirm($message) {
        $this->config['confirm'] = $message;
        return $this;
    }

    public function permission($permission) {
        $this->config['permission'] = $permission;
        return $this;
    }

    public function toArray()
    {
        return array_merge([
            'type' => $this->type,
            'label' => $this->label
        ], $this->config);
    }

    public static function make($type, $label = null)
    {
        return new static($type, $label);
    }
}
