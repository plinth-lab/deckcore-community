<?php

namespace Plinth\DeckCore\Core\Database;

/**
 * Zero-dependency fluent PDO query builder supporting MySQL & SQLite.
 */
class PdoQueryBuilder implements QueryBuilderInterface
{
    /** @var PdoConnection */
    private $connection;
    /** @var string */
    private $table;
    /** @var string */
    private $alias = '';
    /** @var string */
    private $fields = '*';
    /** @var array */
    private $wheres = [];
    /** @var array */
    private $bindings = [];
    /** @var array */
    private $joins = [];
    /** @var string */
    private $order = '';
    /** @var string */
    private $group = '';
    /** @var int|null */
    private $limitOffset = null;
    /** @var int|null */
    private $limitLength = null;
    /** @var bool|string */
    private $lock = false;

    public function __construct(PdoConnection $connection, $table)
    {
        $this->connection = $connection;
        $this->table = trim((string)$table);
    }

    public function alias($alias)
    {
        $this->alias = trim((string)$alias);
        return $this;
    }

    public function field($fields)
    {
        if (is_array($fields)) {
            $parts = [];
            foreach ($fields as $key => $val) {
                if (is_string($key)) {
                    $parts[] = $this->quoteIdentifier($key) . ' AS ' . $this->quoteIdentifier($val);
                } else {
                    $parts[] = $this->quoteIdentifier((string)$val);
                }
            }
            $this->fields = empty($parts) ? '*' : implode(', ', $parts);
        } else {
            $trimmed = trim((string)$fields);
            $this->fields = $trimmed !== '' ? $trimmed : '*';
        }
        return $this;
    }

    public function where($field, $op = null, $condition = null)
    {
        if (is_array($field)) {
            foreach ($field as $col => $val) {
                if (is_array($val) && count($val) >= 2) {
                    $this->addWhereCondition((string)$col, (string)$val[0], $val[1]);
                } else {
                    $this->addWhereCondition((string)$col, '=', $val);
                }
            }
            return $this;
        }

        if (func_num_args() === 2) {
            $this->addWhereCondition((string)$field, '=', $op);
        } else {
            $this->addWhereCondition((string)$field, (string)$op, $condition);
        }
        return $this;
    }

