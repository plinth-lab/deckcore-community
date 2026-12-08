<?php

namespace Plinth\DeckCore\Core\Sql;

/**
 * 把标准搜索条件编译为报表友好的 SQL 条件片段数组。
 */
class SearchSqlArrayCompiler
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
     * 编译 SQL 条件片段数组。
     *
     * @param array $conditions 标准条件数组。
     * @return array key => SQL 片段。
     */
    public function compile(array $conditions)
    {
        $items = [];
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $key = isset($condition['key']) ? (string)$condition['key'] : (isset($condition['field']) ? (string)$condition['field'] : '');
            $sql = $this->compileCondition($condition);
            if ($key !== '' && $sql !== '') {
                $items[$key] = $sql;
            }
        }
        return $items;
    }

    /**
     * 编译单个条件。
     *
     * @param array $condition 标准条件。
     * @return string
     */
    private function compileCondition(array $condition)
    {
        $operator = isset($condition['operator']) ? $condition['operator'] : (isset($condition['op']) ? $condition['op'] : '=');
        if ($operator === 'denyAll') {
            return '1 = 0';
        }

        $field = $this->quoter->identifier(isset($condition['field']) ? $condition['field'] : '');
        if ($field === '') {
            return '';
        }
        $value = array_key_exists('value', $condition) ? $condition['value'] : null;

        switch ($operator) {
            case 'in':
                return $field . ' in ' . $this->inList((array)$value);
            case 'notIn':
            case 'not_in':
                return $field . ' not in ' . $this->inList((array)$value);
            case 'like':
                return $field . ' like ' . $this->quoter->likeValue($value);
            case 'notLike':
            case 'not_like':
                return $field . ' not like ' . $this->quoter->likeValue($value);
            case 'likeOr':
            case 'like_or':
                return $this->compoundLike($field, (array)$value, 'like', 'or');
            case 'notLikeOr':
            case 'not_like_or':
                return $this->compoundLike($field, (array)$value, 'not like', 'or');
            case 'between':
                $values = array_values((array)$value);
                return $field . ' between ' . $this->quoter->value(isset($values[0]) ? $values[0] : '') . ' and ' . $this->quoter->value(isset($values[1]) ? $values[1] : '');
            case 'dateBetween':
            case 'date_between':
                $values = array_values((array)$value);
                return '(' . $field . ' >= ' . $this->quoter->value(isset($values[0]) ? $values[0] : '')
                    . ' and ' . $field . ' < ' . $this->quoter->value(isset($values[1]) ? $values[1] : '') . ')';
            case 'notBetween':
            case 'not_between':
                $values = array_values((array)$value);
                return $field . ' not between ' . $this->quoter->value(isset($values[0]) ? $values[0] : '') . ' and ' . $this->quoter->value(isset($values[1]) ? $values[1] : '');
            case 'dateNotBetween':
            case 'date_not_between':
                $values = array_values((array)$value);
                return '(' . $field . ' < ' . $this->quoter->value(isset($values[0]) ? $values[0] : '')
                    . ' or ' . $field . ' >= ' . $this->quoter->value(isset($values[1]) ? $values[1] : '') . ')';
            case 'null':
                return $field . ' is null';
            case 'notNull':
            case 'not_null':
                return $field . ' is not null';
            case '<>':
            case '!=':
            case 'not_equal':
                return $field . ' <> ' . $this->quoter->value($value);
            case '>':
            case '>=':
            case '<':
            case '<=':
            case '=':
                return $field . ' ' . $operator . ' ' . $this->quoter->value($value);
            default:
                return $field . ' = ' . $this->quoter->value($value);
        }
    }

    /**
     * 编译 IN 列表。
     *
     * @param array $values 值列表。
     * @return string
     */
    private function inList(array $values)
    {
        $quoted = [];
        foreach ($values as $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $quoted[] = $this->quoter->value($value);
        }
        if (empty($quoted)) {
            $quoted[] = "''";
        }
        return '(' . implode(',', $quoted) . ')';
    }

    /**
     * 编译多值 LIKE 条件。
     *
     * @param string $field 字段 SQL。
     * @param array $values LIKE 值。
     * @param string $operator like/not like。
     * @param string $logic or/and。
     * @return string
     */
    private function compoundLike($field, array $values, $operator, $logic)
    {
        $items = [];
        foreach ($values as $value) {
            if ((string)$value !== '') {
                $items[] = $field . ' ' . $operator . ' ' . $this->quoter->likeValue($value);
            }
        }
        return empty($items) ? '' : '(' . implode(' ' . $logic . ' ', $items) . ')';
    }
}
