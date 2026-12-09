<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\DataScope\DataScopeAccountProviderInterface;
use Plinth\DeckCore\Core\DataScope\StaticDataScopeAccountProvider;
use Plinth\DeckCore\Core\FieldConfig\FieldConfigSupportInterface;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 框架核心账号数据权限管理服务。
 *
 * 维护基于主体账号的 data_scope_rule 持久化记录、角色标签与功能开关网关，
 * 五个内部职责模块共用当前实例，保留子类字段目录覆盖及请求内静态清理语义。
 * 所有业务维度（如父子维度联动、作用域键、审计存储、字段中文名）均由宿主按配置注入。
 */
class PermissionManagementService
{
    use PermissionAccountQueries;
    use PermissionAccountEditor;
    use PermissionAccountAdjustment;
    use PermissionRuleStorage;
    use PermissionScopeSwitches;

    const DEFAULT_FEATURE_KEY = 'flowdesk.default';

    private $database;
    private $accountProvider;
    private $fieldProvider;
    /** @var FieldConfigSupportInterface|null */
    private $fieldConfigSupport;
    /** @var PermissionAccessGatewayInterface|null */
    private $accessGateway;
    /** @var callable|null */
    private $currentActorResolver;
    /** @var callable|null */
    private $currentSubjectResolver;
    /** @var callable|null */
    private $auditWriter;
    /** @var string */
    private $defaultFeatureKey;
    /** @var string */
    private $defaultScopeKey;
    /** @var string */
    private $dataScopeRuleTable;
    /** @var string */
    private $dbConnection;
    /** @var string[] */
    private $supportedFieldKeys;
    /** @var callable|null */
    private $fieldLabelResolver;
    /** @var array<string, string> */
    private $fieldLabelsMap;
    /** @var array */
    private $hierarchyConfig;
    /** @var array */
    private $extraFilterFields;
    /** @var array */
    private $dimensionActions;
    /** @var string */
    private $exportScopeInputKey;
    /** @var string */
    private $hierarchyScopeFilterParam;
    /** @var array<string, bool> */
    private $disabledAccountSet = [];
    /** @var bool */
    private static $purgedDisabledInRequest = false;

