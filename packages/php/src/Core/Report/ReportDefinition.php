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
