<?php

namespace Plinth\DeckCore\Core\Database;

/**
 * Configuration-driven + auto-detected database capability matrix.
 *
 * Resolution priority (highest to lowest):
 *   1) Explicit per-capability overrides (`overrides` in config)
 *   2) Registered custom version rules via registerRule() (future DB versions)
 *   3) Built-in engine + version baseline rules (MySQL 5.6~9.x, MariaDB, PostgreSQL, SQLite)
 */
class DatabaseCapabilities
{
    /** @var string Normalized engine: mysql | mariadb | pgsql | sqlite */
    private $engine;
    /** @var string Detected or configured semver-like string (e.g. '5.6.43', '8.0.36', '16.2') */
    private $version;
    /** @var array<string, mixed> */
    private $capabilities;
    /** @var string Source of engine/version ('config' | 'detected' | 'default') */
    private $source;

    /**
     * Extensible rules for future database versions.
     * Format: [engine => [['minVersion' => '9.0.0', 'capabilities' => [...]], ...]]
     *
     * @var array<string, array>
     */
    private static $customRules = [];

    /**
     * @param string $engine mysql | mariadb | pgsql | sqlite
     * @param string $version
     * @param array $overrides Optional explicit capability overrides
     * @param string $source 'config' | 'detected' | 'default'
     */
    public function __construct($engine, $version = '', array $overrides = [], $source = 'config')
    {
        $this->engine = self::normalizeEngine($engine);
        $rawVersion = trim((string)$version);
        if ($source === 'config' && $rawVersion !== '' && self::extractSemver($rawVersion, $this->engine) === '') {
            throw new \InvalidArgumentException('Invalid configured database version: ' . $rawVersion);
        }
        $this->version = self::normalizeVersion($rawVersion, $this->engine);
        $this->source = in_array($source, ['config', 'detected', 'default'], true) ? $source : 'config';
        $this->capabilities = self::computeCapabilities($this->engine, $this->version, $overrides);
    }

    /**
     * Build capabilities from explicit configuration (no DB round-trip required).
     *
     * @param array $config Keys: driver/engine, version, overrides
     * @return self
     */
    public static function fromConfig(array $config)
    {
        $rawEngine = '';
        if (isset($config['engine']) && is_string($config['engine'])) {
            $rawEngine = $config['engine'];
        } elseif (isset($config['driver']) && is_string($config['driver'])) {
            $rawEngine = $config['driver'];
        }
        $rawVersion = isset($config['version']) && (is_string($config['version']) || is_int($config['version']) || is_float($config['version']))
            ? (string)$config['version']
            : '';
        $overrides = isset($config['overrides']) && is_array($config['overrides']) ? $config['overrides'] : [];

        // Detect MariaDB from version banner even when driver is configured as 'mysql'
        $engine = self::resolveEngineWithBanner($rawEngine, $rawVersion);
        return new self($engine, $rawVersion, $overrides, $rawEngine !== '' ? 'config' : 'default');
    }

    /**
     * Auto-detect engine & version from ConnectionInterface, honoring config hints and overrides.
     *
     * @param ConnectionInterface $conn
     * @param array $config Optional keys: driver/engine, version, overrides
     * @return self
     */
    public static function detect(ConnectionInterface $conn, array $config = [])
    {
        $overrides = isset($config['overrides']) && is_array($config['overrides']) ? $config['overrides'] : [];
        $cfgEngine = '';
        if (isset($config['engine']) && is_string($config['engine'])) {
            $cfgEngine = trim($config['engine']);
        } elseif (isset($config['driver']) && is_string($config['driver'])) {
            $cfgEngine = trim($config['driver']);
        }
        $cfgVersion = isset($config['version']) && (is_string($config['version']) || is_int($config['version']) || is_float($config['version']))
            ? trim((string)$config['version'])
            : '';

        if ($cfgEngine !== '' && $cfgVersion !== '') {
            return new self(self::resolveEngineWithBanner($cfgEngine, $cfgVersion), $cfgVersion, $overrides, 'config');
        }

        $driver = $cfgEngine;
        if ($driver === '' && $conn instanceof PdoConnection) {
            $driver = $conn->driver();
        }
        if ($driver === '' && method_exists($conn, 'driver')) {
            try {
                $driver = (string)$conn->driver();
            } catch (\Throwable $e) {
                $driver = '';
            }
        }

        $banner = $cfgVersion;
        if ($banner === '') {
            $banner = self::probeVersionBanner($conn, $driver);
        }

        if ($driver === '') {
            $driver = self::inferEngineFromBanner($banner);
        }
        $engine = self::resolveEngineWithBanner($driver, $banner);
        $source = ($banner !== '' && $cfgVersion === '') ? 'detected' : ($cfgEngine !== '' ? 'config' : 'default');
        return new self($engine, $banner, $overrides, $source);
    }

