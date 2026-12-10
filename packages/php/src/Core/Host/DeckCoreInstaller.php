<?php

namespace Plinth\DeckCore\Core\Host;

use Plinth\DeckCore\Core\Access\DatabaseAccessPolicyRepository;
use Plinth\DeckCore\Core\Auth\DatabaseUserRepository;
use Plinth\DeckCore\Core\Support\InputGuard;
use Plinth\DeckCore\Core\Auth\AuthAdapterInterface;
use Plinth\DeckCore\Core\Auth\AuthLoginPolicyResolver;
use Plinth\DeckCore\Core\Auth\ArraySessionStore;
use Plinth\DeckCore\Core\Auth\EnterpriseOAuthAdapter;
use Plinth\DeckCore\Core\Auth\LocalAccountAuthAdapter;
use Plinth\DeckCore\Core\Auth\OidcAuthAdapter;
use Plinth\DeckCore\Core\Database\ConnectionInterface as DatabaseConnectionInterface;
use Plinth\DeckCore\Core\Database\DatabaseCapabilities;
use Plinth\DeckCore\Core\Database\DeckCoreMigrator;
use Plinth\DeckCore\Core\License\Ed25519Codec;
use Plinth\DeckCore\Core\License\LicenseManager;

/**
 * Programmable installation and diagnostic boundary for external hosts.
 *
 * Commands return safe summaries; account hashes and provider secrets never appear
 * in results. Filesystem publication rejects symlinks and activates verified staged directories.
 */
class DeckCoreInstaller
{
    /**
     * Run every built-in migration or preview its SQL without schema writes.
     *
     * @param DatabaseConnectionInterface $db Target database.
     * @param bool $dryRun Generate the full engine-specific plan only.
     * @return array Status, engine and applied/skipped keys, or located failure.
     */
    public function migrate(DatabaseConnectionInterface $db, bool $dryRun = false, array $options = []): array
    {
        try {
            $migratorOptions = [];
            if (array_key_exists('tablePrefix', $options)) {
                $migratorOptions['tablePrefix'] = $options['tablePrefix'];
            }
            $migrator = new DeckCoreMigrator($db, null, $migratorOptions);
            $result = $dryRun
                ? ['engine' => $migrator->capabilities()->engine(), 'plan' => $migrator->plan()]
                : $migrator->migrate();
            return array_merge(
                ['ok' => true, 'dryRun' => $dryRun, 'tablePrefix' => $migrator->tablePrefix()],
                $result
            );
        } catch (\Throwable $error) {
            // The migrator includes migration key and statement index in its failure message.
            return ['ok' => false, 'dryRun' => $dryRun, 'stage' => 'migrate', 'error' => $error->getMessage()];
        }
    }

