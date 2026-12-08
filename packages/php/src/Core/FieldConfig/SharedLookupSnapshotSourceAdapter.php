<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 共享查表快照来源适配器。
 *
 * 该类只负责把 TP5 关系查询编码成可缓存的压缩 NDJSON 快照；快照缓存协议、
 * 行级过滤/分页和响应帧仍由调用方组合，避免数据库查询细节继续留在 facade。
 */
class SharedLookupSnapshotSourceAdapter
{
    /** @var FieldConfigOptionSourceInterface */
    private $optionSource;

    /** @var SharedLookupService */
    private $sharedLookup;

    /** @var SharedLookupDefinitionService */
    private $definitions;

    /** @var FieldConfigOptionSnapshotCache */
    private $snapshotCache;

    /**
     * @param FieldConfigOptionSourceInterface $optionSource 来源数据库适配器。
     * @param SharedLookupService $sharedLookup 共享查表字段选择器。
     * @param SharedLookupDefinitionService $definitions 层级排序定义。
     * @param FieldConfigOptionSnapshotCache $snapshotCache 快照缓存协议。
     */
    public function __construct(
        FieldConfigOptionSourceInterface $optionSource,
        SharedLookupService $sharedLookup,
        SharedLookupDefinitionService $definitions,
        FieldConfigOptionSnapshotCache $snapshotCache
    ) {
        $this->optionSource = $optionSource;
        $this->sharedLookup = $sharedLookup;
        $this->definitions = $definitions;
        $this->snapshotCache = $snapshotCache;
    }

    /**
     * 读取或构建一份共享关系快照。
     *
     * @param string $cacheKey 稳定快照键。
     * @param array $source 查表来源。
     * @param array $levels 已归一化层级。
     * @param mixed $cache 外部缓存。
     * @param array $filters 已归一化来源过滤。
     * @param int $defaultTtl 默认 TTL。
     * @return array
     */
    public function snapshot($cacheKey, array $source, array $levels, $cache, array $filters = [], $defaultTtl = 3600)
    {
        return $this->snapshotCache->snapshot(
            $cacheKey,
            $source,
            $cache,
            function () use ($source, $levels, $filters) {
                return $this->uncached($source, $levels, $filters);
            },
            $defaultTtl
        );
    }

    /**
     * 查询并压缩一份完整多级关系，不把所有行展开为嵌套 PHP 树。
     *
     * @param array $source 查表来源。
     * @param array $levels 已归一化层级。
     * @param array $filters 已归一化来源过滤。
     * @return array
     */
    public function uncached(array $source, array $levels, array $filters = [])
    {
        $sourceTable = DataValue::safeIdentifier(isset($source['table_name']) ? $source['table_name'] : '');
        if ($sourceTable === '') {
            return ['v' => 1, 'rows' => 0, 'pack' => base64_encode(gzdeflate('', 6))];
        }

        $scopeFields = $this->sharedLookup->additionalFields($source);
        $query = $this->optionSource->query($source);
        $this->applyFilters($query, $filters);
        foreach ($this->definitions->orderFields($source, $levels) as $order) {
            $query->order($order['field'], $order['dir']);
        }
        $valueField = $this->definitions->requestedLevelValueField($source, $levels);
        if ($valueField !== '') {
            $query->where($valueField, '<>', '');
        }

        if (empty($scopeFields) && method_exists($query, 'group')) {
            $selectFields = [];
            $groupFields = [];
            foreach ($levels as $level) {
                $value = DataValue::safeIdentifier(isset($level['valueField']) ? $level['valueField'] : '');
                $label = DataValue::safeIdentifier(isset($level['labelField']) ? $level['labelField'] : '');
                if ($value === '') {
                    continue;
                }
                $selectFields[] = $value;
                $groupFields[] = $value;
                if ($label !== '') {
                    $selectFields[] = 'min(' . $label . ') as ' . $label;
                }
            }
            if (method_exists($query, 'field')) {
                $query->field(implode(',', $selectFields));
            }
            if ($groupFields !== []) {
                $query->group(implode(',', $groupFields));
            }
        } elseif (method_exists($query, 'field')) {
            $query->field(implode(',', $this->sharedLookup->selectFields($levels, $scopeFields)));
        }

        return $this->compressResult($query);
    }

