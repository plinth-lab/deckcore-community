<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Query\ThinkPHP5DatabaseAdapter;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 字段配置核心运行时支持。
 *
 * 业务 Model 或 controller 通过该类获取字段配置、选项、元数据和保存 payload 归一化，
 * 避免把这些框架能力塞进 Model 基类；具体数据库连接、响应包装与 AUC 仓储由宿主注册。
 */
class FieldConfigSupport implements FieldConfigSupportInterface
{
    /** @var array */
    private static $defaults = [];

    /** @var bool */
    private static $defaultsConfigured = false;

    /**
     * 配置字段配置支持类的宿主默认工厂（如连接解析、日志、响应包装、AUC 仓储）。
     *
     * @param array $defaults
     * @return void
     */
    public static function configureDefaults(array $defaults)
    {
        foreach ($defaults as $key => $value) {
            self::$defaults[$key] = $value;
        }
        self::$defaultsConfigured = true;
    }

    /**
     * 重置宿主默认工厂（主要用于测试隔离）。
     *
     * @return void
     */
    public static function resetDefaults()
    {
        self::$defaults = [];
        self::$defaultsConfigured = false;
    }

    /**
     * @return bool
     */
    public static function hasConfiguredDefaults()
    {
        return self::$defaultsConfigured;
    }

    /** @var callable|null */
    private $streamResponseFactory;

    /** @var callable|null */
    private $singleJsonResponseFactory;
    /**
     * 当前业务数据库连接，通常来自业务 Model。
     *
     * @var mixed
     */
    private $db;

    /**
     * 字段配置表名。
     *
     * @var string
     */
    private $fieldConfigTable;

    /**
     * 字段配置表是否必须存在。
     *
     * @var bool
     */
    private $fieldConfigRequired;

    /**
     * 代码里声明的表单字段，供联动 driver 选择。
     *
     * @var array table => fields
     */
    private $codeFieldsByTable;

    /**
     * 字段选项 value => label 缓存。
     *
     * @var array
     */
    private $optionLabelMapCache = [];

    /**
     * 字段配置选项解析器。
     *
     * @var FieldConfigOptions
     */
    private $options;

    /**
     * 查表来源过滤器归一化器；请求过滤和配置来源必须共用同一 canonical 合同。
     *
     * @var OptionSourceNormalizer
     */
    private $optionSourceNormalizer;

    /**
     * 查表来源历史兼容和请求过滤服务。
     *
     * @var FieldConfigOptionSourceCompatibilityService
     */
    private $optionSourceCompatibility;

    /**
     * 字段配置保存归一化器。
     *
     * @var FieldConfigPayloadNormalizer
     */
    private $payloadNormalizer;

    /**
     * 字段配置行映射器。
     *
     * @var FieldConfigRowMapper
     */
    private $rowMapper;

    /**
     * 字段配置行查询仓储；Support 只保留 facade 和业务组合逻辑。
     *
     * @var FieldConfigRowRepositoryInterface
     */
    private $rowRepository;

    /**
     * 配置页 metadata 组装器。
     *
     * @var FieldConfigMetadataService
     */
    private $metadata;

    /**
     * 主数据库 adapter。
     *
     * @var ThinkPHP5DatabaseAdapter
     */
    private $database;

    /**
     * 查表选项缓存对象。
     *
     * @var mixed
     */
    private $optionCache;

    /**
     * 字段选项快照缓存协议。
     *
     * @var FieldConfigOptionSnapshotCache
     */
    private $optionSnapshotCache;

    /**
     * 共享查表快照行级处理服务。
     *
     * @var SharedLookupService
     */
    private $sharedLookup;

    /**
     * 共享查表来源层级、排序和缓存 key 定义服务。
     *
     * @var SharedLookupDefinitionService
     */
    private $sharedLookupDefinitions;

    /**
     * 查表选项 scope 过滤服务。
     *
     * @var FieldConfigOptionScopeService
     */
    private $optionScope;

    /**
     * 完整选项快照的请求级组合服务。
     *
     * @var FieldConfigOptionCollectionService
     */
    private $optionCollection;

    /**
     * table option 行到选项树的纯映射器。
     *
     * @var FieldConfigOptionRowMapper
     */
    private $optionRowMapper;

    /**
     * 查表选项缓存 key 计算器。
     *
     * @var FieldConfigOptionCacheKey
     */
    private $optionCacheKey;

    /**
     * 查表选项来源适配器。
     *
     * @var FieldConfigOptionSourceInterface
     */
    private $optionSource;

    /**
     * 共享查表快照来源适配器。
     *
     * @var SharedLookupSnapshotSourceAdapter
     */
    private $sharedLookupSnapshotSource;

    /**
     * 普通查表选项快照服务。
     *
     * @var FieldConfigOptionSnapshotService
     */
    private $optionSnapshotService;

    /**
     * 选项展示文案映射服务。
     *
     * @var FieldConfigOptionLabelService
     */
    private $optionLabelService;

    /**
     * 字段配置 option source 定位和递归解析器。
     *
     * @var FieldConfigOptionResolverService
     */
    private $optionResolver;

