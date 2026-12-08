<?php

namespace Plinth\DeckCore\Core\Event;

/**
 * 字段元数据更新事件
 */
class FieldMetadataUpdatedEvent extends Event
{
    public $scopeKey;
    public $fieldKey;
    public $oldMetadata;
    public $newMetadata;

    public function __construct(string $scopeKey, string $fieldKey, $oldMetadata, array $newMetadata)
    {
        parent::__construct();
        $this->scopeKey = $scopeKey;
        $this->fieldKey = $fieldKey;
        $this->oldMetadata = $oldMetadata;
        $this->newMetadata = $newMetadata;
    }
}
