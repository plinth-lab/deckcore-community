<?php

namespace Plinth\DeckCore\Core\Event;

/**
 * 事件调度器
 *
 * 用于发布和监听事件，实现解耦和自动化
 */
class EventDispatcher
{
    /**
     * 事件监听器
     * ['EventClass' => [callable, callable, ...]]
     */
    private $listeners = [];

    /**
     * 全局监听器（监听所有事件）
     */
    private $globalListeners = [];

    /**
     * 注册事件监听器
     *
     * @param string $eventClass 事件类名
     * @param callable $listener 监听器回调
     * @param int $priority 优先级（数字越大优先级越高）
     */
    public function listen(string $eventClass, callable $listener, int $priority = 0)
    {
        if (!isset($this->listeners[$eventClass])) {
            $this->listeners[$eventClass] = [];
        }

        $this->listeners[$eventClass][] = [
            'callback' => $listener,
            'priority' => $priority,
        ];

        // 按优先级排序
        usort($this->listeners[$eventClass], function ($a, $b) {
            return $b['priority'] - $a['priority'];
        });
    }

    /**
     * 注册全局监听器（监听所有事件）
     *
     * @param callable $listener 监听器回调
     */
    public function listenAll(callable $listener)
    {
        $this->globalListeners[] = $listener;
    }

    /**
     * 发布事件
     *
     * @param object $event 事件对象
     */
    public function dispatch($event)
    {
        $eventClass = get_class($event);

        // 调用全局监听器
        foreach ($this->globalListeners as $listener) {
            try {
                $listener($event);
            } catch (\Throwable $e) {
                $this->handleListenerError($e, $eventClass);
            }
        }

        // 调用特定事件监听器
        if (isset($this->listeners[$eventClass])) {
            foreach ($this->listeners[$eventClass] as $listenerItem) {
                try {
                    $listenerItem['callback']($event);
                } catch (\Throwable $e) {
                    $this->handleListenerError($e, $eventClass);
                }
            }
        }

        // 调用父类监听器
        $this->dispatchToParents($event);
    }

    /**
     * 发布到父类监听器
     */
    private function dispatchToParents($event)
    {
        $eventClass = get_class($event);
        $parentClass = get_parent_class($event);

        while ($parentClass !== false) {
            if (isset($this->listeners[$parentClass])) {
                foreach ($this->listeners[$parentClass] as $listenerItem) {
                    try {
                        $listenerItem['callback']($event);
                    } catch (\Throwable $e) {
                        $this->handleListenerError($e, $eventClass);
                    }
                }
            }
            $parentClass = get_parent_class($parentClass);
        }
    }

    /**
     * 移除监听器
     *
     * @param string $eventClass 事件类名
     */
    public function forget(string $eventClass)
    {
        unset($this->listeners[$eventClass]);
    }

    /**
     * 检查是否有监听器
     *
     * @param string $eventClass 事件类名
     * @return bool
     */
    public function hasListeners(string $eventClass): bool
    {
        return isset($this->listeners[$eventClass]) && !empty($this->listeners[$eventClass]);
    }

    /**
     * 获取所有监听器
     *
     * @param string|null $eventClass 事件类名（null表示全部）
     * @return array
     */
    public function getListeners($eventClass = null): array
    {
        if ($eventClass === null) {
            return $this->listeners;
        }

        return isset($this->listeners[$eventClass]) ? $this->listeners[$eventClass] : [];
    }

    /**
     * 清空所有监听器
     */
    public function flush()
    {
        $this->listeners = [];
        $this->globalListeners = [];
    }

    /**
     * 处理监听器错误
     */
    private function handleListenerError(\Throwable $e, string $eventClass)
    {
        // 记录错误日志（可以根据需要实现）
        error_log(sprintf(
            'Event listener error for %s: %s in %s:%d',
            $eventClass,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));
    }
}
