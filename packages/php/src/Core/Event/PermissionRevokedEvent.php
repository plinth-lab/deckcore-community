<?php

namespace Plinth\DeckCore\Core\Event;

/**
 * 权限撤销事件
 */
class PermissionRevokedEvent extends Event
{
    public $subjectType;
    public $subjectKey;
    public $featureKey;
    public $dimensionKey;
    public $values;
    public $revokedBy;

    public function __construct(
        string $subjectType,
        string $subjectKey,
        string $featureKey,
        string $dimensionKey,
        array $values,
        string $revokedBy = ''
    ) {
        parent::__construct();
        $this->subjectType = $subjectType;
        $this->subjectKey = $subjectKey;
        $this->featureKey = $featureKey;
        $this->dimensionKey = $dimensionKey;
        $this->values = $values;
        $this->revokedBy = $revokedBy;
    }
}