    /**
     * 查表来源 metadata 收集服务。
     *
     * @var FieldConfigOptionSourceMetadataService
     */
    private $optionSourceMetadata;

    /**
     * 查表选项缓存预热编排服务。
     *
     * @var FieldConfigOptionCachePrewarmService
     */
    private $optionCachePrewarm;

    /**
     * 共享查表选项请求编排服务。
     *
     * @var SharedLookupOptionService
     */
    private $sharedLookupOptions;

    /**
     * AUC 角色账号选项服务。
     *
     * @var FieldConfigAucOptionService
     */
    private $aucOptions;

    /**
     * 数据权限字段目录服务。
     *
     * @var FieldConfigDataScopeFieldService
     */
    private $dataScopeFields;

    /**
     * 初始化字段配置支持对象。
     *
     * @param mixed $db ThinkPHP 数据库连接或测试连接。
     * @param array $config 支持 table、codeFieldsByTable、required、optionCache、optionQueryFactory。
     */
    public function __construct($db, array $config = [])
    {
        $this->db = $db;
        $this->fieldConfigTable = isset($config['table']) && (string)$config['table'] !== '' ? (string)$config['table'] : 'flowdesk_field_config';
        $this->fieldConfigRequired = !isset($config['required']) || (bool)$config['required'];
        $this->codeFieldsByTable = isset($config['codeFieldsByTable']) && is_array($config['codeFieldsByTable']) ? $config['codeFieldsByTable'] : [];
        $this->options = new FieldConfigOptions();
        $this->optionSourceNormalizer = new OptionSourceNormalizer();
        $this->optionSourceCompatibility = new FieldConfigOptionSourceCompatibilityService($this->optionSourceNormalizer);
        $this->payloadNormalizer = new FieldConfigPayloadNormalizer($this->options);
        $this->rowMapper = new FieldConfigRowMapper($this->options);
        $warningLogger = self::resolveCallableOption('warningLogger', $config);
        $connectionResolver = self::resolveCallableOption('connectionResolver', $config);
        $aucFactory = self::resolveCallableOption('aucRepositoryFactory', $config);
        $this->streamResponseFactory = self::resolveCallableOption('streamResponseFactory', $config);
        $this->singleJsonResponseFactory = self::resolveCallableOption('singleJsonResponseFactory', $config);

        $this->rowRepository = isset($config['rowRepository']) && $config['rowRepository'] instanceof FieldConfigRowRepositoryInterface
            ? $config['rowRepository']
            : new FieldConfigRowRepository(
                $this->db,
                $this->fieldConfigTable,
                $this->fieldConfigRequired,
                $this->rowMapper,
                $warningLogger
            );
        $this->metadata = new FieldConfigMetadataService($this->options);
        $this->database = new ThinkPHP5DatabaseAdapter($this->db);
        $this->optionCache = isset($config['optionCache']) ? $config['optionCache'] : null;
        $this->optionSnapshotCache = new FieldConfigOptionSnapshotCache($this->optionCache);
        $this->sharedLookupDefinitions = new SharedLookupDefinitionService($this->options);
        $this->optionScope = new FieldConfigOptionScopeService();
        $this->optionCollection = new FieldConfigOptionCollectionService($this->optionScope);
        $this->optionRowMapper = new FieldConfigOptionRowMapper($this->options);
        $optionCacheNamespace = isset($config['optionCacheNamespace']) ? trim((string)$config['optionCacheNamespace']) : '';
        $this->optionCacheKey = new FieldConfigOptionCacheKey($this->optionSourceNormalizer, $optionCacheNamespace);
        $this->optionResolver = new FieldConfigOptionResolverService($this->options, function () {
            return $this->allRows();
        });
        $this->optionSourceMetadata = new FieldConfigOptionSourceMetadataService(
            $this->options,
            function () {
                return $this->allRows();
            },
            function (array $row) {
                return $this->optionConfigFromRow($row);
            }
        );
        $this->optionCachePrewarm = new FieldConfigOptionCachePrewarmService(
            $this->options,
            $this->optionSnapshotCache
        );
        $queryFactory = isset($config['optionQueryFactory']) ? $config['optionQueryFactory'] : null;
        $this->optionSource = isset($config['optionSource']) && $config['optionSource'] instanceof FieldConfigOptionSourceInterface
            ? $config['optionSource']
            : new FieldConfigOptionSourceAdapter($this->db, $queryFactory, $connectionResolver);
        $this->sharedLookup = new SharedLookupService($this->options, function (array $scope, array $conditions, array $supportedScopeFields) {
            return $this->optionScopeMatches($scope, $conditions, $supportedScopeFields);
        });
        $this->sharedLookupSnapshotSource = new SharedLookupSnapshotSourceAdapter(
            $this->optionSource,
            $this->sharedLookup,
            $this->sharedLookupDefinitions,
            $this->optionSnapshotCache
        );
        $this->sharedLookupOptions = new SharedLookupOptionService(
            $this->sharedLookup,
            function ($tableName, $sourceKey) {
                return $this->sharedLookupLevels($tableName, $sourceKey);
            },
            function ($sourceKey, array $source, array $levels) {
                return $this->sharedLookupSnapshotCached($sourceKey, $source, $levels);
            },
            function (array $source, array $levels) {
                return $this->normalizedOptionScopeFields(array_keys(
                    $this->sharedLookupScopeColumnMap($source, $levels)
                ));
            },
            function (array $items) {
                return $this->withoutOptionScopeMetadata($items);
            }
        );
        $aucSalt = isset($config['aucCacheSalt'])
            ? (string)$config['aucCacheSalt']
            : hash('sha256', json_encode((array)HostRuntime::config('flowdesk.auth.auc.database', DeckCore::get()->config()->get('auth.auc.database', []))));
        $this->aucOptions = new FieldConfigAucOptionService(
            function () use ($aucFactory) {
                if (!is_callable($aucFactory)) {
                    throw new \RuntimeException('DeckCore aucRepositoryFactory is not configured.');
                }
                return call_user_func($aucFactory);
            },
            $this->options,
            function (array $items, array $conditions, $fieldKey, array $supportedScopeFields) {
                return $this->filterScopedOptionItems($items, $conditions, $fieldKey, $supportedScopeFields);
            },
            function (array $items) {
                return $this->withoutOptionScopeMetadata($items);
            },
            $this->optionSnapshotCache,
            $aucSalt
        );
        $this->dataScopeFields = new FieldConfigDataScopeFieldService();
        $this->optionSnapshotService = new FieldConfigOptionSnapshotService(
            $this->db,
            $this->optionSource,
            $this->optionRowMapper,
            $this->optionCacheKey,
            $this->optionSnapshotCache
        );
        $this->optionLabelService = new FieldConfigOptionLabelService(
            $this->options,
            $this->optionSnapshotService
        );
    }