    /**
     * Register an extensible capability rule for a database engine and minimum version.
     * Enables adopting future DB versions (e.g. MySQL 9.x / PostgreSQL 18) without modifying Core.
     *
     * @param string $engine mysql | mariadb | pgsql | sqlite
     * @param string $minVersion Semver string e.g. '9.0.0'
     * @param array $capabilities Capability key => value pairs applied when version >= minVersion
     * @return void
     */
    public static function registerRule($engine, $minVersion, array $capabilities)
    {
        $normEngine = self::normalizeEngine($engine);
        $normMin = self::extractSemver((string)$minVersion, $normEngine);
        if ($normMin === '') {
            throw new \InvalidArgumentException('DatabaseCapabilities::registerRule requires a valid minVersion.');
        }
        self::$customRules[$normEngine][] = [
            'minVersion' => $normMin,
            'capabilities' => $capabilities,
        ];
    }

    /**
     * Clear all custom registered rules (primarily for test isolation).
     *
     * @return void
     */
    public static function clearCustomRules()
    {
        self::$customRules = [];
    }

    /** @return string */
    public function engine()
    {
        return $this->engine;
    }

    /** @return string */
    public function version()
    {
        return $this->version;
    }

    /** @return string */
    public function source()
    {
        return $this->source;
    }

    /** @return bool */
    public function isMySqlFamily()
    {
        return $this->engine === 'mysql' || $this->engine === 'mariadb';
    }

    /** @return bool */
    public function isPostgres()
    {
        return $this->engine === 'pgsql';
    }

    /** @return bool */
    public function isSqlite()
    {
        return $this->engine === 'sqlite';
    }

    /**
     * Check a boolean capability flag.
     *
     * @param string $capability
     * @return bool
     */
    public function supports($capability)
    {
        $key = (string)$capability;
        return !empty($this->capabilities[$key]);
    }

    /**
     * Get any capability value (boolean, int, or string).
     *
     * @param string $capability
     * @param mixed $default
     * @return mixed
     */
    public function get($capability, $default = null)
    {
        $key = (string)$capability;
        return array_key_exists($key, $this->capabilities) ? $this->capabilities[$key] : $default;
    }

    /**
     * Compare current engine version against a target semver.
     *
     * @param string $targetVersion
     * @param string $operator e.g. '>=', '<', '=='
     * @return bool
     */
    public function versionCompare($targetVersion, $operator = '>=')
    {
        $target = self::extractSemver((string)$targetVersion, $this->engine);
        if ($target === '') {
            return false;
        }
        return (bool)version_compare($this->version, $target, (string)$operator);
    }

    /** @return array */
    public function toArray()
    {
        return [
            'engine' => $this->engine,
            'version' => $this->version,
            'source' => $this->source,
            'capabilities' => $this->capabilities,
        ];
    }

