<?php

namespace Plinth\DeckCore\Core\Database;

/**
 * Minimal fluent query builder contract matching DeckCore & business module patterns.
 */
interface QueryBuilderInterface
{
    /** @return $this */
    public function alias($alias);

    /** @return $this */
    public function field($fields);

    /**
     * Add a WHERE condition.
     * Supports:
     * - where('col', $value)
     * - where('col', $operator, $value)
     * - where(['col' => $value, 'col2' => ['in', [1, 2]]])
     *
     * @param string|array $field
     * @param mixed $op
     * @param mixed $condition
     * @return $this
     */
    public function where($field, $op = null, $condition = null);

    /** @return $this */
    public function whereIn($field, array $values);

    /** @return $this */
    public function whereRaw($sql, array $bindings = []);

    /** @return $this */
    public function join($table, $condition, $type = 'INNER');

    /** @return $this */
    public function order($order, $direction = '');

    /** @return $this */
    public function group($group);

    /** @return $this */
    public function limit($offset, $length = null);

    /**
     * Request row-level locking (e.g. SELECT ... FOR UPDATE) where supported by the driver.
     *
     * @param bool|string $lock
     * @return $this
     */
    public function lock($lock = true);

    /** @return array */
    public function select();

    /** @return array|null */
    public function find();

    /** @return mixed */
    public function value($field, $default = null);

    /** @return int */
    public function count($field = '*');

    /** @return int */
    public function insert(array $data);

    /** @return int|string */
    public function insertGetId(array $data);

    /** @return int */
    public function update(array $data);

    /** @return int */
    public function delete();
}
