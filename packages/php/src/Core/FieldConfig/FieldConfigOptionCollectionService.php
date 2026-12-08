<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 已生成查表选项树的请求级组合服务。
 *
 * 该服务只处理完整快照上的 scope 过滤、额外选项合并、搜索和完整结果组合，不访问数据库或缓存；来源快照仍由 TP5 option snapshot service
 * 提供，scope 语义仍由专用 scope service 统一维护。
 */
class FieldConfigOptionCollectionService
{
    /** @var FieldConfigOptionScopeService */
    private $scope;

    /**
     * @param FieldConfigOptionScopeService $scope 选项树 scope 过滤服务。
     */
    public function __construct(?FieldConfigOptionScopeService $scope = null)
    {
        $this->scope = $scope ?: new FieldConfigOptionScopeService();
    }

    /**
     * 在完整选项快照上执行 scope、搜索并一次返回全部选项。
     *
     * @param array $items 来源快照选项。
     * @param array $extraItems 来源和请求附加选项。
     * @param array $params 请求参数。
     * @param array $scopeConditions Subject DataScope 条件。
     * @param string $fieldKey 当前字段标识。
     * @param array $supportedScopeFields 来源支持的 scope 字段。
     * @return array
     */
    public function chunk(
        array $items,
        array $extraItems,
        array $params,
        array $scopeConditions = [],
        $fieldKey = '',
        array $supportedScopeFields = []
    ) {
        // 忽略旧分页参数：授权和搜索后一次返回完整结果，避免客户端缓存截断选项。
        return [
            'items' => $this->snapshot($items, $extraItems, $params, $scopeConditions, $fieldKey, $supportedScopeFields),
            'hasMore' => false,
            'nextCursor' => null,
        ];
    }

    /**
     * 在完整快照上执行授权过滤、搜索和附加选项合并，但不做分页。
     *
     * 供普通及版本化选项接口使用；授权过滤必须发生在返回之前。
     *
     * @param array $items 来源快照选项。
     * @param array $extraItems 附加选项。
     * @param array $params 请求参数。
     * @param array $scopeConditions Subject DataScope 条件。
     * @param string $fieldKey 当前字段标识。
     * @param array $supportedScopeFields 来源支持的 scope 字段。
     * @return array
     */
    public function snapshot(
        array $items,
        array $extraItems,
        array $params,
        array $scopeConditions = [],
        $fieldKey = '',
        array $supportedScopeFields = []
    ) {
        $items = $this->scope->filterItems($items, $scopeConditions, $fieldKey, $supportedScopeFields);
        $extraItems = $this->scope->filterItems($extraItems, $scopeConditions, $fieldKey, [$fieldKey]);
        $items = $this->merge($items, $extraItems);
        $search = $this->searchTerm($params);
        if ($search !== '') {
            $items = $this->filter($items, $search);
        }
        return $this->scope->withoutMetadata($items);
    }

    /**
     * 合并选项并按 value 去重，保留首次出现的条目。
     *
     * @param array $items 主选项。
     * @param array $extraItems 附加选项。
     * @return array
     */
    public function merge(array $items, array $extraItems)
    {
        $seen = [];
        $merged = [];
        foreach (array_merge($items, $extraItems) as $item) {
            if (!is_array($item) || !isset($item['value'])) {
                continue;
            }
            $value = (string)$item['value'];
            if ($value === '' || isset($seen[$value])) {
                continue;
            }
            $seen[$value] = true;
            $merged[] = $item;
        }
        return $merged;
    }

    /**
     * 递归按 value、label 和分组标题匹配搜索词。
     *
     * @param array $items 选项树。
     * @param string $search 搜索词。
     * @return array
     */
    public function filter(array $items, $search)
    {
        $needle = strtolower(trim((string)$search));
        if ($needle === '') {
            return $items;
        }
        $filtered = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $value = isset($item['value']) ? strtolower((string)$item['value']) : '';
            $label = isset($item['label']) ? strtolower((string)$item['label']) : '';
            $matches = strpos($value, $needle) !== false || strpos($label, $needle) !== false;
            if (!isset($item['children']) || !is_array($item['children'])) {
                if ($matches) {
                    $filtered[] = $item;
                }
                continue;
            }
            if ($matches) {
                $filtered[] = $item;
                continue;
            }
            $children = $this->filter($item['children'], $search);
            if (!empty($children)) {
                $item['children'] = $children;
                $filtered[] = $item;
            }
        }
        return $filtered;
    }

    /**
     * @param array $params 请求参数。
     * @return string
     */
    private function searchTerm(array $params)
    {
        $search = isset($params['search'])
            ? (string)$params['search']
            : (isset($params['query']) ? (string)$params['query'] : (isset($params['keyword']) ? (string)$params['keyword'] : ''));
        if (strlen($search) > 100) {
            throw new \InvalidArgumentException('选项搜索词不能超过 100 字节');
        }
        return $search;
    }
}
