<?php

namespace Plinth\DeckCore\Core\Query;

/**
 * 把标准搜索条件编译为 TP5 where 数组。
 */
class ThinkPHP5WhereCompiler
{
    /**
     * 编译 TP5 where 数组。
     *
     * @param array $conditions 标准条件数组。
     * @return array
     */
    public static function compile(array $conditions)
    {
        $where = [];
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $operator = self::normalizeOperator(isset($condition['operator']) ? $condition['operator'] : (isset($condition['op']) ? $condition['op'] : '='));
            if ($operator === 'denyAll') {
                $where[] = ['1', '=', '0'];
                continue;
            }
            if (empty($condition['field'])) {
                continue;
            }
            $field = $condition['field'];
            $value = array_key_exists('value', $condition) ? $condition['value'] : null;
            switch ($operator) {
                case 'likeOr':
                    $where[] = [$field, self::compoundLike($value, 'like')];
                    break;
                case 'notLikeOr':
                    $where[] = [$field, self::compoundLike($value, 'not like')];
                    break;
                case 'notIn':
                    $where[] = [$field, 'not in', array_values((array)$value)];
                    break;
                case 'notLike':
                    $where[] = [$field, 'not like', $value];
                    break;
                case 'notBetween':
                case 'dateNotBetween':
                    $where[] = [$field, 'not between', array_values((array)$value)];
                    break;
                case 'dateBetween':
                    $where[] = [$field, 'between', array_values((array)$value)];
                    break;
                case 'notNull':
                    $where[] = [$field, 'notnull', null];
                    break;
                default:
                    $where[] = [$field, $operator, $value];
                    break;
            }
        }
        return $where;
    }

    /**
     * 编译 TP5 同字段多 LIKE 表达式。
     *
     * @param mixed $value LIKE 值。
     * @param string $operator like/not like。
     * @return array
     */
    private static function compoundLike($value, $operator)
    {
        $items = [];
        foreach ((array)$value as $item) {
            if ((string)$item !== '') {
                $items[] = [$operator, $item];
            }
        }
        $items[] = 'OR';
        return $items;
    }

    /**
     * 操作符归一化为 TP5 where 数组可读形式。
     *
     * @param string $operator 操作符。
     * @return string
     */
    private static function normalizeOperator($operator)
    {
        $map = [
            'not_in' => 'notIn',
            'not_like' => 'notLike',
            'like_or' => 'likeOr',
            'not_like_or' => 'notLikeOr',
            'not_between' => 'notBetween',
            'date_between' => 'dateBetween',
            'date_not_between' => 'dateNotBetween',
            'not_null' => 'notNull',
            'deny_all' => 'denyAll',
        ];
        return isset($map[$operator]) ? $map[$operator] : $operator;
    }
}
