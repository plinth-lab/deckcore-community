<?php

namespace Plinth\DeckCore\Core\Event;

/**
 * 事件基类
 */
abstract class Event
{
    /**
     * 事件发生时间
     */
    public $occurredAt;

    public function __construct()
    {
        $this->occurredAt = time();
    }

    /**
     * 转换为数组
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
