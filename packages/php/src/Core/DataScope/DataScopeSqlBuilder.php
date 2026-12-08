<?php

namespace Plinth\DeckCore\Core\DataScope;

/** Compiles resolved scope conditions into parameterized SQL fragments; it never trusts raw values. */
class DataScopeSqlBuilder
{
    public static function build(array $conditions)
    {
        $where = [];
        $bindings = [];

        foreach ($conditions as $condition) {
            $operator = isset($condition['operator']) ? (string)$condition['operator'] : 'in';
            if ($operator === 'denyAll') {
                $where[] = '(1 = 0)';
                continue;
            }
            if (!in_array($operator, ['=', 'in', 'notIn'], true)) {
                $where[] = '(1 = 0)';
                continue;
            }

            $field = isset($condition['field']) ? (string)$condition['field'] : '';
            $values = isset($condition['values']) && is_array($condition['values']) ? array_values($condition['values']) : [];
            if ($field === '' || $values === []) {
                $where[] = '(1 = 0)';
                continue;
            }

            $dimension = isset($condition['dimension']) ? (string)$condition['dimension'] : 'scope';
            $safeField = self::quoteField($field);
            $bindingPrefix = 'fd_scope_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $dimension);

            if ($operator === '=') {
                $key = $bindingPrefix . '_0';
                $where[] = '(' . $safeField . ' = :' . $key . ')';
                $bindings[$key] = $values[0];
                continue;
            }

            $placeholders = [];
            foreach ($values as $index => $value) {
                $key = $bindingPrefix . '_' . $index;
                $placeholders[] = ':' . $key;
                $bindings[$key] = $value;
            }
            $sqlOperator = $operator === 'notIn' ? 'NOT IN' : 'IN';
            $where[] = '(' . $safeField . ' ' . $sqlOperator . ' (' . implode(', ', $placeholders) . '))';
        }

        return [
            'where' => implode(' AND ', $where),
            'bindings' => $bindings,
        ];
    }

    private static function quoteField($field)
    {
        $segments = explode('.', $field);
        $quoted = [];

        foreach ($segments as $segment) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $segment)) {
                throw new \InvalidArgumentException('Invalid data scope field: ' . $field);
            }
            $quoted[] = '`' . $segment . '`';
        }

        return implode('.', $quoted);
    }
}
