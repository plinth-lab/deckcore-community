<?php
namespace Plinth\DeckCore\php\src\Core\Action;

/** Declares a legacy custom client action without coupling Core to a host controller. */
class Custom extends BaseAction
{
    public function __construct($type, $label)
    {
        parent::__construct($type, $label);
    }

    public function onClick($callback)
    {
        $this->config['onClick'] = $callback;
        return $this;
    }
}