    /**
     * @param mixed $database Rule storage connection.
     * @param DataScopeAccountProviderInterface|null $accountProvider Account defaults.
     * @param callable|null $fieldProvider Host catalog ($tableName, $includeOptions).
     * @param array<string> $disabledAccounts Disabled accounts to hide and auto-clear permissions for.
     * @param array $options 宿主可选策略配置：defaultFeatureKey, scopeKey, supportedFieldKeys, fieldLabelResolver,
     *     fieldLabels, fieldConfigSupport, accessGateway, currentActorResolver, currentSubjectResolver, auditWriter,
     *     dataScopeRuleTable, dbConnection, hierarchy, extraFilterFields, dimensionActions, exportScopeInputKey,
     *     hierarchyScopeFilterParam.
     */
    public function __construct(
        $database = null,
        ?DataScopeAccountProviderInterface $accountProvider = null,
        ?callable $fieldProvider = null,
        array $disabledAccounts = [],
        array $options = []
    ) {
        $this->database = $database;
        $this->fieldProvider = $fieldProvider;
        $this->accountProvider = $accountProvider ?: new StaticDataScopeAccountProvider();
        foreach ($disabledAccounts as $acc) {
            $acc = trim((string)$acc);
            if ($acc !== '') {
                $this->disabledAccountSet[$acc] = true;
            }
        }
        $this->fieldConfigSupport = isset($options['fieldConfigSupport'])
            && $options['fieldConfigSupport'] instanceof FieldConfigSupportInterface
            ? $options['fieldConfigSupport']
            : null;
        $this->accessGateway = isset($options['accessGateway'])
            && $options['accessGateway'] instanceof PermissionAccessGatewayInterface
            ? $options['accessGateway']
            : null;
        $this->currentActorResolver = isset($options['currentActorResolver'])
            && is_callable($options['currentActorResolver'])
            ? $options['currentActorResolver']
            : null;
        $this->currentSubjectResolver = isset($options['currentSubjectResolver'])
            && is_callable($options['currentSubjectResolver'])
            ? $options['currentSubjectResolver']
            : null;
        $this->auditWriter = isset($options['auditWriter']) && is_callable($options['auditWriter'])
            ? $options['auditWriter']
            : null;
        $cfgDefaultFeatureKey = trim((string)HostRuntime::config('flowdesk.permission.defaultFeatureKey', ''));
        $this->defaultFeatureKey = isset($options['defaultFeatureKey'])
            && trim((string)$options['defaultFeatureKey']) !== ''
            ? trim((string)$options['defaultFeatureKey'])
            : ($cfgDefaultFeatureKey !== '' ? $cfgDefaultFeatureKey : self::DEFAULT_FEATURE_KEY);
        $cfgScopeKey = trim((string)HostRuntime::config('flowdesk.permission.scopeKey', ''));
        $this->defaultScopeKey = isset($options['scopeKey']) && trim((string)$options['scopeKey']) !== ''
            ? trim((string)$options['scopeKey'])
            : ($cfgScopeKey !== '' ? $cfgScopeKey : 'default');
        $this->dataScopeRuleTable = isset($options['dataScopeRuleTable'])
            && trim((string)$options['dataScopeRuleTable']) !== ''
            ? trim((string)$options['dataScopeRuleTable'])
            : '';
        $this->dbConnection = isset($options['dbConnection']) ? trim((string)$options['dbConnection']) : '';
        $this->supportedFieldKeys = isset($options['supportedFieldKeys']) && is_array($options['supportedFieldKeys'])
            ? array_values(array_filter(array_map('strval', $options['supportedFieldKeys']), 'strlen'))
            : [];
        $this->fieldLabelResolver = isset($options['fieldLabelResolver']) && is_callable($options['fieldLabelResolver'])
            ? $options['fieldLabelResolver']
            : null;
        $this->fieldLabelsMap = isset($options['fieldLabels']) && is_array($options['fieldLabels'])
            ? $options['fieldLabels']
            : [];
        $this->hierarchyConfig = isset($options['hierarchy']) && is_array($options['hierarchy'])
            ? $options['hierarchy']
            : [];
        $this->extraFilterFields = isset($options['extraFilterFields']) && is_array($options['extraFilterFields'])
            ? $options['extraFilterFields']
            : [];
        $this->dimensionActions = isset($options['dimensionActions']) && is_array($options['dimensionActions'])
            ? $options['dimensionActions']
            : [];
        $this->exportScopeInputKey = isset($options['exportScopeInputKey'])
            && trim((string)$options['exportScopeInputKey']) !== ''
            ? trim((string)$options['exportScopeInputKey'])
            : 'export_scope_ids';
        $this->hierarchyScopeFilterParam = isset($options['hierarchyScopeFilterParam'])
            && trim((string)$options['hierarchyScopeFilterParam']) !== ''
            ? trim((string)$options['hierarchyScopeFilterParam'])
            : 'scope_type';
    }

    /** Lists account permission summaries rather than exposing raw rule rows to operators. */
    public function rows(array $params = [])
    {
        return $this->executeRows($params);
    }

    /** Compatibility entry for saving one validated low-level rule row. */
    public function saveRow(array $payload)
    {
        return $this->executeSaveRow($payload);
    }

    /** Resolves effective rules for one account, including account mapping. */
    public function bySubject(array $params = [])
    {
        return $this->executeBySubject($params);
    }

    /** Returns configurable dimensions or values linked to the requested dimension. */
    public function fields(array $params = [])
    {
        return $this->executeFields($params);
    }

    /** Delegates account options to the project-supplied account provider, optionally grouped by role tag. */
    public function accounts(array $params = [])
    {
        return $this->executeAccounts($params);
    }

    /** Returns normalized detail rows for the account permission editor. */
    public function detailRows(array $params = [])
    {
        return $this->executeDetailRows($params);
    }

    /** Creates one account's complete rule set and rejects duplicate initialization. */
    public function createAccountPermission(array $payload)
    {
        return $this->executeCreateAccountPermission($payload);
    }

    /** Replaces one account's rule set in a transaction after full validation. */
    public function editAccountPermission(array $payload)
    {
        return $this->executeEditAccountPermission($payload);
    }

    /**
     * Batch incremental permission adjustment by action (dimensions/role tags/export access) or legacy single-
     * value mode.
     */
    public function adjustPermissionAccounts(array $payload)
    {
        return $this->executeAdjustPermissionAccounts($payload);
    }

