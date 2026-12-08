<?php

namespace Plinth\DeckCore\Core\Migration;

/**
 * Resolves the idempotent runtime-store schema for each supported write database.
 */
class ModuleRuntimeSchemaCatalog
{
    public static function statements($driver)
    {
        $driver = self::normalizeDriver($driver);
        $directory = dirname(__DIR__, 3) . '/sql/' . ($driver === 'pgsql' ? 'pgsql' : 'mysql');
        $file = $directory . '/module_runtime.sql';
        if (!is_file($file)) {
            throw new \RuntimeException('DeckCore module runtime SQL is missing: ' . $file);
        }
        return SqlStatementParser::split((string)file_get_contents($file));
    }

    public static function normalizeDriver($driver)
    {
        $driver = strtolower(trim((string)$driver));
        if ($driver === 'postgres' || $driver === 'postgresql') {
            $driver = 'pgsql';
        }
        if (!in_array($driver, ['mysql', 'pgsql'], true)) {
            throw new \InvalidArgumentException('Unsupported DeckCore module runtime driver: ' . $driver);
        }
        return $driver;
    }
}
