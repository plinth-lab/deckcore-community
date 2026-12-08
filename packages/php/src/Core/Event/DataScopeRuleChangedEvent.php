<?php

namespace Plinth\DeckCore\Core\Event;

/**
 * 数据权限规则变更事件
 */
class DataScopeRuleChangedEvent extends Event
{
    public $featureKey;
    public $dimensionKey;
    public $subjectType;
    public $subjectKey;
    public $oldValues;
    public $newValues;
    public $operator;

    public function __construct(
        string $featureKey,
        string $dimensionKey,
        string $subjectType,
        string $subjectKey,
        $oldValues,
        array $newValues,
        string $operator = ''
    ) {
        parent::__construct();
        $this->featureKey = $featureKey;
        $this->dimensionKey = $dimensionKey;
        $this->subjectType = $subjectType;
        $this->subjectKey = $subjectKey;
        $this->oldValues = $oldValues;
        $this->newValues = $newValues;
        $this->operator = $operator;
    }

    public function getChanges(): array
    {
        return [
            'added' => array_values(array_diff($this->newValues ?? [], $this->oldValues ?? [])),
            'removed' => array_values(array_diff($this->oldValues ?? [], $this->newValues ?? [])),
        ];
    }
}