    /** Seeds missing configured accounts while preserving every existing account rule. */
    public function initializeAccountPermissions(array $payload = [])
    {
        return $this->executeInitializeAccountPermissions($payload);
    }

    /** Validates and writes a compatibility batch without bypassing dimension checks. */
    public function saveBatch(array $payload)
    {
        return $this->executeSaveBatch($payload);
    }

    /**
     * 列表内联切换单个权限开关；若涉及父子/审批联动且未确认，返回 needsConfirm 供前端弹窗确认后自动联动保存。
     */
    public function togglePermissionSwitch(array $payload)
    {
        return $this->executeTogglePermissionSwitch($payload);
    }

    /** Allows subclasses to replace the field catalog without bypassing value validation. */
    protected function allowedFieldItems($tableName = '', $includeOptions = false)
    {
        $scope = trim((string)$tableName) !== '' ? trim((string)$tableName) : $this->defaultScopeKey;
        if ($this->fieldProvider !== null) {
            return call_user_func($this->fieldProvider, $scope, $includeOptions);
        }
        if ($this->fieldConfigSupport === null) {
            return [];
        }
        $items = $this->fieldConfigSupport->fields([
            'scope_key' => $scope,
            'allow_data_scope' => 1,
            'include_options' => $includeOptions ? 1 : 0,
        ]);
        $items = isset($items['items']) && is_array($items['items']) ? $items['items'] : [];
        if (empty($this->supportedFieldKeys)) {
            return $items;
        }
        $supported = array_flip($this->supportedFieldKeys);
        return array_values(array_filter($items, function ($item) use ($supported) {
            if (!is_array($item)) {
                return false;
            }
            $fieldKey = $this->stringValue($item, 'value', $this->stringValue($item, 'field_key'));
            return $fieldKey !== '' && isset($supported[$fieldKey]);
        }));
    }

    private function subjectMatches(array $row, array $subject)
    {
        $subjectType = $this->stringValue($row, 'subject_type');
        $subjectKey = $this->stringValue($row, 'subject_key');
        if ($subjectType === 'all' && $subjectKey === '*') {
            return true;
        }
        if ($subjectType === 'user' && $subjectKey === $this->subjectKey($subject)) {
            return true;
        }
        $subjectList = [
            'role' => isset($subject['roleKeys']) ? $subject['roleKeys'] : [],
            'group' => isset($subject['groupKeys']) ? $subject['groupKeys'] : [],
        ];
        return isset($subjectList[$subjectType]) && in_array($subjectKey, (array)$subjectList[$subjectType], true);
    }

    private function fieldKeys(array $params)
    {
        $fieldKeys = DataValue::value($params, 'field_keys', []);
        if (!is_array($fieldKeys)) {
            $fieldKeys = array_filter(array_map('trim', explode(',', (string)$fieldKeys)));
        }
        return array_values(array_filter(array_map([$this, 'fieldKeyFromQueryField'], $fieldKeys), 'strlen'));
    }

    private function fieldKeyFromQueryField($queryField)
    {
        $queryField = trim(str_replace('`', '', (string)$queryField));
        if ($queryField === '') {
            return '';
        }
        $parts = explode('.', $queryField);
        return trim((string)end($parts));
    }

    private function currentSubject()
    {
        if ($this->currentSubjectResolver !== null) {
            $resolved = call_user_func($this->currentSubjectResolver);
            if (is_array($resolved)) {
                $subjectKey = $this->subjectKey($resolved);
                $roleKeys = isset($resolved['roleKeys']) && is_array($resolved['roleKeys'])
                    ? array_values(array_unique(array_filter(array_map('strval', $resolved['roleKeys']), 'strlen')))
                    : [];
                $groupKeys = isset($resolved['groupKeys']) && is_array($resolved['groupKeys'])
                    ? array_values(array_unique(array_filter(array_map('strval', $resolved['groupKeys']), 'strlen')))
                    : [];
                return array_replace(
                    $resolved,
                    [
                    'subjectKey' => $subjectKey,
                    'aucUsername' => isset($resolved['aucUsername']) && (string)$resolved['aucUsername'] !== ''
                        ? (string)$resolved['aucUsername']
                        : $subjectKey,
                    'roleKeys' => $roleKeys,
                    'groupKeys' => $groupKeys,
                ]
                );
            }
        }
        $actor = $this->currentActor();
        $subjectKey = $actor === 'task' ? '' : $actor;
        return [
            'subjectKey' => $subjectKey,
            'aucUsername' => $subjectKey,
            'roleKeys' => [],
            'groupKeys' => [],
        ];
    }

