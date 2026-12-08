<?php

namespace Plinth\DeckCore\Core\Database;

/**
 * Multi-database SQL dialect helper driven by DatabaseCapabilities.
 *
 * Generates safe identifier quoting, LIMIT/OFFSET clauses, UPSERT statements,
 * case-insensitive LIKE filters, row-locking clauses, and JSON column types
 * across MySQL 5.6+, MariaDB, PostgreSQL, and SQLite.
 */
class SqlDialect
{
    /** @var DatabaseCapabilities */
    private $capabilities;

    public function __construct(DatabaseCapabilities $capabilities)
    {
        $this->capabilities = $capabilities;
    }

    /**
     * Convenience factory from a ConnectionInterface and optional capability config.
     *
     * @param ConnectionInterface $conn
     * @param array $config
     * @return self
     */
    public static function forConnection(ConnectionInterface $conn, array $config = [])
    {
        return new self(DatabaseCapabilities::detect($conn, $config));
    }

    /** @return DatabaseCapabilities */
    public function capabilities()
    {
        return $this->capabilities;
    }

    /**
     * Safely quote a SQL identifier or dot-separated table.column identifier.
     * Wildcard '*' is rejected by default and only permitted in the final segment
     * when $allowTrailingWildcard is explicitly true (e.g. SELECT users.*).
     *
     * @param string $identifier
     * @param bool $allowTrailingWildcard
     * @return string
     */
    public function quoteIdentifier($identifier, $allowTrailingWildcard = false)
    {
        if (!is_string($identifier)) {
            throw new \InvalidArgumentException('SQL identifier must be a string.');
        }
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('SQL identifier must be non-empty.');
        }
        $quote = (string)$this->capabilities->get('identifier_quote', '`');
        $parts = explode('.', $trimmed);
        $lastIdx = count($parts) - 1;
        $quoted = [];
        foreach ($parts as $idx => $part) {
            $p = trim($part);
            if ($p === '*') {
                if (!$allowTrailingWildcard || $idx !== $lastIdx) {
                    throw new \InvalidArgumentException('Wildcard * is not allowed in SQL identifier: ' . $trimmed);
                }
                $quoted[] = '*';
                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $p) !== 1) {
                throw new \InvalidArgumentException('Invalid SQL identifier segment: ' . $p);
            }
            $quoted[] = $quote . $p . $quote;
        }
        return implode('.', $quoted);
    }

    /**
     * Build a portable LIMIT/OFFSET clause.
     *
     * @param int $limit
     * @param int $offset
     * @return string
     */
    public function limitOffset($limit, $offset = 0)
    {
        $lim = max(0, (int)$limit);
        $off = max(0, (int)$offset);
        return 'LIMIT ' . $lim . ' OFFSET ' . $off;
    }

    /**
     * Build a parameterized single-row UPSERT SQL statement compatible with the active engine.
     *
     * @param string $table
     * @param array $columns All columns being inserted (positional '?' placeholders)
     * @param array $conflictColumns Unique/primary key columns for PostgreSQL/SQLite ON CONFLICT
     * @param array $updateColumns Columns updated on conflict (empty => DO NOTHING / no-op)
     * @return string
     */
    public function upsertSql($table, array $columns, array $conflictColumns, array $updateColumns)
    {
        if (empty($columns)) {
            throw new \InvalidArgumentException('upsertSql requires non-empty columns.');
        }
        $quotedTable = $this->quoteIdentifier($table);
        $quotedCols = [];
        $placeholders = [];
        foreach ($columns as $col) {
            $quotedCols[] = $this->quoteIdentifier($col);
            $placeholders[] = '?';
        }
        $base = 'INSERT INTO ' . $quotedTable
            . ' (' . implode(', ', $quotedCols) . ')'
            . ' VALUES (' . implode(', ', $placeholders) . ')';

        $syntax = (string)$this->capabilities->get('upsert_syntax', 'on_duplicate_key');
        if ($syntax === 'unsupported') {
            throw new \RuntimeException('Database engine/version (' . $this->capabilities->engine() . ' ' . $this->capabilities->version() . ') does not support native UPSERT syntax.');
        }
        if ($syntax === 'on_conflict') {
            if (empty($conflictColumns)) {
                throw new \InvalidArgumentException('PostgreSQL/SQLite upsertSql requires conflictColumns.');
            }
            $quotedConflict = [];
            foreach ($conflictColumns as $cc) {
                $quotedConflict[] = $this->quoteIdentifier($cc);
            }
            if (empty($updateColumns)) {
                return $base . ' ON CONFLICT (' . implode(', ', $quotedConflict) . ') DO NOTHING';
            }
            $sets = [];
            foreach ($updateColumns as $uc) {
                $qu = $this->quoteIdentifier($uc);
                $sets[] = $qu . ' = excluded.' . $qu;
            }
            return $base . ' ON CONFLICT (' . implode(', ', $quotedConflict) . ') DO UPDATE SET ' . implode(', ', $sets);
        }

        // MySQL / MariaDB (compatible with MySQL 5.6 ~ 8.x & MariaDB)
        if (empty($updateColumns)) {
            $first = $this->quoteIdentifier($columns[0]);
            return $base . ' ON DUPLICATE KEY UPDATE ' . $first . ' = ' . $first;
        }
        $sets = [];
        foreach ($updateColumns as $uc) {
            $qu = $this->quoteIdentifier($uc);
            $sets[] = $qu . ' = VALUES(' . $qu . ')';
        }
        return $base . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
    }

    /**
     * Build a case-insensitive LIKE predicate.
     *
     * @param string $column
     * @param string $placeholder
     * @return string
     */
    public function caseInsensitiveLike($column, $placeholder = '?')
    {
        $qc = $this->quoteIdentifier($column);
        if ($this->capabilities->isPostgres()) {
            return $qc . ' ILIKE ' . $placeholder;
        }
        return 'LOWER(' . $qc . ') LIKE LOWER(' . $placeholder . ')';
    }

    /**
     * Build row-level locking clause honoring engine capabilities.
     *
     * @param bool $skipLocked
     * @return string
     */
    public function forUpdateClause($skipLocked = false)
    {
        if (!$this->capabilities->supports('row_lock_for_update')) {
            return '';
        }
        if ($skipLocked && $this->capabilities->supports('skip_locked')) {
            return 'FOR UPDATE SKIP LOCKED';
        }
        return 'FOR UPDATE';
    }

    /**
     * Recommend portable JSON storage column type for DDL generation.
     *
     * @return string
     */
    public function jsonColumnType()
    {
        if ($this->capabilities->isPostgres()) {
            return $this->capabilities->supports('json_column') ? 'JSONB' : 'TEXT';
        }
        if ($this->capabilities->isMySqlFamily()) {
            return $this->capabilities->supports('json_column') ? 'JSON' : 'MEDIUMTEXT';
        }
        return 'TEXT';
    }

    /**
     * Return safe VARCHAR length cap for indexed utf8mb4 columns (0 = unlimited).
     *
     * @param int $desiredChars
     * @return int
     */
    public function safeIndexedVarcharLength($desiredChars)
    {
        $desired = max(1, (int)$desiredChars);
        $cap = (int)$this->capabilities->get('utf8mb4_index_max_chars', 0);
        if ($cap > 0 && $desired > $cap) {
            return $cap;
        }
        return $desired;
    }

    /** @return string */
    public function currentTimestampSql()
    {
        return 'CURRENT_TIMESTAMP';
    }
}