    /**
     * 返回带有代码字段引用的新 support 实例。
     *
     * @param array $codeFieldsByTable table => code fields。
     * @return self
     */
    public function withCodeFields(array $codeFieldsByTable)
    {
        $clone = clone $this;
        $clone->codeFieldsByTable = $codeFieldsByTable;
        $clone->optionLabelMapCache = [];
        return $clone;
    }

    /**
     * 提供给扩展字段配置等框架服务复用当前连接；调用方只拿到查询器，不得假设具体驱动。
     *
     * @return mixed 当前字段配置数据库连接。
     */
    public function database()
    {
        return $this->db;
    }

    /**
     * 构建指定业务表的字段配置运行时。
     *
     * @param string $tableName 业务表名。
     * @return FieldConfigRuntime
     */
    public function runtime($tableName, array $context = [])
    {
        return $this->rowRepository->withRowsSnapshot(function () use ($tableName, $context) {
            $rows = [];
            foreach ($this->runtimeRows($tableName, $context) as $row) {
                $rows[] = $this->resolveStaticOptions($row);
            }
            return FieldConfigRuntime::fromRows($rows, $this->codeFieldsByTable, self::hostLinkageRuleAdapter());
        });
    }

    private static function resolveCallableOption($key, array $config)
    {
        if (isset($config[$key]) && is_callable($config[$key])) {
            return $config[$key];
        }
        if (isset(self::$defaults[$key]) && is_callable(self::$defaults[$key])) {
            return self::$defaults[$key];
        }
        return null;
    }

    /**
     * 读取宿主在 flowdesk.fieldConfig.linkageRuleAdapter 中声明的联动规则适配器。
     *
     * @return callable|null
     */
    private static function hostLinkageRuleAdapter()
    {
        $adapter = HostRuntime::config('flowdesk.fieldConfig.linkageRuleAdapter');
        if (!is_callable($adapter)) {
            $adapter = DeckCore::get()->config()->get('fieldConfig.linkageRuleAdapter');
        }
        return is_callable($adapter) ? $adapter : null;
    }

    /**
     * 返回当前字段配置上下文的数据工厂。
     *
     * @param string $tableName 默认业务表名。
     * @return FieldConfigDataFactory
     */
    public function dataFactory($tableName = '')
    {
        return new FieldConfigDataFactory($this, (string)$tableName);
    }

    /**
     * 查询指定业务表可用字段配置行，包含通用字段和本表字段。
     *
     * @param string $tableName 业务表名。
     * @return array
     */
    public function runtimeRows($tableName, array $context = [])
    {
        return $this->rowRepository->runtimeRows($tableName, $context);
    }

    /**
     * 查询字段配置列表行。
     *
     * @return array
     */
    public function allRows($includeDisabled = false)
    {
        return $this->rowRepository->allRows($includeDisabled);
    }

    /**
     * 把数据库字段配置行映射为前端和运行时结构。
     *
     * @param array $row 数据库原始行。
     * @return array
     */
    public function mapRow(array $row)
    {
        return $this->rowMapper->map($row);
    }

    /**
     * 把字段配置表单提交值归一化为数据库 payload。
     *
     * @param array $data 表单提交数据。
     * @return array
     */
    public function normalizePayload(array $data)
    {
        return $this->payloadNormalizer->normalize($data);
    }

