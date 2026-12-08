<?php
namespace Plinth\DeckCore\php\src\Core\Action;

/** Declares a read-only row-detail action in the page schema. */
class View extends BaseAction
{
    public function __construct($label = null)
    {
        parent::__construct('view', $label ?? '查看');
        $this->config['buttonType'] = 'text';
    }
}