    private static function computeCapabilities($engine, $version, array $overrides)
    {
        $caps = [
            'json_column' => false,
            'json_functions' => false,
            'cte' => false,
            'window_functions' => false,
            'returning' => false,
            'skip_locked' => false,
            'row_lock_for_update' => false,
            'transactional_ddl' => false,
            'utf8mb4_index_max_chars' => 0,
            'innodb_index_max_bytes' => 0,
            'upsert_syntax' => 'on_duplicate_key',
            'case_sensitive_collation' => '',
            'identifier_quote' => '`',
        ];

        if ($engine === 'mysql') {
            $caps['row_lock_for_update'] = true;
            $caps['transactional_ddl'] = false;
            $caps['upsert_syntax'] = 'on_duplicate_key';
            $caps['case_sensitive_collation'] = 'utf8mb4_bin';
            $caps['identifier_quote'] = '`';
            $caps['utf8mb4_index_max_chars'] = version_compare($version, '5.7.7', '>=') ? 768 : 191;
            $caps['innodb_index_max_bytes'] = version_compare($version, '5.7.7', '>=') ? 3072 : 767;
            $caps['json_column'] = version_compare($version, '5.7.8', '>=');
            $caps['json_functions'] = version_compare($version, '5.7.8', '>=');
            $caps['cte'] = version_compare($version, '8.0.0', '>=');
            $caps['window_functions'] = version_compare($version, '8.0.0', '>=');
            $caps['skip_locked'] = version_compare($version, '8.0.1', '>=');
        } elseif ($engine === 'mariadb') {
            $caps['row_lock_for_update'] = true;
            $caps['transactional_ddl'] = false;
            $caps['upsert_syntax'] = 'on_duplicate_key';
            $caps['case_sensitive_collation'] = 'utf8mb4_bin';
            $caps['identifier_quote'] = '`';
            $caps['utf8mb4_index_max_chars'] = version_compare($version, '10.2.2', '>=') ? 768 : 191;
            $caps['innodb_index_max_bytes'] = version_compare($version, '10.2.2', '>=') ? 3072 : 767;
            $caps['json_column'] = version_compare($version, '10.2.7', '>=');
            $caps['json_functions'] = version_compare($version, '10.2.3', '>=');
            $caps['cte'] = version_compare($version, '10.2.1', '>=');
            $caps['window_functions'] = version_compare($version, '10.2.0', '>=');
            $caps['returning'] = version_compare($version, '10.5.0', '>=');
            $caps['skip_locked'] = version_compare($version, '10.6.0', '>=');
        } elseif ($engine === 'pgsql') {
            $caps['row_lock_for_update'] = true;
            $caps['transactional_ddl'] = true;
            $caps['upsert_syntax'] = 'on_conflict';
            $caps['identifier_quote'] = '"';
            $caps['json_column'] = version_compare($version, '9.4.0', '>=');
            $caps['json_functions'] = version_compare($version, '9.4.0', '>=');
            $caps['cte'] = version_compare($version, '9.0.0', '>=');
            $caps['window_functions'] = version_compare($version, '9.0.0', '>=');
            $caps['returning'] = version_compare($version, '9.0.0', '>=');
            $caps['skip_locked'] = version_compare($version, '9.5.0', '>=');
        } elseif ($engine === 'sqlite') {
            $caps['row_lock_for_update'] = false;
            $caps['transactional_ddl'] = true;
            $caps['upsert_syntax'] = version_compare($version, '3.24.0', '>=') ? 'on_conflict' : 'unsupported';
            $caps['identifier_quote'] = '"';
            $caps['json_column'] = false;
            $caps['json_functions'] = version_compare($version, '3.38.0', '>=');
            $caps['cte'] = version_compare($version, '3.8.3', '>=');
            $caps['window_functions'] = version_compare($version, '3.25.0', '>=');
            $caps['returning'] = version_compare($version, '3.35.0', '>=');
        }

        // Apply custom version rules sorted ascending by minVersion so newer rules override older ones
        if (!empty(self::$customRules[$engine])) {
            $rules = self::$customRules[$engine];
            usort($rules, function ($a, $b) {
                return version_compare($a['minVersion'], $b['minVersion']);
            });
            foreach ($rules as $rule) {
                if (version_compare($version, $rule['minVersion'], '>=')) {
                    foreach ($rule['capabilities'] as $k => $v) {
                        $caps[(string)$k] = $v;
                    }
                }
            }
        }

        // Apply explicit overrides last (highest priority)
        foreach ($overrides as $k => $v) {
            if (is_string($k) && trim($k) !== '') {
                $caps[trim($k)] = $v;
            }
        }

        return $caps;
    }