    /**
     * 按字段配置准备业务表保存数据。
     *
     * @param string $tableName 业务表名。
     * @param array $data 表单提交数据。
     * @param array $jsonFields 需要保留并回写的 JSON 容器字段名。
     * @param array $options 运行时选项，支持 operation=create|edit。
     * @return array 包含 data、json、errors、state。
     */
    public function prepareSave($tableName, array $data, array $jsonFields = [], array $options = [])
    {
        return $this->runtime($tableName)->prepareSave($tableName, $data, array_merge($options, [
            'existingJson' => $this->existingJson($data, $jsonFields),
            'additionalValues' => $this->additionalValues($data),
        ]));
    }

    /**
     * 从字段配置读取某个值的展示文案。
     *
     * @param string $tableName 业务表名。
     * @param string $fieldKey 字段标识。
     * @param mixed $value 原始值。
     * @param string $default 未命中时默认文案。
     * @return string
     */
    public function optionLabel($tableName, $fieldKey, $value, $default = '', array $context = [])
    {
        return DataValue::labelFromMap($value, $this->optionLabelMap($tableName, $fieldKey, $context), $default);
    }

    /**
     * 返回指定字段的 value => label 映射。
     *
     * @param string $tableName 业务表名。
     * @param string $fieldKey 字段标识。
     * @return array
     */
    public function optionLabelMap($tableName, $fieldKey, array $context = [])
    {
        $cacheKey = (string)$tableName . ':' . (string)$fieldKey . ':' . md5(serialize($context));
        if (isset($this->optionLabelMapCache[$cacheKey])) {
            return $this->optionLabelMapCache[$cacheKey];
        }

        $row = $this->findFieldForOptions((string)$tableName, (string)$fieldKey, $context);
        if (empty($row)) {
            $this->optionLabelMapCache[$cacheKey] = [];
            return [];
        }

        $config = $this->resolveOptionConfigFromRow($row, [], $context);
        $map = $this->optionLabelService->map($config, function (array $source) {
            return $this->optionSourceCompatibility->withLegacyGroupLabel($source);
        });
        $this->optionLabelMapCache[$cacheKey] = $map;
        return $map;
    }

    /**
     * 返回可选择的表 JSON 字段。
     *
     * @param array $params 支持 scope_key、value_mode、include_root；table_name 仅兼容读取。
     * @return array
     */
    public function jsonFields(array $params = [])
    {
        return $this->metadata->jsonFields($params, function ($tableName) {
            $rows = [];
            foreach ($this->rowRepository->jsonRows($tableName) as $row) {
                $rows[] = $this->mapRow($row);
            }
            return $rows;
        });
    }

    /**
     * 返回已声明字段列表，供联动、校验和自动填充选择 driver。
     *
     * @param array $params 支持 scope_key、include_options；table_name 仅兼容读取。
     * @return array
     */
    public function fields(array $params = [])
    {
        $tableName = DataValue::string($params, 'scope_key', DataValue::string($params, 'table_name'));
        $includeOptions = DataValue::boolInt(DataValue::value($params, 'include_options', 0)) === 1;
        $onlyDataScope = DataValue::boolInt(DataValue::value($params, 'allow_data_scope', 0)) === 1
            || DataValue::boolInt(DataValue::value($params, 'data_scope', 0)) === 1;
        if ($onlyDataScope) {
            return ['items' => $this->dataScopeFieldItems($tableName, $includeOptions)];
        }
        return [
            'items' => $this->runtime($tableName)->fieldPickerItems($tableName, $includeOptions),
        ];
    }

    /**
     * 返回允许作为数据权限配置的字段。
     *
     * @param string $tableName 业务作用域，空字符串表示全部可用字段。
     * @param bool $includeOptions 是否附带字段选项。
     * @return array
     */
    public function dataScopeFieldItems($tableName = '', $includeOptions = false)
    {
        return $this->dataScopeFields->items(
            $tableName,
            $includeOptions,
            function () {
                return $this->allRows();
            },
            function ($scopeKey, $fieldCode) {
                return $this->options([
                    'scope_key' => $scopeKey,
                    'field_code' => $fieldCode,
                ]);
            }
        );
    }

