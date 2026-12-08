<?php

namespace Plinth\DeckCore\Core\Database;

/**
 * Framework-agnostic database connection contract.
 *
 * Allows DeckCore Core and business modules to run on native PDO, ThinkPHP 5,
 * ThinkPHP 8, Laravel, or test doubles without coupling to a specific ORM.
 */
interface ConnectionInterface
{
    /**
     * Create a fresh query builder bound to the given table name.
     *
     * @param string $table
     * @return QueryBuilderInterface
     */
    public function table($table);

    /**
     * Execute a read-only SQL query and return rows as associative arrays.
     *
     * @param string $sql
     * @param array $bindings
     * @return array
     */
    public function query($sql, array $bindings = []);

    /**
     * Execute a write SQL statement (INSERT/UPDATE/DELETE/DDL) and return affected rows.
     *
     * @param string $sql
     * @param array $bindings
     * @return int
     */
    public function execute($sql, array $bindings = []);

    /** Begin a database transaction. */
    public function startTrans();

    /** Commit the active database transaction. */
    public function commit();

    /** Roll back the active database transaction. */
    public function rollback();

    /**
     * Execute a callback inside a transaction, committing on success and rolling back on exception.
     *
     * @param callable $callback
     * @return mixed
     */
    public function transaction(callable $callback);
}
