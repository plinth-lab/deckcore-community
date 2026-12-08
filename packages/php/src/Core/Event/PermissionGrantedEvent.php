<?php

namespace Plinth\DeckCore\Core\Event;

/**
 * 权限授予事件
 */
class PermissionGrantedEvent extends Event
{
    public $subjectType;
    public $subjectKey;
    public $featureKey;
    public $dimensionKey;
    public $values;
    public $grantedBy;

    public function __construct(
        string $subjectType,
        string $subjectKey,
        string $featureKey,
        string $dimensionKey,
        array $values,
        string $grantedBy = ''
    ) {
        parent::__construct();
        $this->subjectType = $subjectType;
        $this->subjectKey = $subjectKey;
        $this->featureKey = $featureKey;
        $this->dimensionKey = $dimensionKey;
        $this->values = $values;
        $this->grantedBy = $grantedBy;
    }
}
