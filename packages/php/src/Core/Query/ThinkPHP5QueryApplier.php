<?php

namespace Plinth\DeckCore\Core\Query;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 把标准搜索条件应用到 ThinkPHP5 查询构造器。
 */
class ThinkPHP5QueryApplier
{
    /**
     * 批量应用条件。
     *
     * @param mixed $query TP5 查询构造器或兼容对象。
     * @param array $conditions 标准搜索条件数组。
     * @return mixed 原查询对象。
     */
    public static function apply($query, array $conditions)
    {
        foreach ($conditions as $condition) {
            if (is_array($condition)) {
                self::applyCondition($query, $condition);
            }
        }
        return $query;
    }

    /**
     * 兼容旧方法名。
     *
     * @param mixed $query TP5 查询构造器。
     * @param array $conditions 标准搜索条件数组。
     * @return mixed
     */
    public static function applyConditions($query, array $conditions)
    {
        return self::apply($query, $conditions);
    }

    /**
     * 应用单个条件。
     *
     * @param mixed $query TP5 查询构造器。
     * @param array $condition 查询条件。
     * @return void
     */
    public static function applyCondition($query, array $condition)
    {
        $operator = self::normalizeOperator(DataValue::string($condition, 'operator', DataValue::string($condition, 'op', '=')));
        $value = array_key_exists('value', $condition) ? $condition['value'] : null;
        if ($operator === 'denyAll') {
            $query->where('1', '=', '0');
            return;
        }

        $field = DataValue::string($condition, 'field');
        if ($field === '') {
            return;
        }

        switch ($operator) {
            case 'in':
                $values = self::arrayValue($value);
                if (!$values) {
                    $query->where('1', '=', '0');
                    return;
                }
                self::callOrWhere($query, 'whereIn', $field, $values, 'in');
                return;
            case 'notIn':
                $values = self::arrayValue($value);
                if (!$values) {
                    $query->where('1', '=', '0');
                    return;
                }
                self::callOrWhere($query, 'whereNotIn', $field, $values, 'not in');
                return;
            case 'like':
                self::callOrWhere($query, 'whereLike', $field, $value, 'like');
                return;
            case 'notLike':
                self::callOrWhere($query, 'whereNotLike', $field, $value, 'not like');
                return;
            case 'likeOr':
                self::whereCompoundLike($query, $field, self::arrayValue($value), 'like', 'OR');
                return;
            case 'notLikeOr':
                self::whereCompoundLike($query, $field, self::arrayValue($value), 'not like', 'OR');
                return;
            case 'between':
                self::callOrWhere($query, 'whereBetween', $field, self::arrayValue($value), 'between');
                return;
            case 'dateBetween':
                $values = self::arrayValue($value);
                $query->where($field, '>=', isset($values[0]) ? $values[0] : '');
                $query->where($field, '<', isset($values[1]) ? $values[1] : '');
                return;
            case 'notBetween':
                self::callOrWhere($query, 'whereNotBetween', $field, self::arrayValue($value), 'not between');
                return;
            case 'dateNotBetween':
                $values = self::arrayValue($value);
                $start = isset($values[0]) ? $values[0] : '';
                $end = isset($values[1]) ? $values[1] : '';
                $query->where(function ($nested) use ($field, $start, $end) {
                    $nested->where($field, '<', $start)->whereOr($field, '>=', $end);
                });
                return;
            case 'null':
                if (method_exists($query, 'whereNull')) {
                    $query->whereNull($field);
                } else {
                    $query->where($field, 'null', null);
                }
                return;
            case 'notNull':
                if (method_exists($query, 'whereNotNull')) {
                    $query->whereNotNull($field);
                } else {
                    $query->where($field, 'notnull', null);
                }
                return;
            default:
                $query->where($field, $operator, $value);
                return;
        }
    }

    private static function callOrWhere($query, $method, $field, $value, $fallbackOperator)
    {
        if (method_exists($query, $method)) {
            $query->{$method}($field, $value);
            return;
        }
        $query->where($field, $fallbackOperator, $value);
    }

    private static function whereCompoundLike($query, $field, array $values, $operator, $logic)
    {
        $items = [];
        foreach ($values as $value) {
            if ((string)$value !== '') {
                $items[] = [$operator, $value];
            }
        }
        if (empty($items)) {
            return;
        }
        $items[] = $logic;
        $query->where($field, $items);
    }

    private static function normalizeOperator($operator)
    {
        $normalized = strtolower(trim((string)$operator));
        $map = [
            'eq' => '=',
            'exact' => '=',
            'neq' => '<>',
            'ne' => '<>',
            '!=' => '<>',
            'notin' => 'notIn',
            'not in' => 'notIn',
            'not_in' => 'notIn',
            'not_like' => 'notLike',
            'not like' => 'notLike',
            'likeor' => 'likeOr',
            'like or' => 'likeOr',
            'like_or' => 'likeOr',
            'notlikeor' => 'notLikeOr',
            'not like or' => 'notLikeOr',
            'not_like_or' => 'notLikeOr',
            'notbetween' => 'notBetween',
            'not between' => 'notBetween',
            'not_between' => 'notBetween',
            'datebetween' => 'dateBetween',
            'date between' => 'dateBetween',
            'date_between' => 'dateBetween',
            'datenotbetween' => 'dateNotBetween',
            'date not between' => 'dateNotBetween',
            'date_not_between' => 'dateNotBetween',
            'isnull' => 'null',
            'is null' => 'null',
            'notnull' => 'notNull',
            'not null' => 'notNull',
            'not_null' => 'notNull',
            'is not null' => 'notNull',
            'denyall' => 'denyAll',
            'deny_all' => 'denyAll',
        ];
        if (isset($map[$normalized])) {
            return $map[$normalized];
        }
        if (in_array($operator, ['notIn', 'notLike', 'likeOr', 'notLikeOr', 'notBetween', 'notNull', 'dateBetween', 'dateNotBetween'], true)) {
            return $operator;
        }
        if (in_array($normalized, ['=', '<>', '>', '>=', '<', '<=', 'like', 'in', 'between', 'null'], true)) {
            return $normalized;
        }
        // SearchConditionBuilder already normalizes valid user operators. Reaching this
        // adapter with an unknown value therefore means a malformed policy/condition;
        // fail closed instead of silently widening it to an equality predicate.
        return 'denyAll';
    }

    private static function arrayValue($value)
    {
        if (is_array($value)) {
            return array_values($value);
        }
        if ($value === null || $value === '') {
            return [];
        }
        return [$value];
    }
}
