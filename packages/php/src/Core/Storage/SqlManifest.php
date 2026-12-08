<?php

namespace Plinth\DeckCore\Core\Storage;

/** Parses a SQL artifact into an inspectable manifest of declared tables. */
class SqlManifest
{
    private $sql;
    private $tables = [];

    public static function loadDefault()
    {
        $directory = dirname(dirname(dirname(__DIR__))) . '/sql/mysql';
        $paths = [
            $directory . '/foundation.sql',
            $directory . '/module_runtime.sql',
            $directory . '/field_config.sql',
        ];
        $sql = [];
        foreach ($paths as $path) {
            if (!is_file($path)) {
                throw new \InvalidArgumentException('DeckCore SQL manifest not found: ' . $path);
            }
            $sql[] = (string)file_get_contents($path);
        }
        return new self(implode("\n", $sql));
    }

    public static function fromFile($path)
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException('DeckCore SQL manifest not found: ' . $path);
        }

        return new self(file_get_contents($path));
    }

    public function __construct($sql)
    {
        $this->sql = (string)$sql;
        $this->tables = $this->parseTables($this->sql);
    }

    public function sql()
    {
        return $this->sql;
    }

    public function tables()
    {
        return $this->tables;
    }

    public function hasTable($table)
    {
        return in_array($table, $this->tables, true);
    }

    private function parseTables($sql)
    {
        preg_match_all('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`([^`]+)`/i', $sql, $matches);
        return isset($matches[1]) ? array_values(array_unique($matches[1])) : [];
    }
}
