<?php

namespace Plinth\DeckCore\Core\Event\Listeners;

use Plinth\DeckCore\Core\Event\SchemaUpdatedEvent;
use Plinth\DeckCore\Core\Event\DataScopeRuleChangedEvent;
use Plinth\DeckCore\Core\Event\FieldMetadataUpdatedEvent;
use Plinth\DeckCore\Core\Cache\CacheManagerInterface;

/**
 * 缓存清理监听器
 *
 * 监听配置变更事件，自动清理相关缓存
 */
class ClearCacheListener
{
    private $cache;

    public function __construct(CacheManagerInterface $cache)
    {
        $this->cache = $cache;
    }

    /**
     * 处理 Schema 更新事件
     */
    public function handleSchemaUpdated(SchemaUpdatedEvent $event)
    {
        // 清理该 feature 的所有选项缓存
        $this->cache->tags(['options', $event->featureKey])->flush();
    }

    /**
     * 处理数据权限规则变更事件
     */
    public function handleDataScopeRuleChanged(DataScopeRuleChangedEvent $event)
    {
        // 清理该 feature 和维度的缓存
        $this->cache->tags([
            'options',
            $event->featureKey,
            $event->dimensionKey,
        ])->flush();
    }

    /**
     * 处理字段元数据更新事件
     */
    public function handleFieldMetadataUpdated(FieldMetadataUpdatedEvent $event)
    {
        // 清理元数据缓存
        $this->cache->tags(['metadata', $event->scopeKey])->flush();
    }
}

/**
 * 审计日志监听器
 *
 * 记录所有配置变更操作
 */
class AuditLogListener
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * 处理 Schema 更新事件
     */
    public function handleSchemaUpdated(SchemaUpdatedEvent $event)
    {
        $this->log([
            'action' => 'schema_updated',
            'feature_key' => $event->featureKey,
            'config_key' => $event->configKey,
            'changes' => $this->diffArrays($event->oldSchema, $event->newSchema),
            'occurred_at' => date('Y-m-d H:i:s', $event->occurredAt),
        ]);
    }

    /**
     * 处理数据权限规则变更事件
     */
    public function handleDataScopeRuleChanged(DataScopeRuleChangedEvent $event)
    {
        $this->log([
            'action' => 'data_scope_rule_changed',
            'feature_key' => $event->featureKey,
            'dimension_key' => $event->dimensionKey,
            'subject' => $event->subjectType . ':' . $event->subjectKey,
            'changes' => $event->getChanges(),
            'operator' => $event->operator,
            'occurred_at' => date('Y-m-d H:i:s', $event->occurredAt),
        ]);
    }

    /**
     * 记录日志
     */
    private function log(array $data)
    {
        if (!$this->db) {
            return;
        }

        try {
            $this->db->table('flowdesk_audit_log')->insert([
                'action' => $data['action'],
                'feature_key' => isset($data['feature_key']) ? $data['feature_key'] : '',
                'subject' => isset($data['subject']) ? $data['subject'] : '',
                'changes_json' => json_encode($data['changes'] ?? []),
                'operator' => isset($data['operator']) ? $data['operator'] : '',
                'occurred_at' => $data['occurred_at'],
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Exception $e) {
            error_log('Failed to write audit log: ' . $e->getMessage());
        }
    }

    /**
     * 比较数组差异
     */
    private function diffArrays($old, $new): array
    {
        if ($old === null) {
            return ['type' => 'created', 'new' => $new];
        }

        if ($new === null) {
            return ['type' => 'deleted', 'old' => $old];
        }

        $added = array_diff_key($new, $old);
        $removed = array_diff_key($old, $new);
        $modified = [];

        foreach ($new as $key => $value) {
            if (isset($old[$key]) && $old[$key] !== $value) {
                $modified[$key] = ['old' => $old[$key], 'new' => $value];
            }
        }

        return [
            'type' => 'modified',
            'added' => $added,
            'removed' => $removed,
            'modified' => $modified,
        ];
    }
}

/**
 * 通知监听器
 *
 * 发送权限变更通知
 */
class NotificationListener
{
    private $notificationService;

    public function __construct($notificationService = null)
    {
        $this->notificationService = $notificationService;
    }

    /**
     * 处理权限授予事件
     */
    public function handlePermissionGranted($event)
    {
        if (!$this->notificationService) {
            return;
        }

        $message = sprintf(
            '您已获得 %s 的 %s 权限（%s）',
            $event->featureKey,
            $event->dimensionKey,
            implode(', ', $event->values)
        );

        $this->notificationService->send($event->subjectKey, [
            'title' => '权限变更通知',
            'content' => $message,
            'type' => 'permission_granted',
        ]);
    }

    /**
     * 处理权限撤销事件
     */
    public function handlePermissionRevoked($event)
    {
        if (!$this->notificationService) {
            return;
        }

        $message = sprintf(
            '您的 %s 的 %s 权限已被撤销（%s）',
            $event->featureKey,
            $event->dimensionKey,
            implode(', ', $event->values)
        );

        $this->notificationService->send($event->subjectKey, [
            'title' => '权限变更通知',
            'content' => $message,
            'type' => 'permission_revoked',
        ]);
    }
}

/**
 * 统计监听器
 *
 * 更新统计数据
 */
class StatisticsListener
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * 处理权限授予事件
     */
    public function handlePermissionGranted($event)
    {
        $this->increment('permission_grants', [
            'feature_key' => $event->featureKey,
            'dimension_key' => $event->dimensionKey,
        ]);
    }

    /**
     * 处理权限撤销事件
     */
    public function handlePermissionRevoked($event)
    {
        $this->increment('permission_revocations', [
            'feature_key' => $event->featureKey,
            'dimension_key' => $event->dimensionKey,
        ]);
    }

    /**
     * 增加计数
     */
    private function increment(string $metric, array $tags = [])
    {
        if (!$this->db) {
            return;
        }

        try {
            $key = $metric . ':' . json_encode($tags);

            $this->db->table('flowdesk_statistics')->insert([
                'metric' => $metric,
                'tags_json' => json_encode($tags),
                'count' => 1,
                'date' => date('Y-m-d'),
                'created_at' => date('Y-m-d H:i:s'),
            ], true); // upsert
        } catch (\Exception $e) {
            error_log('Failed to update statistics: ' . $e->getMessage());
        }
    }
}