    /**
     * 返回某个字段配置声明的前端选项树。
     *
     * @param array $params 必填 field_code，可选 scope_key；旧参数名仅兼容读取。
     * @param array $allowedRuntimeFilterKeys 服务端页面声明的依赖过滤字段。
     * @param array $scopeConditions Subject DataScope applied to the complete cached snapshot before slicing.
     * @return array
     */
    public function options(array $params = [], array $allowedRuntimeFilterKeys = [], array $scopeConditions = [])
    {
        $tableName = DataValue::string($params, 'scope_key', DataValue::string($params, 'table_name'));
        $fieldKey = DataValue::string($params, 'field_code', DataValue::string($params, 'field_key'));
        if ($fieldKey === '') {
            return ['items' => []];
        }

        $field = $this->findFieldForOptions(
            $tableName,
            $fieldKey,
            isset($params['__fd_context']) && is_array($params['__fd_context']) ? $params['__fd_context'] : []
        );
        if (empty($field)) {
            return ['items' => []];
        }

        // Field references must use the same scope context as the initial lookup.
        $context = isset($params['__fd_context']) && is_array($params['__fd_context']) ? $params['__fd_context'] : [];
        $optionConfig = $this->resolveOptionConfigFromRow($field, [], $context);
        // AUC 目录使用登录模块的只读连接；不允许配置任意 SQL 或读取敏感账号字段。
        if (isset($optionConfig[0]['type']) && $optionConfig[0]['type'] === 'auc') {
            return $this->aucOptions->options($optionConfig[0], $params, $scopeConditions, $fieldKey);
        }
        foreach ($this->options->tableSources($optionConfig) as $source) {
            if (!empty($source['shared_source_key']) && !empty($source['shared_level'])) {
                if (!empty($params['stream'])) {
                    if (!is_callable($this->streamResponseFactory)) {
                        throw new \RuntimeException('DeckCore streamResponseFactory is not configured.');
                    }
                    return call_user_func($this->streamResponseFactory, function () use ($tableName, $source, $params, $scopeConditions) {
                        yield from $this->sharedLookupStreamFrames($tableName, $source, $params, $scopeConditions);
                    }, 1000);
                }
                // Internal consumers need arrays; HTTP callers receive one complete JSON document.
                // An already-open pre-deployment page recognizes only a rows-typed object;
                // the compatibility shape still contains the complete authorized result.
                if (!empty($params['__fd_single_json']) || !empty($params['__fd_http_single_json']) || array_key_exists('__fd_http_version', $params) || !empty($params['stream'])) {
                    if (!is_callable($this->singleJsonResponseFactory)) {
                        throw new \RuntimeException('DeckCore singleJsonResponseFactory is not configured.');
                    }
                    return call_user_func(
                        $this->singleJsonResponseFactory,
                        function () use ($tableName, $source, $params, $scopeConditions, $fieldKey) {
                            $frames = $this->sharedLookupOptions->frames($tableName, $source, $params, $scopeConditions);
                            return !empty($params['flat']) ? $this->flatSharedLookupFrames($frames, $fieldKey) : $frames;
                        },
                        !empty($params['stream']) && empty($params['__fd_single_json']) && empty($params['flat']),
                        array_key_exists('__fd_http_version', $params) ? $params['__fd_http_version'] : null
                    );
                }
                $chunk = $this->sharedLookupChunk($tableName, $source, $params, $scopeConditions);
                if (!empty($params['flat'])) {
                    return [
                        'items' => $this->flattenSharedLookupItems($chunk, $fieldKey),
                        'hasMore' => !empty($chunk['hasMore']),
                        'nextCursor' => isset($chunk['nextCursor']) ? $chunk['nextCursor'] : null,
                    ];
                }
                return $chunk;
            }
            $source = $this->optionSourceCompatibility->withRuntimeFilters($source, $params, $allowedRuntimeFilterKeys);
            // Ordinary and conditional requests must share the same complete,
            // scope-filtered snapshot, including request-supplied extra options.
            return $this->tableOptionChunk($source, $params, $scopeConditions, $fieldKey);
        }

        $fixedItems = $this->withoutOptionScopeMetadata($this->filterScopedOptionItems(
            array_merge(
                $this->options->apiItems($this->options->fixedItems($optionConfig)),
                $this->options->apiItemsFromKeyValueTree(DataValue::value($params, 'extra_options', []))
            ),
            $scopeConditions,
            $fieldKey,
            [$fieldKey]
        ));
        return !empty($params['__fd_option_snapshot'])
            ? ['items' => $fixedItems, 'hasMore' => false, 'nextCursor' => null]
            : ['items' => $fixedItems];
    }

    /** Aliased filters can request one shared-lookup leaf as ordinary value/label options. */
    private function flattenSharedLookupItems(array $chunk, $fieldKey)
    {
        $seen = [];
        $items = [];
        foreach (isset($chunk['items']) && is_array($chunk['items']) ? $chunk['items'] : [] as $row) {
            $option = is_array($row) && isset($row[$fieldKey]) && is_array($row[$fieldKey])
                ? $row[$fieldKey]
                : [];
            $value = isset($option['value']) ? (string)$option['value'] : '';
            if ($value === '' || isset($seen[$value])) {
                continue;
            }
            $seen[$value] = true;
            $items[] = [
                'value' => $option['value'],
                'label' => isset($option['label']) ? (string)$option['label'] : $value,
            ];
        }
        return $items;
    }

    /**
     * Map authorized hierarchy frames to flat value/label options without materializing
     * the hierarchy. Deduplicate across frames by the same string key as the array path;
     * the first label wins and the seen set grows with the number of unique values.
     *
     * @param iterable $frames Internal meta/rows/done sequence.
     * @param string $fieldKey Requested hierarchy level.
     * @return \Generator Flat frames for one complete JSON document.
     */
    private function flatSharedLookupFrames($frames, $fieldKey)
    {
        $seen = [];
        foreach ($frames as $frame) {
            if (isset($frame['type']) && $frame['type'] === 'meta') {
                $frame['content'] = [];
            } elseif (isset($frame['type']) && $frame['type'] === 'rows') {
                $items = [];
                foreach ($this->flattenSharedLookupItems(['items' => $frame['rows']], $fieldKey) as $item) {
                    $key = (string)$item['value'];
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                    $items[] = $item;
                }
                $frame['rows'] = $items;
            }
            yield $frame;
        }
    }