    private function subject(array $params)
    {
        $hasExplicitSubject = $this->stringValue($params, 'subject_key') !== '';
        $current = $hasExplicitSubject
            ? ['subjectKey' => '', 'aucUsername' => '', 'roleKeys' => [], 'groupKeys' => []]
            : $this->currentSubject();
        $subjectKey = $this->stringValue(
            $params,
            'subject_key',
            isset($current['subjectKey']) ? (string)$current['subjectKey'] : ''
        );
        return array_replace(
            $current,
            [
            'subjectKey' => $subjectKey,
            'aucUsername' => $subjectKey,
            'roleKeys' => $this->arrayValue(
                $params,
                'role_keys',
                isset($current['roleKeys'])
                ? $current['roleKeys'] : []
            ),
            'groupKeys' => $this->arrayValue(
                $params,
                'group_keys',
                isset($current['groupKeys'])
                ? $current['groupKeys'] : []
            ),
        ]
        );
    }

    private function arrayValue(array $data, $key, array $default = [])
    {
        $value = DataValue::value($data, $key, $default);
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return $default;
            }
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = array_map('trim', explode(',', $value));
            }
        } elseif (!is_array($value)) {
            return $default;
        }
        return array_values(array_unique(array_filter(array_map('strval', $value), 'strlen')));
    }

    private function stringValue(array $data, $key, $default = '')
    {
        return DataValue::string($data, $key, $default);
    }

    private function subjectKey(array $subject)
    {
        foreach (['subjectKey', 'aucUsername', 'userName'] as $key) {
            if (isset($subject[$key]) && $subject[$key] !== '') {
                return (string)$subject[$key];
            }
        }
        return '';
    }

    private function currentActor()
    {
        if ($this->currentActorResolver !== null) {
            $actor = trim((string)call_user_func($this->currentActorResolver));
            if ($actor !== '') {
                return $actor;
            }
        }
        if ($this->currentSubjectResolver !== null) {
            $resolved = call_user_func($this->currentSubjectResolver);
            if (is_array($resolved)) {
                $actor = trim($this->subjectKey($resolved));
                if ($actor !== '') {
                    return $actor;
                }
            }
        }
        return 'task';
    }

    private function gateway()
    {
        if ($this->accessGateway !== null && $this->accessGateway->isAvailable()) {
            return $this->accessGateway;
        }
        return null;
    }

    private function requireGateway()
    {
        $gateway = $this->gateway();
        if ($gateway === null) {
            throw new \RuntimeException('PermissionAccessGateway 不可用');
        }
        return $gateway;
    }

    private function resolveConnectionName()
    {
        foreach ([
            $this->dbConnection,
            HostRuntime::config('flowdesk.connection', ''),
            HostRuntime::config('flowdesk.demo_connection', ''),
            HostRuntime::defaultDbConnection(''),
        ] as $candidate) {
            $name = trim((string)$candidate);
            if ($name !== '') {
                return $name;
            }
        }
        return '';
    }

    private function database()
    {
        if (!$this->database) {
            $db = HostRuntime::db($this->resolveConnectionName());
            if ($db === null) {
                throw new \RuntimeException('DeckCore permission storage database is unavailable.');
            }
            $this->database = $db;
        }
        return $this->database;
    }

    private function table()
    {
        if ($this->dataScopeRuleTable !== '') {
            return $this->dataScopeRuleTable;
        }
        $table = (string)HostRuntime::config('flowdesk.dataScope.tables.dataScopeRule', '');
        return $table !== '' ? $table : 'flowdesk_data_scope_rule';
    }

    private function decodeRuleValues(array $row)
    {
        $values = DataValue::decodeJson(DataValue::value($row, 'values_json', []), []);
        if (empty($values)) {
            $allowValues = DataValue::decodeJson(DataValue::value($row, 'allow_values_json', []), []);
            if (!empty($allowValues)) {
                $values = $allowValues;
            }
        }
        return is_array($values) ? $values : [];
    }
}
