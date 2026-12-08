<?php

namespace Plinth\DeckCore\Core\Sql;

/**
 * 把标准搜索条件编译为 SQL + bindings。
 */
class SearchSqlBindingCompiler
{
    /**
     * SQL 转义工具。
     *
     * @var SqlQuoter
     */
    private $quoter;

    /**
     * @param SqlDialect|string $dialect SQL 方言。
     */
    public function __construct($dialect = 'mysql')
    {
        $this->quoter = new SqlQuoter($dialect);
    }

    /**
     * 创建编译器。
     *
     * @param string $dialect SQL 方言。
     * @return self
     */
    public static function forDialect($dialect)
    {
        return new self($dialect);
    }

    /**
     * 编译 SQL 和 bindings。
     *
     * @param array $conditions 标准条件数组。
     * @return array sql、bindings。
     */
    public function compile(array $conditions)
    {
        $sql = [];
        $bindings = [];
        foreach ($conditions as $condition) {
            $part = $this->compileCondition($condition);
            if ($part['sql'] === '') {
                continue;
            }
            $sql[] = '(' . $part['sql'] . ')';
            $bindings = array_merge($bindings, $part['bindings']);
        }
        return [
            'sql' => implode(' and ', $sql),
            'bindings' => $bindings,
        ];
    }

    /**
     * 编译单个条件。
     *
     * @param array $condition 标准条件。
     * @return array sql、bindings。
     */
    private function compileCondition(array $condition)
    {
        $operator = isset($condition['operator']) ? $condition['operator'] : (isset($condition['op']) ? $condition['op'] : '=');
        if ($operator === 'denyAll') {
            return ['sql' => '1 = 0', 'bindings' => []];
        }

        $field = $this->quoter->identifier(isset($condition['field']) ? $condition['field'] : '');
        if ($field === '') {
            return ['sql' => '', 'bindings' => []];
        }
        $value = array_key_exists('value', $condition) ? $condition['value'] : null;

        switch ($operator) {
            case 'in':
                return $this->inCondition($field, (array)$value, 'in');
            case 'notIn':
            case 'not_in':
                return $this->inCondition($field, (array)$value, 'not in');
            case 'like':
                return ['sql' => $field . ' like ?', 'bindings' => [$value]];
            case 'notLike':
            case 'not_like':
                return ['sql' => $field . ' not like ?', 'bindings' => [$value]];
            case 'likeOr':
            case 'like_or':
                return $this->compoundLike($field, (array)$value, 'like', 'or');
            case 'notLikeOr':
            case 'not_like_or':
                return $this->compoundLike($field, (array)$value, 'not like', 'or');
            case 'between':
                $values = array_values((array)$value);
                return ['sql' => $field . ' between ? and ?', 'bindings' => [isset($values[0]) ? $values[0] : '', isset($values[1]) ? $values[1] : '']];
            case 'dateBetween':
            case 'date_between':
                $values = array_values((array)$value);
                return ['sql' => '(' . $field . ' >= ? and ' . $field . ' < ?)', 'bindings' => [isset($values[0]) ? $values[0] : '', isset($values[1]) ? $values[1] : '']];
            case 'notBetween':
            case 'not_between':
                $values = array_values((array)$value);
                return ['sql' => $field . ' not between ? and ?', 'bindings' => [isset($values[0]) ? $values[0] : '', isset($values[1]) ? $values[1] : '']];
            case 'dateNotBetween':
            case 'date_not_between':
                $values = array_values((array)$value);
                return ['sql' => '(' . $field . ' < ? or ' . $field . ' >= ?)', 'bindings' => [isset($values[0]) ? $values[0] : '', isset($values[1]) ? $values[1] : '']];
            case 'null':
                return ['sql' => $field . ' is null', 'bindings' => []];
            case 'notNull':
            case 'not_null':
                return ['sql' => $field . ' is not null', 'bindings' => []];
            case '<>':
            case '!=':
            case 'not_equal':
                return ['sql' => $field . ' <> ?', 'bindings' => [$value]];
            case '>':
            case '>=':
            case '<':
            case '<=':
            case '=':
                return ['sql' => $field . ' ' . $operator . ' ?', 'bindings' => [$value]];
            default:
                return ['sql' => $field . ' = ?', 'bindings' => [$value]];
        }
    }

    /**
     * 编译 IN 条件。
     *
     * @param string $field 字段 SQL。
     * @param array $values 值列表。
     * @param string $operator in/not in。
     * @return array
     */
    private function inCondition($field, array $values, $operator)
    {
        $values = array_values(array_filter($values, [$this, 'notEmptyValue']));
        if (empty($values)) {
            return ['sql' => '1 = 0', 'bindings' => []];
        }
        return [
            'sql' => $field . ' ' . $operator . ' (' . implode(',', array_fill(0, count($values), '?')) . ')',
            'bindings' => $values,
        ];
    }

    /**
     * 编译多值 LIKE 条件。
     *
     * @param string $field 字段 SQL。
     * @param array $values LIKE 值。
     * @param string $operator like/not like。
     * @param string $logic or/and。
     * @return array
     */
    private function compoundLike($field, array $values, $operator, $logic)
    {
        $items = [];
        $bindings = [];
        foreach ($values as $value) {
            if ((string)$value === '') {
                continue;
            }
            $items[] = $field . ' ' . $operator . ' ?';
            $bindings[] = $value;
        }
        return [
            'sql' => empty($items) ? '' : '(' . implode(' ' . $logic . ' ', $items) . ')',
            'bindings' => $bindings,
        ];
    }

    /**
     * 判断值是否非空。
     *
     * @param mixed $value 原始值。
     * @return bool
     */
    private function notEmptyValue($value)
    {
        return $value !== '' && $value !== null;
    }
}
