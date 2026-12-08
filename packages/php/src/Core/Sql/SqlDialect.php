<?php

namespace Plinth\DeckCore\Core\Sql;

/**
 * SQL 方言配置。
 */
class SqlDialect
{
    /**
     * 方言名称。
     *
     * @var string
     */
    private $name;

    /**
     * @param string $name 方言名。
     */
    public function __construct($name)
    {
        $this->name = strtolower((string)$name);
    }

    /**
     * 创建方言实例。
     *
     * @param string $name 方言名。
     * @return self
     */
    public static function make($name)
    {
        return new self($name);
    }

    /**
     * 标识符引用符。
     *
     * @return string
     */
    public function quoteChar()
    {
        if ($this->name === 'pgsql' || $this->name === 'postgres' || $this->name === 'postgresql') {
            return '"';
        }
        return '`';
    }
}
