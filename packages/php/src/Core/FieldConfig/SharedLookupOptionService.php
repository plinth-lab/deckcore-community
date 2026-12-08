<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 共享查表选项请求编排服务。
 *
 * 该服务只负责把 shared source 请求转换成 SharedLookupService 的分页或流式调用。
 * 层级解析、快照读取、scope 字段归一化和结果脱敏由宿主通过回调提供，因此这里不
 * 持有 TP5 数据库、缓存、权限状态或 HTTP Response。
 */
class SharedLookupOptionService
{
    /** @var SharedLookupService */
    private $sharedLookup;

    /** @var callable */
    private $levelsProvider;

    /** @var callable */
    private $snapshotProvider;

    /** @var callable */
    private $supportedScopeFieldsProvider;

    /** @var callable */
    private $withoutMetadata;

    /**
     * @param SharedLookupService $sharedLookup 快照行级处理服务。
     * @param callable $levelsProvider 以 tableName、sourceKey 返回层级定义。
     * @param callable $snapshotProvider 以 sourceKey、source、levels 返回快照。
     * @param callable $supportedScopeFieldsProvider 以 source、levels 返回已支持的 scope 字段。
     * @param callable $withoutMetadata 移除内部 scope 元数据。
     */
    public function __construct(
        SharedLookupService $sharedLookup,
        callable $levelsProvider,
        callable $snapshotProvider,
        callable $supportedScopeFieldsProvider,
        callable $withoutMetadata
    ) {
        $this->sharedLookup = $sharedLookup;
        $this->levelsProvider = $levelsProvider;
        $this->snapshotProvider = $snapshotProvider;
        $this->supportedScopeFieldsProvider = $supportedScopeFieldsProvider;
        $this->withoutMetadata = $withoutMetadata;
    }

    /**
     * 从 shared source 快照读取一页选项。
     *
     * @param string $tableName 当前业务表名。
     * @param array $source shared source 声明。
     * @param array $params 请求参数。
     * @param array $scopeConditions Subject DataScope 条件。
     * @return array
     */
    public function chunk($tableName, array $source, array $params, array $scopeConditions = [])
    {
        $sourceKey = DataValue::string($source, 'shared_source_key');
        $levels = $this->levels($tableName, $sourceKey);
        if ($sourceKey === '' || empty($levels)) {
            return ['items' => []];
        }

        if ($this->sourceTable($source) === '' || $this->hasDenyAllScopeCondition($scopeConditions)) {
            return $this->sharedLookup->emptyResult($sourceKey, $levels);
        }

        $chunkParams = $params;
        if (!isset($chunkParams['chunkSize']) && !isset($chunkParams['chunk_size']) && isset($source['chunk_size'])) {
            $chunkParams['chunkSize'] = (int)$source['chunk_size'];
        }

        $result = $this->sharedLookup->chunk(
            $sourceKey,
            $levels,
            $this->snapshot($sourceKey, $source, $levels),
            $chunkParams,
            $scopeConditions,
            $this->sharedLookup->additionalFields($source),
            call_user_func($this->supportedScopeFieldsProvider, $source, $levels)
        );
        $result['items'] = call_user_func($this->withoutMetadata, $result['items']);
        return $result;
    }

    /**
     * 逐帧遍历一个完整 shared source，供单个 JSON 响应的内部编码使用。
     *
     * @param string $tableName 当前业务表名。
     * @param array $source shared source 声明。
     * @param array $params 请求参数。
     * @param array $scopeConditions Subject DataScope 条件。
     * @param bool $rawLabels 是否保留原始 label，供紧凑传输在客户端格式化。
     * @return \Generator
     */
    public function frames($tableName, array $source, array $params, array $scopeConditions = [], $rawLabels = false)
    {
        $sourceKey = DataValue::string($source, 'shared_source_key');
        $levels = $this->levels($tableName, $sourceKey);
        $levelMeta = $this->sharedLookup->levelMeta($levels);

        if ($sourceKey === '' || empty($levels) || $this->sourceTable($source) === ''
            || $this->hasDenyAllScopeCondition($scopeConditions)) {
            yield $this->metaFrame($sourceKey, $levelMeta, false);
            yield ['type' => 'done'];
            return;
        }

        $frameSize = $this->frameSize($source, $params);
        $search = DataValue::string($params, 'search', DataValue::string($params, 'query', DataValue::string($params, 'keyword')));
        foreach ($this->sharedLookup->frames(
            $sourceKey,
            $levels,
            $this->snapshot($sourceKey, $source, $levels),
            $frameSize,
            $scopeConditions,
            $this->sharedLookup->additionalFields($source),
            call_user_func($this->supportedScopeFieldsProvider, $source, $levels),
            $search,
            empty($params['flat']),
            $rawLabels
        ) as $frame) {
            if (isset($frame['type']) && $frame['type'] === 'rows' && isset($frame['rows']) && is_array($frame['rows'])) {
                $frame['rows'] = call_user_func($this->withoutMetadata, $frame['rows']);
            }
            yield $frame;
        }
    }

    /** @return array */
    private function levels($tableName, $sourceKey)
    {
        return call_user_func($this->levelsProvider, $tableName, $sourceKey);
    }

    /** @return array */
    private function snapshot($sourceKey, array $source, array $levels)
    {
        return call_user_func($this->snapshotProvider, $sourceKey, $source, $levels);
    }

    /** @return string */
    private function sourceTable(array $source)
    {
        return DataValue::safeIdentifier(isset($source['table_name']) ? $source['table_name'] : '');
    }

    /** @return int */
    private function frameSize(array $source, array $params)
    {
        $frameSize = isset($params['chunkSize']) ? (int)$params['chunkSize'] : (isset($params['chunk_size']) ? (int)$params['chunk_size'] : 0);
        if ($frameSize <= 0 && isset($source['chunk_size'])) {
            $frameSize = (int)$source['chunk_size'];
        }
        return max(100, min(2000, $frameSize));
    }

    /** @return bool */
    private function hasDenyAllScopeCondition(array $conditions)
    {
        foreach ($conditions as $condition) {
            if (is_array($condition) && isset($condition['operator']) && (string)$condition['operator'] === 'denyAll') {
                return true;
            }
        }
        return false;
    }

    /** @return array */
    private function metaFrame($sourceKey, array $levels, $hasMore)
    {
        return [
            'type' => 'meta',
            'ret' => 1,
            'msg' => 'ok',
            'content' => [
                'sourceKey' => (string)$sourceKey,
                'levels' => $levels,
                'hasMore' => (bool)$hasMore,
                'nextCursor' => null,
            ],
        ];
    }
}
