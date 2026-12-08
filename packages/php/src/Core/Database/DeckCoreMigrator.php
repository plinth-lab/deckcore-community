<?php

namespace Plinth\DeckCore\Core\Database;

/**
 * Zero-framework, multi-database idempotent schema migrator for DeckCore.
 *
 * Guarantees:
 * - MySQL 5.6 default InnoDB (767-byte key budget without large_prefix) & 5.7+/8.x,
 *   MariaDB, PostgreSQL 11+, and SQLite 3 compatibility.
 * - Deterministic identifier length protection (<= 60 bytes for table & index names).
 * - Checksum drift detection before applying pending migrations.
 * - Transactional DDL execution on PostgreSQL/SQLite; detailed statement context on MySQL/MariaDB.
 */
class DeckCoreMigrator
{
    /** @var string Default table prefix; legacy hosts may pass 'flowdesk_'. */
    const DEFAULT_TABLE_PREFIX = 'deckcore_';

    /** @var ConnectionInterface */
    private $db;
    /** @var DatabaseCapabilities */
    private $capabilities;
    /** @var SqlDialect */
    private $dialect;
    /** @var string */
    private $migrationTable;
    /** @var string */
    private $tablePrefix;
    /** @var array<string, callable> */
    private $migrations = [];

    /**
     * @param ConnectionInterface $db
     * @param DatabaseCapabilities|null $capabilities Auto-detected if omitted
     * @param array $options Optional migrationTable, tablePrefix and capabilityConfig keys.
     * @return void
     * @throws \InvalidArgumentException When table identifiers are invalid.
     */
    public function __construct(
        ConnectionInterface $db,
        ?DatabaseCapabilities $capabilities = null,
        array $options = []
    ) {
        $this->db = $db;
        $capConfig = isset($options['capabilityConfig']) && is_array($options['capabilityConfig'])
            ? $options['capabilityConfig']
            : [];
        $this->capabilities = $capabilities !== null ? $capabilities : DatabaseCapabilities::detect($db, $capConfig);
        $this->dialect = new SqlDialect($this->capabilities);

        $prefix = array_key_exists('tablePrefix', $options)
            ? trim((string) $options['tablePrefix'])
            : self::DEFAULT_TABLE_PREFIX;
        // Prefix <= 24 keeps built-in table identifiers within both engines' limits.
        if ($prefix !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,23}$/', $prefix) !== 1) {
            throw new \InvalidArgumentException(
                'Invalid DeckCoreMigrator tablePrefix (must match [A-Za-z_][A-Za-z0-9_]{0,23}).'
            );
        }
        $this->tablePrefix = $prefix;
        $migTable = isset($options['migrationTable'])
            ? trim((string) $options['migrationTable'])
            : ($this->tablePrefix . 'schema_migration');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $migTable) !== 1) {
            throw new \InvalidArgumentException('Invalid DeckCoreMigrator migrationTable (max 63 chars).');
        }
        $this->migrationTable = $migTable;
        BuiltinMigrations::registerAll($this);
    }

    /** @return DatabaseCapabilities */
    public function capabilities()
    {
        return $this->capabilities;
    }

    /** @return SqlDialect */
    public function dialect()
    {
        return $this->dialect;
    }

    /** @return string */
    public function tablePrefix()
    {
        return $this->tablePrefix;
    }

    /** @return string */
    public function migrationTable()
    {
        return $this->migrationTable;
    }

    /**
     * Register a custom migration provider.
     *
     * @param string $key Stable migration identifier (e.g. '100_biz_orders')
     * @param callable $sqlProvider fn(DatabaseCapabilities $caps, SqlDialect $dialect, string $prefix): array<string>
     * @return $this
     */
    public function registerMigration(
        $key,
        callable $sqlProvider
    ) {
        $norm = trim((string) $key);
        if ($norm === '' || preg_match('/^[A-Za-z0-9._:-]{1,120}$/', $norm) !== 1) {
            throw new \InvalidArgumentException('Invalid migration key.');
        }
        $this->migrations[$norm] = $sqlProvider;
        return $this;
    }

    /**
     * Dry-run plan: return all SQL statements that would run for the target engine without executing them.
     *
     * @param array $only Optional subset of migration keys
     * @return array<string, array{checksum:string,statements:array<string>}>
     */
    public function plan(array $only = [])
    {
        $selected = $this->selectMigrations($only);
        $result = [];
        foreach ($selected as $key => $provider) {
            $stmts = $this->resolveStatements($provider);
            $result[$key] = [
                'checksum' => self::computeChecksum($stmts),
                'statements' => $stmts,
            ];
        }
        return $result;
    }

    /**
     * Execute pending migrations idempotently with checksum drift protection.
     *
     * @param array $only Optional subset of migration keys
     * @return array{engine:string,version:string,batch:int,applied:array<string>,skipped:array<string>}
     */
    public function migrate(array $only = [])
    {
        BuiltinMigrations::ensureTrackingTable(
            $this->db,
            $this->capabilities,
            $this->tablePrefix,
            $this->migrationTable
        );
        $executed = BuiltinMigrations::loadExecutedMap($this->db, $this->migrationTable);
        $nextBatch = BuiltinMigrations::nextBatchNumber($executed);
        $selected = $this->selectMigrations($only);

        // Pre-resolve statements and verify checksum consistency before mutating any schema
        $resolvedPlan = [];
        foreach ($selected as $key => $provider) {
            $stmts = $this->resolveStatements($provider);
            $checksum = self::computeChecksum($stmts);
            if (isset($executed[$key])) {
                $recorded = isset($executed[$key]['checksum']) ? (string) $executed[$key]['checksum'] : '';
                if (!$this->checksumMatches($key, $checksum, $recorded)) {
                    throw new \RuntimeException(
                        'Migration checksum drift detected for "' . $key . '" (recorded=' . $recorded
                        . ', current=' . $checksum
                            . '). Do not modify an already applied migration; register a new migration key instead.'
                    );
                }
            }
            $resolvedPlan[$key] = [
                'statements' => $stmts,
                'checksum' => $checksum,
            ];
        }

        $applied = [];
        $skipped = [];
        $now = date('Y-m-d H:i:s');
        $transactionalDdl = $this->capabilities->supports('transactional_ddl');

        foreach ($resolvedPlan as $key => $item) {
            if (isset($executed[$key])) {
                $skipped[] = $key;
                continue;
            }

            $stmts = $item['statements'];
            $checksum = $item['checksum'];
            $total = count($stmts);

            $execute = function () use ($stmts, $key, $checksum, $nextBatch, $now, $total, $transactionalDdl) {
                foreach ($stmts as $idx => $sql) {
                    try {
                        $this->db->execute($sql);
                    } catch (\Throwable $e) {
                        $context = $transactionalDdl
                            ? ' (rolled back): '
                            : ' (applied_statements=' . $idx . ', non-transactional DDL): ';
                        throw new \RuntimeException(
                            'Migration "' . $key . '" failed at statement #' . ($idx + 1) . '/' . $total
                            . $context . $e->getMessage(),
                            0,
                            $e
                        );
                    }
                }
                BuiltinMigrations::recordMigration(
                    $this->db,
                    $this->migrationTable,
                    $this->capabilities,
                    $key,
                    $checksum,
                    $nextBatch,
                    $now
                );
            };
            if ($transactionalDdl) {
                $this->db->transaction($execute);
            } else {
                $execute();
            }

            $applied[] = $key;
        }

        return [
            'engine' => $this->capabilities->engine(),
            'version' => $this->capabilities->version(),
            'batch' => empty($applied) ? ($nextBatch - 1) : $nextBatch,
            'applied' => $applied,
            'skipped' => $skipped,
        ];
    }

    /**
     * Inspect status of all registered migrations.
     *
     * @return array<int,array> Rows: key, applied, batch, checksum, recordedChecksum, checksumMatch, executedAt.
     */
    public function status()
    {
        BuiltinMigrations::ensureTrackingTable(
            $this->db,
            $this->capabilities,
            $this->tablePrefix,
            $this->migrationTable
        );
        $executed = BuiltinMigrations::loadExecutedMap($this->db, $this->migrationTable);
        $list = [];
        foreach ($this->migrations as $key => $provider) {
            $stmts = $this->resolveStatements($provider);
            $currentChecksum = self::computeChecksum($stmts);
            $row = isset($executed[$key]) ? $executed[$key] : null;
            $recorded = $row !== null ? (string) $row['checksum'] : '';
            $list[] = [
                'key' => $key,
                'applied' => $row !== null,
                'batch' => $row !== null ? (int) $row['batch'] : 0,
                'checksum' => $currentChecksum,
                'recordedChecksum' => $recorded,
                'checksumMatch' => $row !== null
                    ? $this->checksumMatches($key, $currentChecksum, $recorded) : false,
                'executedAt' => $row !== null ? (string) $row['executed_at'] : '',
            ];
        }
        return $list;
    }

    /**
     * Build a deterministic, <= 60-byte index identifier safe for MySQL (64) and PostgreSQL (63).
     *
     * @param string $prefix
     * @param string $baseName
     * @return string
     */
    public static function safeIndexName(
        $prefix,
        $baseName
    ) {
        return BuiltinMigrations::safeIndexName($prefix, $baseName);
    }

    /**
     * Accept only the two immutable MySQL index-budget variants of built-in migrations.
     *
     * @param string $key
     * @param string $checksum
     * @param string $recorded
     * @return bool
     * @throws \RuntimeException When a provider returns invalid statements.
     */
    private function checksumMatches($key, $checksum, $recorded)
    {
        if (hash_equals($checksum, $recorded)) {
            return true;
        }
        $builtins = [
            '001_auth_users', '002_access_rbac', '003_foundation', '004_module_runtime',
            '005_audit_log', '006_federation', '007_bi_analytics',
        ];
        if ($this->capabilities->engine() !== 'mysql' || !in_array($key, $builtins, true)) {
            return false;
        }
        // Re-register shipped providers, rather than trusting a caller's replacement under a built-in key.
        $budget = (int) $this->capabilities->get('innodb_index_max_bytes', 767);
        $config = $this->capabilities->toArray();
        $overrides = $config['capabilities'];
        $overrides['innodb_index_max_bytes'] = $budget <= 767 ? 3072 : 767;
        $alternate = new DatabaseCapabilities('mysql', $this->capabilities->version(), $overrides);
        $known = new self($this->db, $alternate, [
            'tablePrefix' => $this->tablePrefix,
            'migrationTable' => $this->migrationTable,
        ]);
        $current = new self($this->db, $this->capabilities, [
            'tablePrefix' => $this->tablePrefix,
            'migrationTable' => $this->migrationTable,
        ]);
        $immutable = $current->plan([$key]);
        if (!hash_equals($immutable[$key]['checksum'], $checksum)) {
            return false;
        }
        $plan = $known->plan([$key]);
        return hash_equals($plan[$key]['checksum'], $recorded);
    }

    /**
     * @param array $only
     * @return array
     */
    private function selectMigrations(array $only)
    {
        if (empty($only)) {
            return $this->migrations;
        }
        $selected = [];
        foreach ($only as $k) {
            $norm = trim((string) $k);
            if (!isset($this->migrations[$norm])) {
                throw new \InvalidArgumentException('Unknown DeckCore migration key: ' . $norm);
            }
            $selected[$norm] = $this->migrations[$norm];
        }
        return $selected;
    }

    /**
     * @param callable $provider
     * @return array
     */
    private function resolveStatements(callable $provider)
    {
        $raw = call_user_func($provider, $this->capabilities, $this->dialect, $this->tablePrefix);
        if (!is_array($raw)) {
            throw new \RuntimeException('Migration provider must return an array of SQL statements.');
        }
        $stmts = [];
        foreach ($raw as $s) {
            $trimmed = trim((string) $s);
            if ($trimmed !== '') {
                $stmts[] = $trimmed;
            }
        }
        return $stmts;
    }

    /**
     * @param array $stmts
     * @return string
     */
    private static function computeChecksum(array $stmts)
    {
        return hash('sha256', implode(";\n", $stmts));
    }
}
