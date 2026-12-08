<?php
namespace Plinth\DeckCore\php\src\Core\Action;

/** Declares the conventional row-edit action in the serialized page schema. */
class Edit extends BaseAction
{
    public function __construct($label = null)
    {
        parent::__construct('edit', $label ?? '编辑');
        $this->config['buttonType'] = 'text';
    }
}
