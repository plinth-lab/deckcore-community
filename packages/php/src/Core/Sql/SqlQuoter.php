<?php

namespace Plinth\DeckCore\Core\Sql;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * SQL 标识符和值转义工具。
 */
class SqlQuoter
{
    /**
     * SQL 方言。
     *
     * @var SqlDialect
     */
    private $dialect;

    /**
     * @param SqlDialect|string $dialect SQL 方言。
     */
    public function __construct($dialect = 'mysql')
    {
        $this->dialect = $dialect instanceof SqlDialect ? $dialect : SqlDialect::make($dialect);
    }

    /**
     * 引用字段名，支持 a.field。
     *
     * @param string $field 字段名。
     * @return string
     */
    public function identifier($field)
    {
        $parts = explode('.', (string)$field);
        $quoted = [];
        $quote = $this->dialect->quoteChar();
        foreach ($parts as $part) {
            $part = DataValue::safeIdentifier($part);
            if ($part === '') {
                return '';
            }
            $quoted[] = $quote . str_replace($quote, $quote . $quote, $part) . $quote;
        }
        return implode('.', $quoted);
    }

    /**
     * 转义 SQL 字符串值并加引号。
     *
     * @param mixed $value 原始值。
     * @return string
     */
    public function value($value)
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return "'" . $this->escape((string)$value) . "'";
    }

    /**
     * 转义 LIKE 值。
     *
     * 这里保留 SearchConditionBuilder 已生成的 % 模式，只转义 SQL 字符串边界。
     *
     * @param mixed $value LIKE 原始值。
     * @return string
     */
    public function likeValue($value)
    {
        return $this->value($value);
    }

    /**
     * 转义字符串内容。
     *
     * @param string $value 原始字符串。
     * @return string
     */
    private function escape($value)
    {
        static $replaces = [
            "\x00" => '\x00',
            "\n" => '\n',
            "\r" => '\r',
            "\\" => '\\\\',
            "'" => "\'",
            '"' => '\"',
            "\x1a" => '\x1a',
        ];
        return strtr($value, $replaces);
    }
}
