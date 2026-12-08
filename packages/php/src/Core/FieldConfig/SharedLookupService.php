<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 共享查表快照的行级处理服务。
 *
 * 该服务只处理已经生成的压缩 NDJSON 快照：解压、scope/search 过滤、层级去重、
 * item 映射和分页/流式遍历。字段配置行查询、来源解析、数据库查询和缓存 key
 * 仍由 FieldConfigSupport 负责，避免把 TP5 运行时依赖扩散到共享查表协议。
 */
class SharedLookupService
{
    /** @var FieldConfigOptions */
    private $options;

    /** @var callable */
    private $scopeMatcher;

    /**
     * @param FieldConfigOptions $options 选项显示规则。
     * @param callable $scopeMatcher 以 scope、conditions、supported fields 为参数的匹配器。
     */
    public function __construct(FieldConfigOptions $options, callable $scopeMatcher)
    {
        $this->options = $options;
        $this->scopeMatcher = $scopeMatcher;
    }

    /**
     * 从共享快照一次读取完整授权结果；忽略旧分页参数。
     *
     * @return array
     */
    public function chunk(
        $sourceKey,
        array $levels,
        array $snapshot,
        array $params,
        array $scopeConditions,
        array $scopeFields,
        array $supportedScopeFields
    ) {
        $search = DataValue::string($params, 'search', DataValue::string($params, 'query', DataValue::string($params, 'keyword')));
        $this->assertSearchLength($search);

        $items = [];
        $seen = [];
        $handle = $this->snapshotStream($snapshot);
        if (!$handle) {
            throw new \RuntimeException('DeckCore shared lookup snapshot is invalid or unavailable.');
        }
        if ($handle) {
            $readRows = 0;
            while (($line = fgets($handle)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                $readRows++;
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    fclose($handle);
                    throw new \RuntimeException('DeckCore shared lookup snapshot contains an invalid row.');
                }
                if (!$this->rowMatches($row, $levels, $scopeFields, $scopeConditions, $supportedScopeFields, $search)) {
                    continue;
                }
                $key = $this->rowKey($row, $levels);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                // 旧 cursor/chunkSize 参数不再截断结果；只返回授权范围内的完整选项。
                $item = $this->buildItem($row, $levels, []);
                if (!empty($item)) {
                    $items[] = $item;
                }
            }
            $complete = feof($handle) && (!isset($snapshot['rows']) || (int)$snapshot['rows'] === $readRows);
            fclose($handle);
            if (!$complete) {
                throw new \RuntimeException('DeckCore shared lookup snapshot row count does not match.');
            }
        }

        return [
            'sourceKey' => (string)$sourceKey,
            'levels' => $this->levelMeta($levels),
            'items' => $items,
            'hasMore' => false,
            'nextCursor' => null,
        ];
    }

    /**
     * 逐帧遍历授权快照，供单个完整 JSON 编码使用。
     *
     * @param bool $deduplicateHierarchy 默认按层级去重；仅当下游按选定值去重时可关闭。
     * @param bool $rawLabels 是否返回未按 display_option 格式化的原始 label。
     * @return \Generator
     */
    public function frames(
        $sourceKey,
        array $levels,
        array $snapshot,
        $frameSize,
        array $scopeConditions,
        array $scopeFields,
        array $supportedScopeFields,
        $search,
        $deduplicateHierarchy = true,
        $rawLabels = false
    ) {
        $frameSize = max(100, min(2000, (int)$frameSize));
        $this->assertSearchLength($search);
        yield [
            'type' => 'meta',
            'ret' => 1,
            'msg' => 'ok',
            'content' => [
                'sourceKey' => (string)$sourceKey,
                'levels' => $this->levelMeta($levels),
                'hasMore' => true,
                'nextCursor' => null,
            ],
        ];

        $chunk = [];
        $seen = [];
        $handle = $this->snapshotStream($snapshot);
        if (!$handle) {
            throw new \RuntimeException('DeckCore shared lookup snapshot is invalid or unavailable.');
        }
        if ($handle) {
            $readRows = 0;
            while (($line = fgets($handle)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                $readRows++;
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    fclose($handle);
                    throw new \RuntimeException('DeckCore shared lookup snapshot contains an invalid row.');
                }
                if (!$this->rowMatches($row, $levels, $scopeFields, $scopeConditions, $supportedScopeFields, $search)) {
                    continue;
                }
                // Flat output deduplicates by the selected value downstream. A second
                // hierarchy set cannot change that result but doubles large-set memory.
                if ($deduplicateHierarchy) {
                    $key = $this->rowKey($row, $levels);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                }
                $item = $this->buildItem($row, $levels, [], !$rawLabels);
                if (!empty($item)) {
                    $chunk[] = $item;
                }
                if (count($chunk) >= $frameSize) {
                    yield ['type' => 'rows', 'rows' => $chunk];
                    $chunk = [];
                }
            }
            $complete = feof($handle) && (!isset($snapshot['rows']) || (int)$snapshot['rows'] === $readRows);
            fclose($handle);
            if (!$complete) {
                throw new \RuntimeException('DeckCore shared lookup snapshot row count does not match.');
            }
        }
        if (!empty($chunk)) {
            yield ['type' => 'rows', 'rows' => $chunk];
        }
        yield ['type' => 'done'];
    }