    private static function normalizeEngine($engine)
    {
        $e = strtolower(trim((string)$engine));
        if ($e === 'postgresql' || $e === 'postgres' || $e === 'pgsql' || $e === 'pdo_pgsql') {
            return 'pgsql';
        }
        if ($e === 'sqlite' || $e === 'sqlite3' || $e === 'pdo_sqlite') {
            return 'sqlite';
        }
        if ($e === 'mariadb') {
            return 'mariadb';
        }
        return 'mysql';
    }

    private static function resolveEngineWithBanner($engine, $banner)
    {
        $norm = self::normalizeEngine($engine);
        if ($norm === 'mysql' && stripos((string)$banner, 'mariadb') !== false) {
            return 'mariadb';
        }
        return $norm;
    }

    private static function inferEngineFromBanner($banner)
    {
        $b = strtolower((string)$banner);
        if (strpos($b, 'postgresql') !== false) {
            return 'pgsql';
        }
        if (strpos($b, 'mariadb') !== false) {
            return 'mariadb';
        }
        if (strpos($b, 'sqlite') !== false) {
            return 'sqlite';
        }
        return 'mysql';
    }

    private static function normalizeVersion($version, $engine)
    {
        $extracted = self::extractSemver((string)$version, $engine);
        if ($extracted !== '') {
            return $extracted;
        }
        // Conservative defaults when version cannot be detected
        if ($engine === 'pgsql') {
            return '11.0.0';
        }
        if ($engine === 'sqlite') {
            return '3.22.0';
        }
        if ($engine === 'mariadb') {
            return '10.2.0';
        }
        return '5.6.0';
    }

    private static function extractSemver($raw, $engine = '')
    {
        $text = trim((string)$raw);
        if ($text === '') {
            return '';
        }
        // Handle MariaDB replication-prefixed banners such as "5.5.5-10.6.12-MariaDB"
        if (($engine === 'mariadb' || stripos($text, 'mariadb') !== false)
            && preg_match('/(\d+)\.(\d+)(?:\.(\d+))?(?=[^0-9]*mariadb)/i', $text, $mm) === 1
        ) {
            $patch = isset($mm[3]) && $mm[3] !== '' ? $mm[3] : '0';
            return $mm[1] . '.' . $mm[2] . '.' . $patch;
        }
        if (preg_match('/(\d+)\.(\d+)(?:\.(\d+))?/', $text, $m) === 1) {
            $patch = isset($m[3]) && $m[3] !== '' ? $m[3] : '0';
            return $m[1] . '.' . $m[2] . '.' . $patch;
        }
        // Support major-only versions such as PostgreSQL "16"
        if (preg_match('/^(\d{1,3})$/', $text, $mj) === 1) {
            return $mj[1] . '.0.0';
        }
        return '';
    }

    private static function probeVersionBanner(ConnectionInterface $conn, $driverHint)
    {
        $hint = strtolower(trim((string)$driverHint));
        if ($hint === 'sqlite' || $hint === 'sqlite3') {
            $v = self::trySingleValue($conn, 'SELECT sqlite_version() AS v');
            return $v !== '' ? 'sqlite ' . $v : '';
        }
        if ($hint === 'pgsql' || $hint === 'postgres' || $hint === 'postgresql') {
            return self::trySingleValue($conn, 'SELECT version() AS v');
        }
        $v = self::trySingleValue($conn, 'SELECT VERSION() AS v');
        if ($v !== '') {
            return $v;
        }
        $sv = self::trySingleValue($conn, 'SELECT sqlite_version() AS v');
        return $sv !== '' ? 'sqlite ' . $sv : '';
    }

    private static function trySingleValue(ConnectionInterface $conn, $sql)
    {
        try {
            $rows = $conn->query($sql);
            if (is_array($rows) && !empty($rows) && is_array($rows[0])) {
                $first = reset($rows[0]);
                if (is_scalar($first)) {
                    return trim((string)$first);
                }
            }
        } catch (\Throwable $e) {
            // Fall through gracefully
        }
        return '';
    }
}
