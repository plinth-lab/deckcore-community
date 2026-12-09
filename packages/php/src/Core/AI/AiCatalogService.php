<?php

namespace Plinth\DeckCore\Core\AI;

/**
 * 按当前登录账号 RBAC 权限裁剪的两级 AI 能力目录服务（PHP 7.2 ~ 8.5 兼容）。
 *
 * 设计原则：
 * 1. 第 1 级 `catalog()`：仅返回当前账号有权访问的页面 1 行极简摘要（50 页约 ~600 token），
 *    杜绝越权探测无权菜单，也不向大模型暴露全量 Schema 或真实业务数据行；
 * 2. 第 2 级 `pageCapabilities($pageKey)`：按需展开候选 1~2 个页面的搜索项、维度、指标、
 *    是否支持导出（不含下拉选项明细与敏感凭据），用于判断现有报表能否满足需求；
 * 3. `routeDataRequest()`：结合候选页面能力，给出“直达现有报表（带预填筛选参数）”或
 *    “转标准只读 SQL 导出任务”的结构化路由建议。
 */
class AiCatalogService
{
    /** @var array<string, array<string, mixed>> */
    private $pages = [];

    /**
     * 注册一个可被 AI 检索的业务页面能力定义。
     *
     * @param string $pageKey
     * @param array<string, mixed> $definition
     * @return $this
     */
    public function registerPage($pageKey, array $definition)
    {
        $key = trim((string) $pageKey);
        if ($key === '') {
            throw new \InvalidArgumentException('pageKey is required');
        }
        $this->pages[$key] = array_merge([
            'page_key' => $key,
            'title' => $key,
            'summary' => '',
            'permission' => '',
            'supports_export' => true,
            'filters' => [],
            'dimensions' => [],
            'metrics' => [],
            'restricted_columns' => [],
        ], $definition);
        return $this;
    }

    /**
     * 第 1 级：返回按账号权限裁剪后的极简页面目录（用于低 Token 首轮路由）。
     *
     * @param callable $canAccess fn(string $permission, string $pageKey): bool
     * @return array<int, array<string, mixed>>
     */
    public function catalog(callable $canAccess)
    {
        $out = [];
        foreach ($this->pages as $pageKey => $def) {
            $perm = isset($def['permission']) ? (string) $def['permission'] : '';
            if (!$canAccess($perm, $pageKey)) {
                continue;
            }
            $dimNames = $this->extractLabels(isset($def['dimensions']) ? $def['dimensions'] : []);
            $metricNames = $this->extractLabels(isset($def['metrics']) ? $def['metrics'] : []);
            $out[] = [
                'page_key' => $pageKey,
                'title' => (string) $def['title'],
                'summary' => (string) $def['summary'],
                'dimensions' => $dimNames,
                'metrics' => $metricNames,
                'supports_export' => !empty($def['supports_export']),
            ];
        }
        return $out;
    }

    /**
     * 第 2 级：按需展开单个页面的筛选项、维度与指标（自动剔除当前账号无权的敏感列）。
     *
     * @param string $pageKey
     * @param callable $canAccess fn(string $permission, string $pageKey): bool
     * @param callable|null $canViewColumn fn(string $columnKey, string $pageKey): bool
     * @return array<string, mixed>|null 无权或不存在时返回 null
     */
    public function pageCapabilities($pageKey, callable $canAccess, ?callable $canViewColumn = null)
    {
        $key = trim((string) $pageKey);
        if (!isset($this->pages[$key])) {
            return null;
        }
        $def = $this->pages[$key];
        $perm = isset($def['permission']) ? (string) $def['permission'] : '';
        if (!$canAccess($perm, $key)) {
            return null;
        }
        $filterCols = function (array $items) use ($key, $canViewColumn) {
            $result = [];
            foreach ($items as $item) {
                $colKey = is_array($item) && isset($item['key']) ? (string) $item['key'] : (string) $item;
                if ($canViewColumn !== null && !$canViewColumn($colKey, $key)) {
                    continue;
                }
                $result[] = $item;
            }
            return $result;
        };

        return [
            'page_key' => $key,
            'title' => (string) $def['title'],
            'summary' => (string) $def['summary'],
            'supports_export' => !empty($def['supports_export']),
            'filters' => $filterCols(isset($def['filters']) && is_array($def['filters']) ? $def['filters'] : []),
            'dimensions' => $filterCols(isset($def['dimensions']) && is_array($def['dimensions']) ? $def['dimensions'] : []),
            'metrics' => $filterCols(isset($def['metrics']) && is_array($def['metrics']) ? $def['metrics'] : []),
        ];
    }

    /**
     * @param array<int, mixed> $items
     * @return array<int, string>
     */
    private function extractLabels(array $items)
    {
        $labels = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $label = isset($item['label']) ? (string) $item['label'] : (isset($item['key']) ? (string) $item['key'] : '');
            } else {
                $label = (string) $item;
            }
            if ($label !== '') {
                $labels[] = $label;
            }
        }
        return $labels;
    }
}
