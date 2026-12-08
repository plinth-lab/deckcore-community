<?php

namespace Plinth\DeckCore\Core\Database;

/**
 * Zero-dependency native PDO implementation of ConnectionInterface.
 *
 * Works across PHP 7.2 ~ 8.5 with MySQL, SQLite, PostgreSQL, etc., requiring
 * no framework ORM. Ideal for PSR-7/Slim/Symfony/standalone runtimes and tests.
 */
class PdoConnection implements ConnectionInterface
{
    /** @var \PDO */
    private $pdo;
    /** @var string */
    private $driver;
    /** @var int */
    private $txDepth = 0;
    /** @var bool */
    private $ownsRootTx = false;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $driver = '';
        try {
            $driver = strtolower((string)$this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
        } catch (\Throwable $e) {
            $driver = 'mysql';
        }
        $this->driver = $driver !== '' ? $driver : 'mysql';
    }

    /**
     * Convenience factory from DSN + credentials.
     *
     * @param string $dsn
     * @param string $username
     * @param string $password
     * @param array $options
     * @return self
     */
    public static function fromDsn($dsn, $username = '', $password = '', array $options = [])
    {
        $pdo = new \PDO((string)$dsn, (string)$username, (string)$password, $options);
        return new self($pdo);
    }

    public function pdo()
    {
        return $this->pdo;
    }

    public function driver()
    {
        return $this->driver;
    }

    public function table($table)
    {
        return new PdoQueryBuilder($this, (string)$table);
    }

    public function query($sql, array $bindings = [])
    {
        $stmt = $this->pdo->prepare((string)$sql);
        $stmt->execute(self::normalizeBindings($bindings));
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }

    public function execute($sql, array $bindings = [])
    {
        $stmt = $this->pdo->prepare((string)$sql);
        $stmt->execute(self::normalizeBindings($bindings));
        return (int)$stmt->rowCount();
    }

    private static function normalizeBindings(array $bindings)
    {
        foreach ($bindings as $key => $_) {
            if (is_string($key)) {
                return $bindings;
            }
        }
        return array_values($bindings);
    }

    public function lastInsertId($name = null)
    {
        return $name !== null ? $this->pdo->lastInsertId((string)$name) : $this->pdo->lastInsertId();
    }

    /**
     * Begin a transaction or create a savepoint inside a caller-owned transaction.
     *
     * @return void
     * @throws \Throwable When PDO transaction control fails.
     */
    public function startTrans()
    {
        if ($this->txDepth === 0 && !$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $this->ownsRootTx = true;
            $this->txDepth = 1;
            return;
        }
        $level = $this->txDepth + 1;
        $this->pdo->exec('SAVEPOINT fd_sp_' . $level);
        $this->txDepth = $level;
    }

    /**
     * Commit this transaction level while preserving any outer transaction.
     *
     * @return void
     * @throws \Throwable When PDO transaction control fails.
     */
    public function commit()
    {
        if ($this->txDepth <= 0) {
            return;
        }
        $level = $this->txDepth;
        // Preserve ownership on failure so transaction() can still roll back the dirty transaction.
        if ($level === 1 && $this->ownsRootTx) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT fd_sp_' . $level);
        }
        $this->txDepth--;
        if ($this->txDepth === 0) {
            $this->ownsRootTx = false;
        }
    }

    /**
     * Roll back this transaction level while preserving any outer transaction.
     *
     * @return void
     * @throws \Throwable When PDO transaction control fails.
     */
    public function rollback()
    {
        if ($this->txDepth <= 0) {
            return;
        }
        $level = $this->txDepth;
        if ($level === 1 && $this->ownsRootTx) {
            try {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } finally {
                // Some drivers end the transaction before throwing; keep live failures retryable.
                if (!$this->pdo->inTransaction()) {
                    $this->txDepth = 0;
                    $this->ownsRootTx = false;
                }
            }
            return;
        }
        $this->pdo->exec('ROLLBACK TO SAVEPOINT fd_sp_' . $level);
        $this->pdo->exec('RELEASE SAVEPOINT fd_sp_' . $level);
        $this->txDepth--;
        if ($this->txDepth === 0) {
            $this->ownsRootTx = false;
        }
    }

    /**
     * Run a callback atomically with nested savepoint support.
     *
     * @param callable $callback Receives this connection.
     * @return mixed Callback result.
     * @throws \Throwable When the callback or transaction control fails.
     */
    public function transaction(callable $callback)
    {
        $this->startTrans();
        try {
            $result = call_user_func($callback, $this);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }
}