    private function mergeOptionItems(array $items, array $extraItems)
    {
        return $this->optionCollection->merge($items, $extraItems);
    }

    private function sharedLookupChunk($tableName, array $requestedSource, array $params, array $scopeConditions = [])
    {
        return $this->sharedLookupOptions->chunk($tableName, $requestedSource, $params, $scopeConditions);
    }

    /**
     * Generate compact NDJSON frames for one complete shared lookup source.
     *
     * The shared lookup service still produces the internal option-row objects,
     * while this transport declares the hierarchy keys once and sends aligned
     * arrays for each chunk. This keeps one HTTP request and avoids repeating
     * long field names in every row.
     *
     * @return \Generator
     */
    private function sharedLookupStreamFrames($tableName, array $requestedSource, array $params, array $scopeConditions = [])
    {
        $sourceKey = DataValue::string($requestedSource, 'shared_source_key');
        $levels = $this->sharedLookupLevels($tableName, $sourceKey);
        $columns = array_values(array_unique(array_map(function (array $level) {
            return (string)$level['fieldKey'];
        }, $this->sharedLookup->levelMeta($levels))));
        $displayOptions = [];
        foreach ($levels as $level) {
            $displayOptions[(string)$level['fieldKey']] = isset($level['displayOption'])
                ? (string)$level['displayOption']
                : 'label';
        }
        // stream=1 remains compatible with already-open clients that expect
        // aligned option objects. The new dictionary protocol is explicit.
        $dictionaryTransport = isset($params['stream']) && (string)$params['stream'] === '2';

        foreach ($this->sharedLookupOptions->frames($tableName, $requestedSource, $params, $scopeConditions, $dictionaryTransport) as $frame) {
            if (isset($frame['type']) && $frame['type'] === 'meta') {
                $frame['content']['columns'] = $columns;
                if ($dictionaryTransport) {
                    $frame['content']['displayOptions'] = $displayOptions;
                }
            } elseif (isset($frame['type']) && $frame['type'] === 'rows' && isset($frame['rows']) && is_array($frame['rows'])) {
                if ($dictionaryTransport) {
                    $frame = SharedLookupDictionaryFrame::encode($columns, $frame['rows']);
                } else {
                    $frame['columns'] = $columns;
                    $frame['rows'] = array_map(function ($row) use ($columns) {
                        return array_map(function ($column) use ($row) {
                            return is_array($row) && array_key_exists($column, $row) ? $row[$column] : null;
                        }, $columns);
                    }, $frame['rows']);
                }
            }
            yield $frame;
        }
    }

    /** Build and cache one compact NDJSON snapshot for the complete shared relation. */
    private function sharedLookupSnapshotCached($sourceKey, array $source, array $levels)
    {
        $cacheKey = $this->sharedLookupCacheKey($sourceKey, $source, $levels);
        return $this->sharedLookupSnapshotSource->snapshot(
            $cacheKey,
            $source,
            $levels,
            $this->optionCache,
            $this->tableOptionFilters($source)
        );
    }

    /**
     * Query one complete multi-level relation and serialize rows without keeping nested PHP trees.
     *
     * PDO rows are streamed line-by-line; the cache stores compressed NDJSON so every cursor can
     * reuse one SELECT while staying inside the low memory_limit of the web process.
     */
    private function sharedLookupSnapshotUncached(array $source, array $levels)
    {
        return $this->sharedLookupSnapshotSource->uncached(
            $source,
            $levels,
            $this->tableOptionFilters($source)
        );
    }

    /** Map a scope condition dimension key to an actual source column, keyed by normalized field name. */
    private function sharedLookupScopeColumnMap(array $source, array $levels)
    {
        return $this->sharedLookup->scopeColumnMap($source, $levels);
    }

    private function sharedLookupCacheKey($sourceKey, array $source, array $levels)
    {
        return $this->sharedLookupDefinitions->cacheKey(
            $sourceKey,
            $source,
            $levels,
            $this->tableOptionFilterKey($this->tableOptionFilters($source))
        );
    }

    private function sharedLookupLevels($tableName, $sourceKey)
    {
        return $this->sharedLookupDefinitions->levels(
            $tableName,
            $sourceKey,
            $this->allRows(),
            function (array $row) {
                return $this->options->tableSources($this->resolveOptionConfigFromRow($row));
            },
            function (array $filters) {
                return $this->tableOptionFilterKey($this->tableOptionFilters(['filters' => $filters]));
            }
        );
    }

    /**
     * 返回查表选项配置需要的连接、表、字段元数据。
     *
     * @param array $params kind=connections|tables|columns。
     * @return array
     */
    public function optionMeta(array $params = [])
    {
        return $this->metadata->optionMeta(
            $params,
            function () {
                return $this->allRows();
            },
            function (array $row) {
                return $this->optionConfigFromRow($row);
            },
            function () {
                return $this->optionSourceConnections();
            },
            function ($connection) {
                return $this->optionSourceTableNames($connection);
            },
            function ($tableName, $connection) {
                return $this->tableColumns($tableName, $connection);
            }
        );
    }