    public function whereIn($field, array $values)
    {
        $col = $this->quoteIdentifier((string)$field);
        if (empty($values)) {
            $this->wheres[] = '1 = 0';
            return $this;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $this->wheres[] = $col . ' IN (' . $placeholders . ')';
        foreach ($values as $v) {
            $this->bindings[] = $v;
        }
        return $this;
    }

    public function whereRaw($sql, array $bindings = [])
    {
        $trimmed = trim((string)$sql);
        if ($trimmed === '') {
            return $this;
        }
        $hasNamed = false;
        foreach ($bindings as $key => $_) {
            if (is_string($key)) {
                $hasNamed = true;
                break;
            }
        }
        if ($hasNamed) {
            $namedValues = [];
            foreach ($bindings as $k => $v) {
                $namedValues[ltrim((string)$k, ':')] = $v;
            }
            $ordered = [];
            $converted = preg_replace_callback('/:([a-zA-Z_][a-zA-Z0-9_]*)/', function (array $m) use ($namedValues, &$ordered) {
                $name = $m[1];
                if (array_key_exists($name, $namedValues)) {
                    $ordered[] = $namedValues[$name];
                    return '?';
                }
                return $m[0];
            }, $trimmed);
            $this->wheres[] = '(' . $converted . ')';
            foreach ($ordered as $b) {
                $this->bindings[] = $b;
            }
        } else {
            $this->wheres[] = '(' . $trimmed . ')';
            foreach ($bindings as $b) {
                $this->bindings[] = $b;
            }
        }
        return $this;
    }

    public function join($table, $condition, $type = 'INNER')
    {
        $joinType = strtoupper(trim((string)$type));
        if (!in_array($joinType, ['INNER', 'LEFT', 'RIGHT', 'FULL'], true)) {
            $joinType = 'INNER';
        }
        $this->joins[] = $joinType . ' JOIN ' . trim((string)$table) . ' ON ' . trim((string)$condition);
        return $this;
    }

    public function order($order, $direction = '')
    {
        if (is_array($order)) {
            $parts = [];
            foreach ($order as $col => $dir) {
                if (is_int($col)) {
                    $parts[] = (string)$dir;
                } else {
                    $d = strtoupper(trim((string)$dir)) === 'DESC' ? 'DESC' : 'ASC';
                    $parts[] = $this->quoteIdentifier($col) . ' ' . $d;
                }
            }
            $this->order = implode(', ', $parts);
        } else {
            $col = trim((string)$order);
            $dir = trim((string)$direction);
            if ($col !== '' && $dir !== '') {
                $d = strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC';
                $this->order = $this->quoteIdentifier($col) . ' ' . $d;
            } else {
                $this->order = $col;
            }
        }
        return $this;
    }

    public function group($group)
    {
        $this->group = is_array($group) ? implode(', ', $group) : trim((string)$group);
        return $this;
    }

    public function limit($offset, $length = null)
    {
        if ($length === null) {
            $this->limitOffset = null;
            $this->limitLength = max(0, (int)$offset);
        } else {
            $this->limitOffset = max(0, (int)$offset);
            $this->limitLength = max(0, (int)$length);
        }
        return $this;
    }

    public function lock($lock = true)
    {
        $this->lock = $lock;
        return $this;
    }

    public function select()
    {
        $sql = $this->buildSelectSql();
        return $this->connection->query($sql, $this->bindings);
    }

    public function find()
    {
        $clone = clone $this;
        $clone->limit(1);
        $rows = $clone->select();
        return isset($rows[0]) ? $rows[0] : null;
    }

    public function value($field, $default = null)
    {
        $clone = clone $this;
        $clone->field($field)->limit(1);
        $row = $clone->find();
        if (!is_array($row) || empty($row)) {
            return $default;
        }
        $values = array_values($row);
        return array_key_exists(0, $values) ? $values[0] : $default;
    }

    public function count($field = '*')
    {
        $clone = clone $this;
        $countExpr = ($field === '*' || trim((string)$field) === '') ? '*' : $this->quoteIdentifier((string)$field);
        $clone->fields = 'COUNT(' . $countExpr . ') AS __cnt';
        $clone->order = '';
        $clone->limitOffset = null;
        $clone->limitLength = null;
        $clone->lock = false;
        $rows = $clone->select();
        if (!isset($rows[0]['__cnt'])) {
            return 0;
        }
        return (int)$rows[0]['__cnt'];
    }

    public function insert(array $data)
    {
        if (empty($data)) {
            return 0;
        }
        $columns = [];
        $placeholders = [];
        $values = [];
        foreach ($data as $col => $val) {
            $columns[] = $this->quoteIdentifier((string)$col);
            $placeholders[] = '?';
            $values[] = $val;
        }
        $sql = 'INSERT INTO ' . $this->quoteTable($this->table)
            . ' (' . implode(', ', $columns) . ')'
            . ' VALUES (' . implode(', ', $placeholders) . ')';
        return $this->connection->execute($sql, $values);
    }

    public function insertGetId(array $data)
    {
        $this->insert($data);
        $id = $this->connection->lastInsertId();
        return is_numeric($id) ? (int)$id : $id;
    }

    public function update(array $data)
    {
        if (empty($data)) {
            return 0;
        }
        $sets = [];
        $values = [];
        foreach ($data as $col => $val) {
            $sets[] = $this->quoteIdentifier((string)$col) . ' = ?';
            $values[] = $val;
        }
        $sql = 'UPDATE ' . $this->quoteTable($this->table) . ' SET ' . implode(', ', $sets);
        if (!empty($this->wheres)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
            $values = array_merge($values, $this->bindings);
        }
        return $this->connection->execute($sql, $values);
    }

    public function delete()
    {
        $sql = 'DELETE FROM ' . $this->quoteTable($this->table);
        if (!empty($this->wheres)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
        }
        return $this->connection->execute($sql, $this->bindings);
    }

    private function buildSelectSql()
    {
        $sql = 'SELECT ' . $this->fields . ' FROM ' . $this->quoteTable($this->table);
        if ($this->alias !== '') {
            $sql .= ' AS ' . $this->quoteIdentifier($this->alias);
        }
        if (!empty($this->joins)) {
            $sql .= ' ' . implode(' ', $this->joins);
        }
        if (!empty($this->wheres)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
        }
        if ($this->group !== '') {
            $sql .= ' GROUP BY ' . $this->group;
        }
        if ($this->order !== '') {
            $sql .= ' ORDER BY ' . $this->order;
        }
        if ($this->limitLength !== null) {
            $sql .= ' LIMIT ' . (int)$this->limitLength;
            if ($this->limitOffset !== null) {
                $sql .= ' OFFSET ' . (int)$this->limitOffset;
            }
        }
        if ($this->lock !== false && $this->lock !== '' && $this->connection->driver() !== 'sqlite') {
            $clause = $this->lock === true ? 'FOR UPDATE' : strtoupper(preg_replace('/\s+/', ' ', trim((string)$this->lock)));
            $allowed = ['FOR UPDATE', 'LOCK IN SHARE MODE', 'FOR SHARE', 'FOR UPDATE NOWAIT', 'FOR UPDATE SKIP LOCKED', 'FOR SHARE NOWAIT', 'FOR SHARE SKIP LOCKED'];
            if (!in_array($clause, $allowed, true)) {
                throw new \InvalidArgumentException('Unsupported SQL lock clause: ' . $clause);
            }
            $sql .= ' ' . $clause;
        }
        return $sql;
    }

    private function addWhereCondition($field, $op, $value)
    {
        $normalizedOp = strtolower(trim((string)$op));
        $col = $this->quoteIdentifier($field);

        if ($normalizedOp === 'in' || $normalizedOp === 'not in') {
            $values = is_array($value) ? array_values($value) : array_filter(explode(',', (string)$value), 'strlen');
            if (empty($values)) {
                $this->wheres[] = ($normalizedOp === 'in') ? '1 = 0' : '1 = 1';
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($values), '?'));
            $keyword = ($normalizedOp === 'in') ? 'IN' : 'NOT IN';
            $this->wheres[] = $col . ' ' . $keyword . ' (' . $placeholders . ')';
            foreach ($values as $v) {
                $this->bindings[] = $v;
            }
            return;
        }

        if ($normalizedOp === 'null' || ($normalizedOp === '=' && $value === null)) {
            $this->wheres[] = $col . ' IS NULL';
            return;
        }
        if ($normalizedOp === 'not null' || ($normalizedOp === 'neq' && $value === null) || ($normalizedOp === '<>' && $value === null)) {
            $this->wheres[] = $col . ' IS NOT NULL';
            return;
        }

        $opMap = [
            'eq' => '=',
            '=' => '=',
            'neq' => '<>',
            '<>' => '<>',
            '!=' => '<>',
            'gt' => '>',
            '>' => '>',
            'egt' => '>=',
            '>=' => '>=',
            'lt' => '<',
            '<' => '<',
            'elt' => '<=',
            '<=' => '<=',
            'like' => 'LIKE',
            'not like' => 'NOT LIKE',
        ];

        if ($normalizedOp === 'between' || $normalizedOp === 'not between') {
            if (!is_array($value) || count($value) < 2) {
                throw new \InvalidArgumentException('BETWEEN condition requires a 2-element array.');
            }
            $keyword = ($normalizedOp === 'between') ? 'BETWEEN' : 'NOT BETWEEN';
            $this->wheres[] = $col . ' ' . $keyword . ' ? AND ?';
            $this->bindings[] = $value[0];
            $this->bindings[] = $value[1];
            return;
        }

        if (!isset($opMap[$normalizedOp])) {
            throw new \InvalidArgumentException('Unsupported SQL operator: ' . $op);
        }

        $this->wheres[] = $col . ' ' . $opMap[$normalizedOp] . ' ?';
        $this->bindings[] = $value;
    }

    private function quoteChar()
    {
        return $this->connection->driver() === 'pgsql' ? '"' : '`';
    }

    private function quoteIdentifier($identifier)
    {
        $trimmed = trim((string)$identifier);
        if ($trimmed === '*' || strpos($trimmed, '(') !== false || strpos($trimmed, ' ') !== false) {
            return $trimmed;
        }
        $q = $this->quoteChar();
        $parts = explode('.', $trimmed);
        $quoted = [];
        foreach ($parts as $part) {
            $part = trim($part, "`\" \t\n\r");
            if ($part === '*') {
                $quoted[] = '*';
            } else {
                $quoted[] = $q . str_replace($q, $q . $q, $part) . $q;
            }
        }
        return implode('.', $quoted);
    }

    private function quoteTable($table)
    {
        $trimmed = trim((string)$table);
        if (strpos($trimmed, ' ') !== false) {
            return $trimmed;
        }
        return $this->quoteIdentifier($trimmed);
    }
}
