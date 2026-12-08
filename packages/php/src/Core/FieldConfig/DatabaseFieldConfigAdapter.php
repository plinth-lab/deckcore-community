<?php

/**
 * Portable database facade and query builder for field and selector configuration.
 * Supports MySQL, PostgreSQL and SQLite without a host framework dependency.
 */

declare(strict_types=1);

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Database\ConnectionInterface;

/** Adapts a core connection to the field configuration database contract. */
class DatabaseFieldConfigAdapter
{
    /** @var ConnectionInterface */
    protected $connection;

    /** @var string */
    private $tableName;

    /** @var array<string,mixed> */
    protected $options;

    /**
     * @param ConnectionInterface $connection
     * @param string $tableName Optional default used by table().
     * @param array<string,mixed> $options Set timestamps to false for tables without timestamp columns.
     */
    public function __construct(ConnectionInterface $connection, $tableName = '', array $options = [])
    {
        $this->connection = $connection;
        $this->tableName = (string)$tableName;
        $this->options = $options;
    }

    /**
     * @param string|null $table
     * @return FieldConfigQueryAdapter
     */
    public function table($table = null)
    {
        return new FieldConfigQueryAdapter(
            $this->connection,
            $table === null ? $this->tableName : (string)$table,
            $this->options
        );
    }

    /**
     * @param string $sql
     * @param array<int|string,mixed> $bindings
     * @return array<int,array<string,mixed>>
     */
    public function query($sql, array $bindings = [])
    {
        return $this->connection->query($sql, $bindings);
    }

    /** @return void */
    public function startTrans()
    {
        $this->connection->startTrans();
    }

    /** @return void */
    public function commit()
    {
        $this->connection->commit();
    }

    /** @return void */
    public function rollback()
    {
        $this->connection->rollback();
    }
}

/** Builds bound field configuration queries with validated SQL identifiers. @internal */
class FieldConfigQueryAdapter
{
    /** @var ConnectionInterface */
    private $connection;

    /** @var bool */
    private $timestamps;

    /** @var string */
    private $table;

    /** @var array<int,array{boolean:string,sql:string,bindings:array<int,mixed>}> */
    private $clauses = [];

    /** @var array<int,string> */
    private $orders = [];

    /** @var int|null */
    private $limitLength = null;

    /** @var int|null */
    private $limitOffset = null;

    /**
     * @param ConnectionInterface $connection
     * @param string $table
     */
    public function __construct(ConnectionInterface $connection, $table, array $options = [])
    {
        $this->connection = $connection;
        $this->table = trim((string)$table);
        $this->timestamps = !isset($options['timestamps']) || (bool)$options['timestamps'];
    }

    /**
     * @param mixed $field
     * @param mixed $op
     * @param mixed $condition
     * @return $this
     */
    public function where($field, $op = null, $condition = null)
    {
        return $this->appendCondition('AND', $field, $op, $condition, func_num_args());
    }

    /**
     * @param mixed $field
     * @param mixed $op
     * @param mixed $condition
     * @return $this
     */
    public function whereOr($field, $op = null, $condition = null)
    {
        return $this->appendCondition('OR', $field, $op, $condition, func_num_args());
    }

    /**
     * @param string $field
     * @param string $pattern
     * @return $this
     */
    public function whereLike($field, $pattern)
    {
        $this->clauses[] = [
            'boolean' => 'AND',
            'sql' => $this->quoteIdentifier((string)$field) . ' LIKE ?',
            'bindings' => [(string)$pattern],
        ];
        return $this;
    }

    /**
     * @param string|array<int|string,string> $field
     * @param string $direction
     * @return $this
     */
    public function order($field, $direction = 'ASC')
    {
        if (is_array($field)) {
            foreach ($field as $col => $dir) {
                $this->orders[] = is_int($col)
                    ? (string)$dir
                    : ($this->quoteIdentifier((string)$col) . ' '
                        . (strtoupper((string)$dir) === 'DESC' ? 'DESC' : 'ASC'));
            }
            return $this;
        }
        $col = trim((string)$field);
        if ($col !== '') {
            $dir = strtoupper(trim((string)$direction)) === 'DESC' ? 'DESC' : 'ASC';
            $this->orders[] = $this->quoteIdentifier($col) . ' ' . $dir;
        }
        return $this;
    }

