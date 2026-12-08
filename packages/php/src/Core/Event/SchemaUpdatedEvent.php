<?php

namespace Plinth\DeckCore\Core\Event;

/**
 * Schema 更新事件
 */
class SchemaUpdatedEvent extends Event
{
    public $featureKey;
    public $configKey;
    public $oldSchema;
    public $newSchema;

    public function __construct(string $featureKey, string $configKey, $oldSchema, array $newSchema)
    {
        parent::__construct();
        $this->featureKey = $featureKey;
        $this->configKey = $configKey;
        $this->oldSchema = $oldSchema;
        $this->newSchema = $newSchema;
    }
}
