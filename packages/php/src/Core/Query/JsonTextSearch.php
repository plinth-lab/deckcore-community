<?php

namespace Plinth\DeckCore\Core\Query;

use Plinth\DeckCore\Core\Search\SearchConditionBuilder;

/**
 * 在 MySQL 5.6 上按整列文本搜索 JSON 容器，不解析或校验 JSON。
 *
 * 例如 JsonTextSearch::apply($query, $params, 'plat', 'hw_channel_config', 'plat')。
 * 当前可能命中其他键或无效 JSON；将来改为路径查询前必须确认这一行为变化。
 */
class JsonTextSearch
{
    /**
     * 使用框架筛选协议和 TP5 参数绑定应用搜索，不处理行权限。
     * 普通输入和结构化等值使用包含匹配；其他结构化操作符保留框架语义。
     *
     * @param mixed $query TP5 查询构造器。
     * @param array $params 原始及结构化筛选参数。
     * @param string $requestKey 页面筛选键。
     * @param string $container JSON 文本列名，由服务端固定提供。
     * @param string $jsonKey JSON 子键，由服务端固定提供，当前文本策略不限定子键。
     * @return mixed 原查询对象。
     * @throws \InvalidArgumentException 标识符不合法时拒绝编译。
     */
    public static function apply($query, array $params, $requestKey, $container, $jsonKey)
    {
        foreach ([$requestKey, $container, $jsonKey] as $identifier) {
            if (!is_string($identifier) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier)) {
                throw new \InvalidArgumentException('Invalid JSON search identifier.');
            }
        }

        $builder = new SearchConditionBuilder([[
            'key' => $requestKey, 'field' => $container, 'type' => 'text',
            'match' => ['operator' => 'like', 'likeMode' => 'contains'],
        ]]);
        foreach ($builder->build($params) as $condition) {
            // Select filters send equality; the 5.6 text strategy still uses contains.
            if ($condition['operator'] === '=') {
                if (!is_scalar($condition['value'])) {
                    throw new \InvalidArgumentException('Invalid JSON search value.');
                }
                $condition['operator'] = 'like';
                $condition['value'] = '%' . $condition['value'] . '%';
            }
            ThinkPHP5QueryApplier::applyCondition($query, $condition);
        }
        return $query;
    }
}