    /**
     * @param int $offset
     * @param int|null $length
     * @return $this
     */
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

    /**
     * @param int $page
     * @param int $pageSize
     * @return $this
     */
    public function page($page, $pageSize)
    {
        $page = max(1, (int)$page);
        $pageSize = max(1, (int)$pageSize);
        return $this->limit(($page - 1) * $pageSize, $pageSize);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function select()
    {
        list($whereSql, $bindings) = $this->compileWhere();
        $sql = 'SELECT * FROM ' . $this->quoteIdentifier($this->table) . $whereSql;
        if (!empty($this->orders)) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }
        if ($this->limitLength !== null) {
            $sql .= ' LIMIT ' . (int)$this->limitLength;
            if ($this->limitOffset !== null) {
                $sql .= ' OFFSET ' . (int)$this->limitOffset;
            }
        }
        return $this->connection->query($sql, $bindings);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function find()
    {
        $clone = clone $this;
        $clone->limit(1);
        $rows = $clone->select();
        return isset($rows[0]) ? $rows[0] : null;
    }

    /**
     * @return int
     */
    public function count()
    {
        list($whereSql, $bindings) = $this->compileWhere();
        $sql = 'SELECT COUNT(*) AS __cnt FROM ' . $this->quoteIdentifier($this->table) . $whereSql;
        $rows = $this->connection->query($sql, $bindings);
        return isset($rows[0]['__cnt']) ? (int)$rows[0]['__cnt'] : 0;
    }

    /**
     * @param array<string,mixed> $data
     * @return int
     */
    public function insert(array $data)
    {
        if (empty($data)) {
            return 0;
        }
        $now = date('Y-m-d H:i:s');
        if ($this->timestamps && !array_key_exists('created_at', $data)) {
            $data['created_at'] = $now;
        }
        if ($this->timestamps && !array_key_exists('updated_at', $data)) {
            $data['updated_at'] = $now;
        }
        $cols = [];
        $placeholders = [];
        $bindings = [];
        foreach ($data as $k => $v) {
            $cols[] = $this->quoteIdentifier((string)$k);
            $placeholders[] = '?';
            $bindings[] = $v;
        }
        $sql = 'INSERT INTO ' . $this->quoteIdentifier($this->table)
            . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        return $this->connection->execute($sql, $bindings);
    }

    /**
     * @param array<string,mixed> $data
     * @return int
     */
    public function update(array $data)
    {
        if (empty($data)) {
            return 0;
        }
        if ($this->timestamps && !array_key_exists('updated_at', $data)) {
            $data['updated_at'] = date('Y-m-d H:i:s');
        }
        $sets = [];
        $bindings = [];
        foreach ($data as $k => $v) {
            $sets[] = $this->quoteIdentifier((string)$k) . ' = ?';
            $bindings[] = $v;
        }
        list($whereSql, $whereBindings) = $this->compileWhere();
        $sql = 'UPDATE ' . $this->quoteIdentifier($this->table) . ' SET ' . implode(', ', $sets) . $whereSql;
        return $this->connection->execute($sql, array_merge($bindings, $whereBindings));
    }

    /**
     * @return int
     */
    public function delete()
    {
        list($whereSql, $bindings) = $this->compileWhere();
        $sql = 'DELETE FROM ' . $this->quoteIdentifier($this->table) . $whereSql;
        return $this->connection->execute($sql, $bindings);
    }

    /**
     * @param string $boolean
     * @param mixed $field
     * @param mixed $op
     * @param mixed $condition
     * @param int $argCount
     * @return $this
     */
    private function appendCondition($boolean, $field, $op, $condition, $argCount)
    {
        if (is_callable($field) && !is_string($field)) {
            // Preserve host query types for typed callbacks in compatibility subclasses.
            $nested = new static($this->connection, $this->table, ['timestamps' => $this->timestamps]);
            call_user_func($field, $nested);
            list($nestedSql, $nestedBindings) = $nested->compileWhereBody();
            if ($nestedSql !== '') {
                $this->clauses[] = [
                    'boolean' => $boolean,
                    'sql' => '(' . $nestedSql . ')',
                    'bindings' => $nestedBindings,
                ];
            }
            return $this;
        }

        if (is_array($field)) {
            foreach ($field as $col => $val) {
                $this->appendSimpleCondition($boolean, (string)$col, '=', $val);
            }
            return $this;
        }

        if ($argCount <= 2) {
            $this->appendSimpleCondition($boolean, (string)$field, '=', $op);
        } else {
            $this->appendSimpleCondition($boolean, (string)$field, (string)$op, $condition);
        }
        return $this;
    }

    /**
     * @param string $boolean
     * @param string $field
     * @param string $op
     * @param mixed $value
     * @return void
     */
    private function appendSimpleCondition($boolean, $field, $op, $value)
    {
        $col = $this->quoteIdentifier($field);
        $norm = strtolower(trim($op));

        if ($norm === 'in' || $norm === 'not in') {
            $values = is_array($value) ? array_values($value) : array_filter(explode(',', (string)$value), 'strlen');
            if (empty($values)) {
                $this->clauses[] = ['boolean' => $boolean, 'sql' => $norm === 'in' ? '1 = 0' : '1 = 1',
                    'bindings' => []];
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($values), '?'));
            $kw = $norm === 'in' ? 'IN' : 'NOT IN';
            $this->clauses[] = [
                'boolean' => $boolean,
                'sql' => $col . ' ' . $kw . ' (' . $placeholders . ')',
                'bindings' => $values,
            ];
            return;
        }

        if ($value === null && ($norm === '=' || $norm === 'eq')) {
            $this->clauses[] = ['boolean' => $boolean, 'sql' => $col . ' IS NULL', 'bindings' => []];
            return;
        }
        if ($value === null && ($norm === '<>' || $norm === '!=' || $norm === 'neq')) {
            $this->clauses[] = ['boolean' => $boolean, 'sql' => $col . ' IS NOT NULL', 'bindings' => []];
            return;
        }

        $opMap = [
            '=' => '=',
            'eq' => '=',
            '<>' => '<>',
            '!=' => '<>',
            'neq' => '<>',
            '>' => '>',
            'gt' => '>',
            '>=' => '>=',
            'egt' => '>=',
            '<' => '<',
            'lt' => '<',
            '<=' => '<=',
            'elt' => '<=',
            'like' => 'LIKE',
            'not like' => 'NOT LIKE',
        ];
        $sqlOp = isset($opMap[$norm]) ? $opMap[$norm] : '=';
        $this->clauses[] = [
            'boolean' => $boolean,
            'sql' => $col . ' ' . $sqlOp . ' ?',
            'bindings' => [$value],
        ];
    }

    /**
     * @return array{0:string,1:array<int,mixed>}
     */
    private function compileWhereBody()
    {
        if (empty($this->clauses)) {
            return ['', []];
        }
        $sql = '';
        $bindings = [];
        foreach ($this->clauses as $idx => $clause) {
            if ($idx > 0) {
                $sql .= ' ' . $clause['boolean'] . ' ';
            }
            $sql .= $clause['sql'];
            foreach ($clause['bindings'] as $b) {
                $bindings[] = $b;
            }
        }
        return [$sql, $bindings];
    }

    /**
     * @return array{0:string,1:array<int,mixed>}
     */
    private function compileWhere()
    {
        list($body, $bindings) = $this->compileWhereBody();
        if ($body === '') {
            return ['', []];
        }
        return [' WHERE ' . $body, $bindings];
    }

    /**
     * @param string $identifier
     * @return string
     */
    private function quoteIdentifier($identifier)
    {
        $q = $this->connection->driver() === 'pgsql' ? '"' : '`';
        // Identifiers cannot use value bindings; reject SQL fragments instead of stripping punctuation.
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier)) {
            throw new \InvalidArgumentException('Invalid SQL identifier');
        }
        $clean = $identifier;
        return $q . $clean . $q;
    }
}