    /**
     * 查找字段选项配置；表专属字段优先，通用字段兜底。
     *
     * @param string $tableName 业务表名。
     * @param string $fieldKey 字段标识。
     * @return array
     */
    public function findFieldForOptions($tableName, $fieldKey, array $context = [])
    {
        return $this->optionResolver->findField($tableName, $fieldKey, $context);
    }

    /**
     * 从字段配置行解析 option_config。
     *
     * @param array $row 字段配置行。
     * @return array
     */
    public function optionConfigFromRow(array $row)
    {
        return $this->optionResolver->fromRow($row);
    }

    /**
     * 解析“复用字段选项”来源，避免同名业务字段覆盖通用字段选项。
     *
     * @param array $row 字段配置行。
     * @param array $seen 递归保护。
     * @return array
     */
    public function resolveOptionConfigFromRow(array $row, array $seen = [], array $context = [])
    {
        return $this->optionResolver->resolveFromRow($row, $seen, $context);
    }

    /**
     * 返回固定选项配置。
     *
     * @param array $config option_config。
     * @return array
     */
    public function fixedItems(array $config)
    {
        return $this->options->fixedItems($config);
    }

    /**
     * 返回查表选项来源配置。
     *
     * @param array $config option_config。
     * @return array
     */
    public function tableSources(array $config)
    {
        return $this->options->tableSources($config);
    }

    /**
     * 把固定选项配置转成接口选项树。
     *
     * @param array $items 固定选项配置。
     * @return array
     */
    public function apiItems(array $items)
    {
        return $this->options->apiItems($items);
    }

    /**
     * 格式化选项或分组文案。
     *
     * @param string $value 选项值。
     * @param string $label 选项名。
     * @param string $mode label/value/value_label。
     * @return string
     */
    public function displayLabel($value, $label, $mode)
    {
        return $this->options->displayLabel($value, $label, $mode);
    }

    /**
     * 从保存数据中提取已存在的 JSON 容器内容。
     *
     * @param array $data 表单提交数据。
     * @param array $jsonFields JSON 容器字段名。
     * @return array
     */
    private function existingJson(array $data, array $jsonFields)
    {
        $json = [];
        foreach ($jsonFields as $jsonField) {
            $field = (string)$jsonField;
            if ($field === '') {
                continue;
            }
            $json[$field] = DataValue::decodeJson(DataValue::value($data, $field, []), []);
        }
        return $json;
    }

    /**
     * 从保存数据中提取前端传回的附加字段值。
     *
     * @param array $data 表单提交数据。
     * @return array
     */
    private function additionalValues(array $data)
    {
        return isset($data['__fd_additional_values']) && is_array($data['__fd_additional_values'])
            ? $data['__fd_additional_values']
            : [];
    }

    /**
     * 根据查表选项来源查询前端选项树。
     *
     * @param array $source 查表来源配置。
     * @return array
     */
    public function tableOptionItems(array $source)
    {
        return $this->tableOptionItemsCached($source, $this->optionCache);
    }

    /**
     * 定期预热字段配置中的查表选项缓存。
     *
     * @param mixed $cache 实现 CacheManagerInterface 形态的缓存对象。
     * @param array $options 支持 default_ttl、table_name 和 on_failure 回调。
     * @return array sources、cached、failed。
     */
    public function prewarmTableOptionCache($cache, array $options = [])
    {
        if (!is_object($cache) || !method_exists($cache, 'set')) {
            return ['sources' => 0, 'cached' => 0, 'failed' => 0];
        }
        $summary = $this->optionCachePrewarm->prewarm(
            $cache,
            $options,
            function () {
                return $this->allRows();
            },
            function (array $row) {
                return $this->optionConfigFromRow($row);
            },
            function ($tableName, $sourceKey) {
                return $this->sharedLookupLevels($tableName, $sourceKey);
            },
            function ($sourceKey, array $source, array $levels) {
                return $this->sharedLookupCacheKey($sourceKey, $source, $levels);
            },
            function (array $source) {
                return $this->tableOptionCacheKey($source);
            },
            function (array $source, array $levels) {
                return $this->sharedLookupSnapshotUncached($source, $levels);
            },
            function (array $source) {
                return $this->tableOptionItemsUncached($source);
            }
        );
        // AUC也是查库来源；首屏由定时任务预热，带搜索条件的快照按需写回。
        $seen = [];
        foreach ($this->allRows() as $row) {
            if (!empty($options['table_name']) && !empty($row['table_name'])
                && $row['table_name'] !== $options['table_name']) {
                continue;
            }
            foreach ($this->optionConfigFromRow($row) as $source) {
                if (!is_array($source) || !isset($source['type']) || $source['type'] !== 'auc') {
                    continue;
                }
                try {
                    $key = $this->aucOptions->cacheKey($source);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $summary['sources']++;
                    $ttl = isset($source['cache_ttl']) ? (int)$source['cache_ttl']
                        : (isset($options['default_ttl']) ? (int)$options['default_ttl'] : 3600);
                    if ($this->aucOptions->prewarm($source, $cache, $ttl > 0 ? $ttl : 3600)) {
                        $summary['cached']++;
                        continue;
                    }
                    $exception = null;
                } catch (\Exception $exception) {
                    // 单来源失败不影响其他快照；沿用预热报告合同。
                }
                $summary['failed']++;
                if (isset($options['on_failure']) && is_callable($options['on_failure'])) {
                    call_user_func($options['on_failure'], $source, $exception);
                }
            }
        }
        return $summary;
    }

