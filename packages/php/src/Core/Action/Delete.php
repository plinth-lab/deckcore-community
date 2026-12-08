<?php
namespace Plinth\DeckCore\php\src\Core\Action;

/** Declares the conventional row-delete action; authorization still belongs to the endpoint. */
class Delete extends BaseAction
{
    public function __construct($label = null)
    {
        parent::__construct('delete', $label ?? '删除');
        $this->config['buttonType'] = 'text';
        $this->config['confirm'] = '确认删除？';
    }
}