    /** Decompress and open one cached NDJSON snapshot for line-by-line reading. */
    public function snapshotStream(array $snapshot)
    {
        if (!isset($snapshot['v'], $snapshot['pack']) || (int)$snapshot['v'] !== 1) {
            return null;
        }
        $pack = (string)$snapshot['pack'];
        $context = $pack === '' || strlen($pack) % 4 !== 0 ? false : inflate_init(ZLIB_ENCODING_RAW);
        $handle = $context === false ? null : fopen('php://temp/maxmemory:1048576', 'r+b');
        if ($handle === null || $context === false) {
            return null;
        }
        $length = strlen($pack);
        for ($offset = 0; $offset < $length; $offset += 65536) {
            $chunk = base64_decode(substr($pack, $offset, 65536), true);
            if ($chunk === false) {
                fclose($handle);
                return null;
            }
            $plain = @inflate_add($context, $chunk, ZLIB_SYNC_FLUSH);
            if ($plain === false) {
                fclose($handle);
                return null;
            }
            if ($plain !== '' && fwrite($handle, $plain) !== strlen($plain)) {
                fclose($handle);
                return null;
            }
        }
        // A truncated raw deflate stream can yield valid-looking prefix rows.
        // Only a completed stream is a complete option snapshot.
        if (inflate_get_status($context) !== ZLIB_STREAM_END || !rewind($handle)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /** @return array */
    public function additionalFields(array $source)
    {
        $fields = [];
        foreach (isset($source['additional_fields']) && is_array($source['additional_fields']) ? $source['additional_fields'] : [] as $field) {
            $field = DataValue::safeIdentifier((string)$field);
            if ($field !== '') {
                $fields[] = $field;
            }
        }
        return array_values(array_unique($fields));
    }

    /** @return array */
    public function selectFields(array $levels, array $scopeFields)
    {
        $fields = [];
        foreach ($levels as $level) {
            foreach (['valueField', 'labelField'] as $fieldKey) {
                $field = DataValue::safeIdentifier(isset($level[$fieldKey]) ? $level[$fieldKey] : '');
                if ($field !== '') {
                    $fields[] = $field;
                }
            }
        }
        foreach ($scopeFields as $field) {
            $fields[] = $field;
        }
        return array_values(array_unique(array_filter($fields, 'strlen')));
    }

    /** @return array */
    public function scopeColumnMap(array $source, array $levels)
    {
        $map = [];
        foreach ($levels as $level) {
            $fieldKey = DataValue::safeIdentifier(isset($level['fieldKey']) ? $level['fieldKey'] : '');
            $valueField = DataValue::safeIdentifier(isset($level['valueField']) ? $level['valueField'] : '');
            if ($fieldKey !== '' && $valueField !== '') {
                $map[$fieldKey] = $valueField;
            }
        }
        foreach ($this->additionalFields($source) as $field) {
            $map[$field] = $field;
        }
        return $map;
    }

    /** @return array */
    public function levelMeta(array $levels)
    {
        return array_map(function ($level) {
            return [
                'fieldKey' => $level['fieldKey'],
                'level' => $level['level'],
                'valueField' => $level['valueField'],
                'labelField' => $level['labelField'],
            ];
        }, $levels);
    }

    /** @return array */
    public function emptyResult($sourceKey, array $levels)
    {
        return [
            'sourceKey' => (string)$sourceKey,
            'levels' => $this->levelMeta($levels),
            'items' => [],
            'hasMore' => false,
            'nextCursor' => null,
        ];
    }

    /** @return bool */
    public function rowMatches(array $row, array $levels, array $scopeFields, array $scopeConditions, array $supportedScopeFields, $search)
    {
        $scope = [];
        foreach ($levels as $level) {
            $valueField = $level['valueField'];
            if (array_key_exists($valueField, $row) && (string)$row[$valueField] !== '') {
                $scope[$level['fieldKey']] = (string)$row[$valueField];
            }
        }
        foreach ($scopeFields as $scopeField) {
            if (array_key_exists($scopeField, $row)) {
                $scope[$scopeField] = (string)$row[$scopeField];
            }
        }
        if (!call_user_func($this->scopeMatcher, $scope, $scopeConditions, $supportedScopeFields)) {
            return false;
        }
        if ((string)$search === '') {
            return true;
        }
        $needle = strtolower(trim((string)$search));
        foreach ($levels as $level) {
            if (strpos(strtolower((string)(isset($row[$level['valueField']]) ? $row[$level['valueField']] : '')), $needle) !== false
                || strpos(strtolower((string)(isset($row[$level['labelField']]) ? $row[$level['labelField']] : '')), $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /** @return array */
    public function buildItem(array $row, array $levels, array $scopeFields, $formatLabels = true)
    {
        $item = [];
        $hasValue = false;
        foreach ($levels as $level) {
            $valueField = isset($level['valueField']) ? (string)$level['valueField'] : '';
            $labelField = isset($level['labelField']) ? (string)$level['labelField'] : '';
            $value = isset($row[$valueField]) ? (string)$row[$valueField] : '';
            $label = isset($row[$labelField]) ? trim((string)$row[$labelField]) : '';
            if ($value !== '') {
                $hasValue = true;
            }
            $item[$level['fieldKey']] = [
                'value' => $value,
                'label' => $value === ''
                    ? ''
                    : ($formatLabels ? $this->options->displayLabel($value, $label, $level['displayOption']) : $label),
            ];
        }
        if (!$hasValue) {
            return [];
        }
        foreach ($scopeFields as $scopeField) {
            if (array_key_exists($scopeField, $row)) {
                $item['__scope'][$scopeField] = (string)$row[$scopeField];
            }
        }
        return $item;
    }

    private function rowKey(array $row, array $levels)
    {
        $key = [];
        foreach ($levels as $level) {
            $valueField = $level['valueField'];
            $key[] = $level['fieldKey'] . ':' . (string)(isset($row[$valueField]) ? $row[$valueField] : '');
        }
        return implode('|', $key);
    }

    private function assertSearchLength($search)
    {
        if (strlen((string)$search) > 100) {
            throw new \InvalidArgumentException('选项搜索词不能超过 100 字节');
        }
    }
}