    /**
     * 根据查表选项来源读取缓存；未命中时回退实时查询并写入缓存。
     *
     * @param array $source 查表来源配置。
     * @param mixed $cache 缓存对象。
     * @param int $defaultTtl 默认 TTL。
     * @return array
     */
    public function tableOptionItemsCached(array $source, $cache = null, $defaultTtl = 3600)
    {
        return $this->optionSnapshotService->items(
            $source,
            $cache,
            $defaultTtl,
            $this->tableOptionFilters($source)
        );
    }

    /**
     * 根据查表选项来源查询前端选项树，不读写缓存。
     *
     * @param array $source 查表来源配置。
     * @return array
     */
    private function tableOptionItemsUncached(array $source)
    {
        return $this->optionSnapshotService->uncached($source, $this->tableOptionFilters($source));
    }

    /** Return one complete normalized and authorized option snapshot. */
    private function tableOptionChunk(array $source, array $params, array $scopeConditions = [], $fieldKey = '')
    {
        return $this->optionCollection->chunk(
            $this->tableOptionItems($source),
            array_merge(
                isset($source['extra_options']) && is_array($source['extra_options']) ? $source['extra_options'] : [],
                $this->options->apiItemsFromKeyValueTree(DataValue::value($params, 'extra_options', []))
            ),
            $params,
            $scopeConditions,
            $fieldKey,
            $this->tableOptionScopeFields($source, $fieldKey)
        );
    }

    /** Query the complete source once; request cursor/search values never reach SQL. */
    private function tableOptionRows(array $source)
    {
        return $this->optionSnapshotService->rows($source, $this->tableOptionFilters($source));
    }

    /** Filter a complete option snapshot by the subject scope before returning it. */
    private function filterScopedOptionItems(
        array $items,
        array $conditions,
        $fieldKey = '',
        array $supportedScopeFields = [],
        array $inheritedScope = []
    )
    {
        return $this->optionScope->filterItems($items, $conditions, $fieldKey, $supportedScopeFields, $inheritedScope);
    }

    private function optionScopeMatches(array $scope, array $conditions, array $supportedScopeFields = [])
    {
        return $this->optionScope->matches($scope, $conditions, $supportedScopeFields);
    }

    /** Prefer the stable DataScope dimension key over report-specific SQL aliases. */
    private function optionScopeConditionField(array $condition)
    {
        return $this->optionScope->conditionField($condition);
    }

    private function tableOptionScopeFields(array $source, $fieldKey)
    {
        return $this->optionScope->sourceFields($source, $fieldKey);
    }

    private function normalizedOptionScopeFields(array $fields)
    {
        return $this->optionScope->normalizedFields($fields);
    }

    /** Internal scope attributes belong in the cache snapshot, never in the browser response. */
    private function withoutOptionScopeMetadata(array $items)
    {
        return $this->optionScope->withoutMetadata($items);
    }

    private function tableOptionCacheKey(array $source)
    {
        return $this->optionCacheKey->tableKey($source);
    }

    /** Resolve small table options into schema data; shared lookups remain deferred. */
    private function resolveStaticOptions(array $row)
    {
        if (!empty($row['allow_data_scope'])) {
            return $row;
        }
        $config = $this->resolveOptionConfigFromRow($row);
        foreach ($this->options->tableSources($config) as $source) {
            $source = $this->optionSourceCompatibility->withLegacyGroupLabel($source);
            if (!empty($source['shared_source_key']) && !empty($source['shared_level'])) {
                return $row;
            }
            $row['resolved_option_items'] = $this->mergeOptionItems(
                $this->tableOptionItems($source),
                isset($source['extra_options']) && is_array($source['extra_options']) ? $source['extra_options'] : []
            );
            $row['option_resolved_static'] = 1;
            return $row;
        }
        return $row;
    }


    private function tableOptionFilters(array $source)
    {
        return $this->normalizeTableOptionFilters(isset($source['filters']) ? $source['filters'] : []);
    }

    private function normalizeTableOptionFilters($filters)
    {
        return $this->optionSourceNormalizer->normalizeFilters($filters);
    }

    private function tableOptionFilterKey(array $filters)
    {
        return $this->optionCacheKey->filterKey($filters);
    }

    /**
     * 读取配置表字段列表，供字段配置表单选择值字段/分组字段。
     *
     * @param string $tableName 表名。
     * @param string $connection 数据库连接名。
     * @return array
     */
    private function tableColumns($tableName, $connection = '')
    {
        return $this->optionSource->columns($tableName, $connection);
    }

    /**
     * 从字段配置查表选项中收集实际使用的连接。
     *
     * @return array
     */
    private function optionSourceConnections()
    {
        return $this->optionSourceMetadata->connections();
    }

    /**
     * 从字段配置查表选项中收集允许作为选项源的表。
     *
     * @param string $connection 连接名。
     * @return array
     */
    private function optionSourceTableNames($connection = '')
    {
        return $this->optionSourceMetadata->tableNames($connection);
    }

}
