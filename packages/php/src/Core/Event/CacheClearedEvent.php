<?php

namespace Plinth\DeckCore\Core\Event;

/**
 * 缓存清理事件
 */
class CacheClearedEvent extends Event
{
    public $tags;
    public $keys;
    public $reason;

    public function __construct(array $tags = [], array $keys = [], string $reason = '')
    {
        parent::__construct();
        $this->tags = $tags;
        $this->keys = $keys;
        $this->reason = $reason;
    }
}