    /**
     * @param mixed $query TP5 查询构造器。
     * @param array $filters 已归一化过滤。
     * @return void
     */
    private function applyFilters($query, array $filters)
    {
        foreach ($filters as $filter) {
            $field = isset($filter['field']) ? (string)$filter['field'] : '';
            $operator = isset($filter['operator']) ? (string)$filter['operator'] : 'eq';
            $value = isset($filter['value']) ? $filter['value'] : '';
            if ($field === '' || $value === '' || $value === null) {
                continue;
            }
            if (is_array($value)) {
                $values = array_values(array_filter(array_map('strval', $value), 'strlen'));
                if ($values === []) {
                    continue;
                }
                if ($operator === 'not_in' && method_exists($query, 'whereNotIn')) {
                    $query->whereNotIn($field, $values);
                } elseif ($operator === 'not_in') {
                    $query->where($field, 'not in', $values);
                } elseif (method_exists($query, 'whereIn')) {
                    $query->whereIn($field, $values);
                } else {
                    $query->where($field, 'in', $values);
                }
                continue;
            }
            if ($operator === 'neq') {
                $query->where($field, '<>', $value);
            } else {
                $query->where($field, $value);
            }
        }
    }

    /** @param mixed $query TP5 查询构造器。 */
    private function compressResult($query)
    {
        $connection = method_exists($query, 'getConnection') ? $query->getConnection() : null;
        $pdo = $connection && method_exists($connection, 'connect') ? $connection->connect() : null;
        $unbuffered = false;
        $previousBuffered = null;
        $restoreExplain = false;
        $previousExplain = null;
        if ($pdo instanceof \PDO
            && defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')
            && $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $previousBuffered = $pdo->getAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
            $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $unbuffered = true;
        }

        try {
            // TP5 debug EXPLAIN runs a second query before the streaming cursor is read.
            // Suppress it only for this unbuffered query and restore the shared connection afterwards.
            if ($unbuffered && method_exists($connection, 'getConfig') && method_exists($connection, 'setConfig')) {
                $config = $connection->getConfig();
                if (is_array($config) && array_key_exists('sql_explain', $config)) {
                    $previousExplain = $config['sql_explain'];
                    $connection->setConfig('sql_explain', false);
                    $restoreExplain = true;
                }
            }
            $result = method_exists($query, 'fetchPdo')
                ? $query->fetchPdo(true)->select()
                : DataValue::rowsToArray($query->select());
            $context = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
            if ($context === false) {
                throw new \RuntimeException('DeckCore shared lookup compressor unavailable.');
            }
            $rowCount = 0;
            $packed = '';
            try {
                foreach ($result instanceof \Traversable ? $result : DataValue::rowsToArray($result) as $row) {
                    $line = json_encode(
                        is_object($row) && method_exists($row, 'toArray') ? $row->toArray() : $row,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    );
                    if ($line === false) {
                        throw new \RuntimeException('DeckCore shared lookup row cannot be encoded: ' . json_last_error_msg());
                    }
                    $compressed = deflate_add($context, $line . "\n", ZLIB_NO_FLUSH);
                    if ($compressed === false) {
                        throw new \RuntimeException('DeckCore shared lookup snapshot compression failed.');
                    }
                    $packed .= $compressed;
                    $rowCount++;
                }
                $compressed = deflate_add($context, '', ZLIB_FINISH);
                if ($compressed === false) {
                    throw new \RuntimeException('DeckCore shared lookup snapshot compression failed.');
                }
                $packed .= $compressed;
            } finally {
                if ($result instanceof \PDOStatement) {
                    $result->closeCursor();
                }
            }
        } finally {
            if ($restoreExplain) {
                $connection->setConfig('sql_explain', $previousExplain);
            }
            if ($pdo instanceof \PDO && $unbuffered && $previousBuffered !== null) {
                $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $previousBuffered);
            }
        }
        if ($packed === false) {
            throw new \RuntimeException('DeckCore shared lookup snapshot compression failed.');
        }
        return ['v' => 1, 'rows' => $rowCount, 'pack' => base64_encode($packed)];
    }
}