    /**
     * Idempotently create the initial super administrator without resetting passwords.
     *
     * @param DatabaseConnectionInterface $db Migrated target database.
     * @param string $username Initial account name.
     * @param string $password Used only on creation; existing accounts retain their hash.
     * @param array $options nodeKey, nickname, email, repairExisting (explicit recovery).
     * @return array Safe account identity and role binding summary.
     * @throws \Throwable Conflicting/disabled accounts roll back the entire bootstrap.
     */
    public function bootstrapAdmin(
        DatabaseConnectionInterface $db,
        string $username,
        string $password,
        array $options = []
    ): array {
        $username = InputGuard::requireOptionalString($username, 'username');
        if ($username === '' || strlen($username) > 120) {
            throw new \InvalidArgumentException('Admin username must contain 1 to 120 bytes.');
        }
        $node = InputGuard::normalizeNodeKey($options['nodeKey'] ?? 'default');
        $repair = ($options['repairExisting'] ?? false) === true;
        $prefix = array_key_exists('tablePrefix', $options)
            ? trim((string) $options['tablePrefix'])
            : DeckCoreMigrator::DEFAULT_TABLE_PREFIX;
        if ($prefix !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,23}$/', $prefix) !== 1) {
            throw new \InvalidArgumentException('Invalid tablePrefix (must match [A-Za-z_][A-Za-z0-9_]{0,23}).');
        }
        return $db->transaction(function () use ($db, $username, $password, $options, $node, $repair, $prefix) {
            $users = new DatabaseUserRepository($db, $prefix . 'user');
            $access = new DatabaseAccessPolicyRepository($db, $prefix . 'role_policy', $prefix . 'subject_access');
            $user = $users->findByUsername($username);
            $created = $user === null;
            if ($created && (strlen($password) < 6 || strlen($password) > 72 || strpos($password, "\0") !== false)) {
                throw new \InvalidArgumentException('Initial password must contain 6 to 72 bytes and no NUL.');
            }
            if (!$created && (int) $user['status'] !== 1) {
                throw new \RuntimeException('Existing administrator is disabled; explicit account recovery required.');
            }
            $role = $access->findRole('super_admin', $node);
            if ($role !== null && ((int) $role['status'] !== 1 || !in_array('*', $role['permissions'], true))) {
                if (!$repair) {
                    throw new \RuntimeException('super_admin role conflict; use explicit repairExisting recovery.');
                }
            }
            if ($role === null || $repair) {
                $access->saveRole([
                    'role_key' => 'super_admin',
                    'role_name' => 'Super administrator',
                    'permissions' => ['*'],
                    'status' => 1,
                    'updated_by' => 'system_bootstrap',
                ], $node);
            }
            $binding = $access->findSubjectAccess($username, $node);
            if ($binding !== null && !$this->isAdminBinding($binding)) {
                if (!$repair) {
                    throw new \RuntimeException(
                        'Existing access binding conflicts; use explicit repairExisting recovery.'
                    );
                }
            }
            if ($created) {
                $user = $users->createUser([
                    'username' => $username,
                    'password' => $password,
                    'nickname' => $options['nickname'] ?? $username,
                    'email' => $options['email'] ?? '',
                    'roles' => ['super_admin'],
                    'status' => 1,
                ]);
            } elseif (!in_array('super_admin', $user['roles'], true)) {
                if (!$repair) {
                    throw new \RuntimeException('Existing user is not super_admin; explicit repairExisting required.');
                }
                $users->updateProfile($user['id'], [
                    'roles' => array_values(array_unique(array_merge($user['roles'], ['super_admin']))),
                ]);
            }
            if ($binding === null || $repair) {
                // Recovery deliberately replaces denies so the resulting account is actually usable.
                $access->saveSubjectAccess($username, [
                    'auth_mode' => 'flowdesk',
                    'roles' => array_values(array_unique(array_merge($binding['roles'] ?? [], ['super_admin']))),
                    'extra_grants' => $binding['extra_grants'] ?? [],
                    'extra_denies' => [],
                    'data_scope' => $binding['data_scope'] ?? [],
                    'updated_by' => 'system_bootstrap',
                ], $node);
            }
            return [
                'ok' => true,
                'userId' => $user['id'],
                'username' => $user['username'],
                'role' => 'super_admin',
                'nodeKey' => $node,
                'createdUser' => $created,
            ];
        });
    }

    /**
     * @param array $binding Stored effective access policy.
     * @return bool Whether the policy grants the complete administrator role without denies.
     */
    private function isAdminBinding(array $binding): bool
    {
        return $binding['auth_mode'] === 'flowdesk'
            && in_array('super_admin', $binding['roles'], true)
            && $binding['extra_denies'] === [];
    }

    /**
     * Copy a complete front-end distribution, preserving relative chunk/vendor paths.
     *
     * @param string $sourceDir Built distribution (not the Vue source directory).
     * @param string $targetDir Host public/static/flowdesk directory.
     * @param bool $overwrite Replace existing files explicitly; false preflights all conflicts.
     * @param array $options expectedVersion and optional relative-path SHA-256 checksums.
     * @return array Copied file count, canonical target path and manifest verification evidence.
     * @throws \RuntimeException Missing/incomplete builds or unsafe paths.
     */
    public function publishAssets(
        string $sourceDir,
        string $targetDir,
        bool $overwrite = false,
        array $options = []
    ): array {
        $inspection = $this->inspectAssetManifest($sourceDir, $options);
        if (!$inspection['ok']) {
            throw new \RuntimeException($inspection['error'] . ' ' . $inspection['remediation']);
        }
        $this->assertNoSymlinks($sourceDir);
        $this->assertNoSymlinks($targetDir);
        $source = realpath($sourceDir);
        $targetDir = rtrim($targetDir, '/\\');
        if (in_array('..', explode('/', $targetDir), true)) {
            throw new \RuntimeException('Parent traversal is forbidden in asset destinations.');
        }
        // Resolve existing ancestors before creating anything at the destination.
        $ancestor = $targetDir;
        $suffix = '';
        while (!file_exists($ancestor)) {
            $suffix = '/' . basename($ancestor) . $suffix;
            $ancestor = dirname($ancestor);
        }
        $target = realpath($ancestor) . $suffix;
        if ($source === $target || strpos($target . '/', $source . '/') === 0
            || strpos($source . '/', $target . '/') === 0 || !is_dir($ancestor)) {
            throw new \RuntimeException('Assets require separate, non-nested source and target directories.');
        }
        $files = $this->assetFiles($source);
        if (!isset($files['manifest.json'])) {
            $files['manifest.json'] = $source . '/assets-manifest.json';
        }
        $parent = dirname($target);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new \RuntimeException('Cannot create publication parent.');
        }
        // Keep a stable lock inode: unlinking it would let concurrent publishers lock different files.
        $lock = fopen($parent . '/.flowdesk-publish-' . hash('sha256', $target) . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open publication lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock asset publication.');
            }
            $existing = is_dir($target) ? $this->assetFiles($target) : [];
            foreach ($files as $relative => $path) {
                $destination = $target . '/' . $relative;
                $this->assertNoSymlinks($destination);
                if (file_exists($destination) && (!$overwrite || !is_file($destination))) {
                    throw new \RuntimeException('Assets destination conflict: ' . $relative . '; use --overwrite.');
                }
                $assetParent = dirname($destination);
                while ($assetParent !== $target && strlen($assetParent) > strlen($target)) {
                    if (file_exists($assetParent) && !is_dir($assetParent)) {
                        throw new \RuntimeException('Asset parent is not a directory: ' . $assetParent);
                    }
                    $assetParent = dirname($assetParent);
                }
            }
            $stage = $parent . '/.flowdesk-stage-' . bin2hex(random_bytes(12));
            $backup = $stage . '-previous';
            try {
                if (!mkdir($stage, 0755)) {
                    throw new \RuntimeException('Cannot stage assets.');
                }
                foreach (array_replace($existing, $files) as $relative => $path) {
                    $destination = $stage . '/' . $relative;
                    if (!is_dir(dirname($destination))) {
                        mkdir(dirname($destination), 0755, true);
                    }
                    if (!copy($path, $destination) || !chmod($destination, 0644)
                        || hash_file('sha256', $path) !== hash_file('sha256', $destination)) {
                        throw new \RuntimeException('Cannot stage asset: ' . $relative);
                    }
                }
                $verified = $this->inspectAssetManifest($stage, $options);
                if (!$verified['ok']) {
                    throw new \RuntimeException($verified['error'] . ' ' . $verified['remediation']);
                }
                // Portable PHP has no directory-exchange primitive. Both renames are under the publisher lock;
                // static HTTP readers may see a brief gap when replacing an existing directory.
                if (is_dir($target) && !rename($target, $backup)) {
                    throw new \RuntimeException('Cannot preserve previous assets.');
                }
                try {
                    if (!rename($stage, $target)) {
                        throw new \RuntimeException('Cannot activate staged assets.');
                    }
                } catch (\Throwable $error) {
                    if (is_dir($backup) && !rename($backup, $target)) {
                        throw new \RuntimeException('Restore assets manually from ' . $backup, 0, $error);
                    }
                    throw $error;
                }
            } finally {
                $this->removeAssetTree($stage);
            }
            $this->removeAssetTree($backup);
            return [
                'ok' => true, 'copiedFiles' => count($files), 'targetDir' => $target,
                'manifest_verified' => true, 'verified_files' => $verified['verified_files'],
                'version' => $verified['version'],
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Collect safe, nonempty publication files before changing destination state. */
    private function assetFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($directory) + 1);
            if ($file->isLink() || preg_match('~(^|/)\\.~', $relative)) {
                throw new \RuntimeException('Unsafe public asset: ' . $relative);
            }
            if ($file->isDir()) {
                continue;
            }
            if (!$file->isFile() || $file->getSize() === 0
                || !preg_match('/\\.(js|css|json|woff2?|ttf|svg|png|webp|jpg|gif|ico)$/iD', $relative)) {
                throw new \RuntimeException('Unsupported or empty public asset: ' . $relative);
            }
            $files[$relative] = $file->getPathname();
        }
        return $files;
    }

    /** Remove only private staging/backup directories created by this publication. */
    private function removeAssetTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($directory);
    }

    /**
     * Diagnose installation without running migrations or contacting identity providers.
     *
     * @param array $checks db, assetsDir, loginPolicy config, providers registration map,
     *     and optional licensePublicKey / licenseFile / licenseInstanceId settings.
     * @return array Structured ok/items; a failed item never suppresses unrelated checks.
     */
    public function doctor(array $checks): array
    {
        $items = [];
        $licensePublicKey = isset($checks['licensePublicKey'])
            ? trim((string) $checks['licensePublicKey'])
            : '';
        $licenseFile = isset($checks['licenseFile']) ? trim((string) $checks['licenseFile']) : '';
        $licenseConfigured = $licensePublicKey !== '' || $licenseFile !== '';
        $run = function ($name, callable $check) use (&$items) {
            try {
                $detail = $check();
                $items[] = ['name' => $name, 'ok' => !is_array($detail) || ($detail['ok'] ?? true),
                    'detail' => $detail];
            } catch (\Throwable $error) {
                $items[] = ['name' => $name, 'ok' => false, 'detail' => $error->getMessage()];
            }
        };
        $run('php', function () {
            if (PHP_VERSION_ID < 70200) {
                throw new \RuntimeException('PHP >= 7.2 is required.');
            }
            return PHP_VERSION;
        });
        $run('ed25519', function () use ($licenseConfigured) {
            $backend = Ed25519Codec::activeBackend();
            if ($backend === 'none') {
                if (!$licenseConfigured) {
                    return [
                        'ok' => true,
                        'optional' => true,
                        'required' => false,
                        'backend' => 'none',
                        'message' => 'Ed25519 is optional until a license public key or license file is configured.',
                    ];
                }
                throw new \RuntimeException(
                    'Ed25519 is unavailable. On PHP 7.2 install/enable ext-sodium (for example, '
                    . 'enable extension=sodium or install php7.2-sodium); otherwise use PHP with '
                    . 'OpenSSL 1.1.1+ Ed25519 support.'
                );
            }
            return ['backend' => $backend];
        });
        $run('pdo', function () {
            if (!extension_loaded('pdo')) {
                throw new \RuntimeException('Install the PDO extension and the database-specific PDO driver.');
            }
            return \PDO::getAvailableDrivers();
        });
        $db = $checks['db'] ?? null;
        $run('database', function () use ($db) {
            if (!$db instanceof DatabaseConnectionInterface) {
                throw new \RuntimeException('Provide a database connection via db / --dsn.');
            }
            $db->query('SELECT 1');
            $caps = DatabaseCapabilities::detect($db);
            if (!in_array($caps->engine(), ['mysql', 'mariadb', 'pgsql', 'sqlite'], true)) {
                throw new \RuntimeException('Unsupported database dialect: ' . $caps->engine());
            }
            return ['engine' => $caps->engine(), 'version' => $caps->version()];
        });
        $run('migrations', function () use ($db, $checks) {
            if (!$db instanceof DatabaseConnectionInterface) {
                throw new \RuntimeException('Database unavailable; run migrate after configuring --dsn.');
            }
            $migratorOptions = [];
            if (array_key_exists('tablePrefix', $checks)) {
                $migratorOptions['tablePrefix'] = $checks['tablePrefix'];
            }
            $migrator = new DeckCoreMigrator($db, null, $migratorOptions);
            $migTable = $migrator->migrationTable();
            // Probe first so a fresh database reports its missing ledger instead of creating one.
            try {
                $db->query('SELECT migration_key FROM ' . $migTable . ' WHERE 1 = 0');
            } catch (\Throwable $error) {
                throw new \RuntimeException(
                    'Migration ledger unavailable; run migrate: ' . $error->getMessage(),
                    0,
                    $error
                );
            }
            $rows = $migrator->status();
            $pending = [];
            foreach ($rows as $row) {
                if (!$row['applied'] || !$row['checksumMatch']) {
                    $pending[] = $row['key'];
                }
            }
            if ($pending !== []) {
                throw new \RuntimeException('Run migrate; missing or drifted migrations: ' . implode(', ', $pending));
            }
            return ['current' => count($rows)];
        });
        $run('assets', function () use ($checks) {
            return $this->inspectAssetManifest($checks['assetsDir'] ?? '', $checks['assetOptions'] ?? $checks);
        });
        $run('loginPolicy', function () use ($checks) {
            return $this->inspectLogin($checks['loginPolicy'] ?? [], $checks['providers'] ?? ['local' => true]);
        });
        $run('license', function () use ($checks) {
            $publicKey = isset($checks['licensePublicKey']) ? trim((string) $checks['licensePublicKey']) : '';
            $licenseFile = isset($checks['licenseFile']) ? trim((string) $checks['licenseFile']) : '';
            $instanceId = isset($checks['licenseInstanceId'])
                ? trim((string) $checks['licenseInstanceId'])
                : '';
            if ($publicKey === '') {
                if ($licenseFile !== '' || $instanceId !== '') {
                    throw new \RuntimeException('licensePublicKey is required when licenseFile is configured.');
                }
                return ['ok' => true, 'configured' => false];
            }

            $context = [];
            if ($instanceId !== '') {
                $context['instance_id'] = $instanceId;
            }
            $manager = new LicenseManager($publicKey, $context);
            $backend = Ed25519Codec::activeBackend();
            if ($licenseFile === '') {
                return ['ok' => true, 'configured' => true, 'checked' => false, 'backend' => $backend];
            }

            $status = $manager->verifyFile($licenseFile);
            return array_merge([
                'ok' => $status->isValid(),
                'configured' => true,
                'checked' => true,
                'backend' => $backend,
            ], $status->toArray());
        });
        $ok = true;
        foreach ($items as $item) {
            $ok = $ok && $item['ok'];
        }
        return ['ok' => $ok, 'items' => $items];
    }

    /**
     * Verify the complete reachable manifest graph, version metadata and optional SHA-256 pins.
     *
     * @param string $dir Built asset directory; legacy assets-manifest.json is also supported.
     * @param array $options expectedVersion and checksums (relative path => SHA-256).
     * @return array Structured diagnostics including missing paths and a repair command.
     */
    public function inspectAssetManifest(string $dir, array $options = []): array
    {
        $missing = [];
        $verified = [];
        $version = null;
        $remediation = 'Run npm ci && npm run build in flowdesk/vue-runtime, then '
            . 'php bin/deckcore publish-assets --assets-src <dist> --assets-dest <public-dir> --overwrite.';
        try {
            $this->assertNoSymlinks($dir);
            $directory = realpath($dir);
            if ($directory === false || !is_dir($directory)) {
                $missing[] = 'manifest.json';
                throw new \RuntimeException('Asset directory is missing.');
            }
            $file = is_file($directory . '/manifest.json') || !is_file($directory . '/assets-manifest.json')
                ? 'manifest.json' : 'assets-manifest.json';
            $readJson = function ($name) use ($directory, &$missing) {
                $path = $directory . '/' . $name;
                $this->assertNoSymlinks($path);
                clearstatcache(true, $path);
                if (!is_file($path) || filesize($path) === 0) {
                    $missing[] = $name;
                    throw new \RuntimeException('Missing or empty ' . $name);
                }
                $data = json_decode(file_get_contents($path), true);
                if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
                    throw new \RuntimeException('Invalid JSON in ' . $name);
                }
                return $data;
            };
            $data = $readJson($file);
            $verified[] = $file;
            $version = $data['version'] ?? null;
            if ($version !== null && (!is_string($version) || $version === '')) {
                throw new \RuntimeException('Manifest version must be a nonempty string.');
            }
            $checksums = [];
            $nodeChecksums = [];
            if (file_exists($directory . '/version.json')) {
                $metadata = $readJson('version.json');
                $verified[] = 'version.json';
                $declared = $metadata['version'] ?? null;
                if (!is_string($declared) || $declared === ''
                    || ($version !== null && $version !== $declared)) {
                    throw new \RuntimeException('Asset version metadata mismatch.');
                }
                $version = $declared;
                $checksums = $metadata['checksums'] ?? [];
            }
            if (isset($options['expectedVersion']) && $options['expectedVersion'] !== $version) {
                throw new \RuntimeException('Asset expectedVersion mismatch.');
            }
            $verify = function ($relative) use ($directory, &$missing, &$verified) {
                // Reject URL/absolute/parent paths and links rather than resolving outside the distribution.
                if (!is_string($relative)
                    || !preg_match('~^[A-Za-z0-9_][A-Za-z0-9_./-]*$~D', $relative)
                    || in_array('..', explode('/', $relative), true)) {
                    throw new \RuntimeException('Unsafe asset reference.');
                }
                $path = $directory . '/' . $relative;
                $this->assertNoSymlinks($path);
                clearstatcache(true, $path);
                if (!is_file($path) || filesize($path) === 0) {
                    $missing[] = $relative;
                } else {
                    $verified[] = $relative;
                }
            };
            $seen = [];
            $visit = function ($node, $key) use (&$visit, &$seen, &$nodeChecksums, $data, $verify) {
                if (isset($seen[$key])) {
                    return;
                }
                $seen[$key] = true;
                if (!is_array($node) || !isset($node['file'])) {
                    throw new \RuntimeException('Manifest node must declare file: ' . $key);
                }
                $verify($node['file']);
                if (isset($node['sha256'])) {
                    if (isset($nodeChecksums[$node['file']])
                        && $nodeChecksums[$node['file']] !== $node['sha256']) {
                        throw new \RuntimeException('Conflicting manifest SHA-256: ' . $node['file']);
                    }
                    $nodeChecksums[$node['file']] = $node['sha256'];
                }
                foreach (['css', 'assets', 'imports', 'dynamicImports'] as $field) {
                    if (!isset($node[$field])) {
                        continue;
                    }
                    if (!is_array($node[$field])) {
                        throw new \RuntimeException('Manifest references must be arrays: ' . $field);
                    }
                    foreach ($node[$field] as $reference) {
                        if (in_array($field, ['imports', 'dynamicImports'], true)
                            && is_string($reference) && array_key_exists($reference, $data)) {
                            $visit($data[$reference], 'manifest:' . $reference);
                        } elseif (is_array($reference)) {
                            $visit($reference, 'inline:' . count($seen));
                        } else {
                            $verify($reference);
                        }
                    }
                }
            };
            $entries = [];
            foreach ($data as $key => $node) {
                if (is_array($node) && (in_array($key, ['entry', 'moduleEntry'], true)
                    || !empty($node['isEntry']))) {
                    $entries[] = $node['file'] ?? '';
                    $visit($node, 'manifest:' . $key);
                }
            }
            // The packaged nested manifest keeps styles/chunks beside entry rather than inside it.
            foreach (['css', 'assets', 'imports', 'dynamicImports', 'initialChunks', 'standaloneChunks',
                'chunks', 'styles', 'vendors', 'pages'] as $field) {
                if (!isset($data[$field])) {
                    continue;
                }
                if (!is_array($data[$field])) {
                    throw new \RuntimeException('Manifest references must be arrays: ' . $field);
                }
                foreach ($data[$field] as $key => $reference) {
                    if (is_array($reference)) {
                        $visit($reference, 'inline:' . count($seen));
                    } elseif (is_string($reference) && isset($data[$reference])
                        && in_array($field, ['imports', 'dynamicImports'], true)) {
                        $visit($data[$reference], 'manifest:' . $reference);
                    } else {
                        $verify($reference);
                    }
                }
            }
            if ($entries === []) {
                throw new \RuntimeException('Manifest must declare an entry.file or Vite isEntry.');
            }
            foreach ([$checksums, $nodeChecksums, $options['checksums'] ?? []] as $pins) {
                if (!is_array($pins)) {
                    throw new \RuntimeException('checksums must map paths to SHA-256 hashes.');
                }
                foreach ($pins as $relative => $hash) {
                    $verify($relative);
                    if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/iD', $hash)
                        || (!in_array($relative, $missing, true)
                            && !hash_equals(strtolower($hash), hash_file('sha256', $directory . '/' . $relative)))) {
                        throw new \RuntimeException('SHA-256 mismatch: ' . $relative);
                    }
                }
            }
            if ($missing !== []) {
                throw new \RuntimeException('Missing or empty assets: ' . implode(', ', array_unique($missing)));
            }
            return [
                'ok' => true, 'missing' => [], 'manifest' => $file, 'entries' => $entries,
                'verified_files' => array_values(array_unique($verified)), 'version' => $version,
            ];
        } catch (\Throwable $error) {
            return [
                'ok' => false, 'missing' => array_values(array_unique($missing)),
                'error' => $error->getMessage(), 'remediation' => $remediation,
                'verified_files' => array_values(array_unique($verified)), 'version' => $version,
            ];
        }
    }

    /**
     * @param array $policy Login policy in AuthLoginPolicyResolver format.
     * @param array $providers Same registrations passed to DeckCoreStarterKit.
     * @return array Validated policy methods and provider names.
     */
    private function inspectLogin(array $policy, array $providers): array
    {
        new AuthLoginPolicyResolver($policy);
        $methods = $policy['defaultMethods'] ?? ['local'];
        foreach ($policy['hostPolicies'] ?? [] as $rule) {
            $methods = array_merge($methods, $rule['methods'] ?? ($policy['defaultMethods'] ?? ['local']));
        }
        if ($methods === []) {
            throw new \RuntimeException('Login policy exposes no login methods.');
        }
        foreach ($providers as $name => $provider) {
            if ($name === 'local' && ($provider === true || $provider instanceof LocalAccountAuthAdapter)) {
                continue;
            }
            if (in_array($name, ['feishu', 'oidc'], true)) {
                if (is_array($provider)) {
                    $provider = $name === 'feishu'
                        ? OidcAuthAdapter::feishu($provider, new ArraySessionStore())
                        : new OidcAuthAdapter($provider, new ArraySessionStore());
                }
                if ($provider instanceof OidcAuthAdapter) {
                    continue;
                }
            }
            if (in_array($name, ['wecom', 'dingtalk'], true)) {
                if (is_array($provider)) {
                    $provider = new EnterpriseOAuthAdapter(
                        array_merge($provider, ['provider' => $name]),
                        new ArraySessionStore()
                    );
                }
                if ($provider instanceof EnterpriseOAuthAdapter) {
                    continue;
                }
            }
            if ($name === 'external' && $provider instanceof AuthAdapterInterface) {
                continue;
            }
            throw new \RuntimeException('Invalid provider registration: ' . $name);
        }
        foreach ($methods as $method) {
            $name = $method === 'feishu_in_app' ? 'feishu' : $method;
            if (!isset($providers[$name])) {
                throw new \RuntimeException('Login policy requires missing provider: ' . $name);
            }
        }
        return ['methods' => array_values(array_unique($methods)), 'providers' => array_keys($providers)];
    }

    /**
     * Reject links in every existing ancestor, including broken final symlinks.
     *
     * @param string $path Source or destination path.
     * @return void
     */
    private function assertNoSymlinks(string $path): void
    {
        $path = rtrim($path, '/\\');
        if ($path === '') {
            throw new \RuntimeException('Asset path cannot be empty.');
        }
        while ($path !== '.' && $path !== '/' && $path !== '') {
            if (is_link($path)) {
                throw new \RuntimeException('Symlink asset paths are forbidden: ' . $path);
            }
            $parent = dirname($path);
            if ($parent === $path) {
                break;
            }
            $path = $parent;
        }
    }
}
