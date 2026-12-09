<?php

namespace Plinth\DeckCore\Core\Report;

/** Declarative report source, dimension and metric contract consumed by ReportEngine. */
class ReportDefinition
{
    private $key;
    private $title;
    private $from = '';
    private $joins = [];
    private $dimensions = [];
    private $commonHeaders = [];
    private $contentOptions = [];
    private $contentHeaders = [];
    private $searchAliases = [];
    private $extFields = [];
    private $metricCompiler = null;

    public static function make($key, $title)
    {
        return new self($key, $title);
    }

    public function __construct($key, $title)
    {
        $this->key = (string)$key;
        $this->title = (string)$title;
    }

    public function from($from)
    {
        $this->from = (string)$from;
        return $this;
    }

    public function joins(array $joins)
    {
        $this->joins = $joins;
        return $this;
    }

    public function dimensions(array $dimensions)
    {
        $this->dimensions = $dimensions;
        return $this;
    }

    public function commonHeaders(array $headers)
    {
        $this->commonHeaders = $headers;
        return $this;
    }

    public function contentOptions(array $options)
    {
        $this->contentOptions = $options;
        return $this;
    }

    public function contentHeaders(array $headers)
    {
        $this->contentHeaders = $headers;
        return $this;
    }

    public function searchAliases(array $aliases)
    {
        $this->searchAliases = $aliases;
        return $this;
    }

    public function extFields(array $fields)
    {
        $this->extFields = array_values($fields);
        return $this;
    }

    /**
     * 注册自定义指标聚合编译器，用于纵表 CASE WHEN、bitmap_union_count 等非 sum(a.<field>) 场景。
     *
     * 回调签名：fn(string $field, string $aliasedField, ReportDefinition $definition, array $context): string|false|null
     * - 返回非空字符串：直接使用该 SQL 聚合表达式（若未自带别名则自动补 ` as <field>`）
     * - 返回 null 或空字符串：回退到默认 `sum(<aliasedField>) <field>`
     * - 返回 false：跳过主表 SELECT（例如由 secondaryFact 或后置计算补齐）
     *
     * @param callable $compiler
     * @return $this
     */
    public function metricCompiler(callable $compiler)
    {
        $this->metricCompiler = $compiler;
        return $this;
    }

    /**
     * 编译单个指标的 SQL SELECT 片段。
     * 仅当 metricCompiler 显式返回 false 时返回 null（跳过主表 SELECT）；
     * 当 metricCompiler 未设置或返回 null/空字符串时，回退为默认 `sum(<aliasedField>) <field>`。
     *
     * @param string $field
     * @param array $context
     * @return string|null
     */
    public function compileMetricSql($field, array $context = [])
    {
        $field = (string)$field;
        $aliased = $this->aliasField($field);
        if ($this->metricCompiler !== null) {
            $compiled = call_user_func($this->metricCompiler, $field, $aliased, $this, $context);
            if ($compiled === false) {
                return null;
            }
            if (is_string($compiled) && trim($compiled) !== '') {
                $expr = trim($compiled);
                if (!preg_match('/\s+(?:as\s+)?[`"]?' . preg_quote($field, '/') . '[`"]?\s*$/i', $expr)) {
                    $expr .= ' as ' . $field;
                }
                return $expr;
            }
        }
        return 'sum(' . $aliased . ') ' . $field;
    }

    public function key()
    {
        return $this->key;
    }

    public function title()
    {
        return $this->title;
    }

    public function fromTable()
    {
        return $this->from;
    }

    public function joinSql()
    {
        $parts = [];
        foreach ($this->joins as $type => $joins) {
            if (is_int($type)) {
                foreach ((array)$joins as $join) {
                    $join = trim((string)$join);
                    if ($join !== '') {
                        $parts[] = ' ' . $join . ' ';
                    }
                }
                continue;
            }
            foreach ((array)$joins as $join) {
                $parts[] = ' ' . $type . ' ' . $join . ' ';
            }
        }
        return implode('', $parts);
    }

    public function dimensionsConfig()
    {
        return $this->dimensions;
    }

    public function commonHeadersConfig()
    {
        return $this->commonHeaders;
    }

    public function contentOptionsConfig()
    {
        return $this->contentOptions;
    }

    public function contentHeadersConfig()
    {
        return $this->contentHeaders;
    }

    public function isExtField($field)
    {
        return in_array((string)$field, $this->extFields, true);
    }

    public function dimensionExpression($field)
    {
        $config = isset($this->dimensions[$field]) ? $this->dimensions[$field] : null;
        if (is_array($config) && isset($config['expr']) && $config['expr'] !== '') {
            $expr = (string)$config['expr'];
            if (!preg_match('/\s+as\s+[`"]?[A-Za-z_][A-Za-z0-9_`"]*\s*$/i', $expr)) {
                $expr .= ' as ' . $field;
            }
            return $expr;
        }
        return $this->aliasField($field) . ' as ' . $field;
    }

    public function dimensionLabel($field)
    {
        $config = isset($this->dimensions[$field]) ? $this->dimensions[$field] : $field;
        if (is_array($config) && isset($config['label']) && $config['label'] !== '') {
            return (string)$config['label'];
        }
        return (string)$config;
    }

    public function aliasField($field)
    {
        $field = (string)$field;
        if (strpos($field, '.') !== false) {
            return $field;
        }
        $alias = isset($this->searchAliases[$field]) ? $this->searchAliases[$field] : [];
        if (is_string($alias) && $alias !== '') {
            return $alias;
        }
        if (is_array($alias) && isset($alias['expr']) && $alias['expr'] !== '') {
            return (string)$alias['expr'];
        }
        if (is_array($alias) && isset($alias[0]) && $alias[0] !== '') {
            return $alias[0] . '.' . $field;
        }
        if (preg_match('/^(.+)_hr\d+$/', $field, $matches)) {
            return 'a.' . $matches[1];
        }
        return $field;
    }
}
