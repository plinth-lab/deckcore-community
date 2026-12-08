<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 字段配置行查询与运行时范围选择。
 *
 * 该对象只负责字段配置表的数据访问边界：查询、行映射、可选缺表降级，
 * 以及 common/module/feature/table 运行时选择。选项解析和页面 metadata
 * 仍由 FieldConfigSupport facade 负责，避免改变现有宿主调用契约。
 */
class FieldConfigRowRepository implements FieldConfigRowRepositoryInterface
{
    private $db;
    private $table;
    private $required;
    private $mapper;
    /** @var callable|null */
    private $warningLogger;
    private $tableMissing = false;
    private $runtimeRowsCache = [];
    private $snapshot = null;

    /**
     * @param mixed $db 数据库连接或测试连接。
     * @param string $table 字段配置表名。
     * @param bool $required 字段配置表是否必须存在。
     * @param FieldConfigRowMapper $mapper 行映射器。
     * @param callable|null $warningLogger 可选告警日志记录回调。
     */
    public function __construct($db, $table, $required, FieldConfigRowMapper $mapper, ?callable $warningLogger = null)
    {
        $this->db = $db;
        $this->table = (string)$table;
        $this->required = (bool)$required;
        $this->mapper = $mapper;
        $this->warningLogger = $warningLogger;
    }

    /**
     * 查询字段配置列表行。
     *
     * @param bool $includeDisabled 是否包含停用行。
     * @return array
     */
    public function allRows($includeDisabled = false)
    {
        $key = $includeDisabled ? 1 : 0;
        if ($this->snapshot !== null && array_key_exists($key, $this->snapshot)) {
            return $this->snapshot[$key];
        }
        $result = $this->runQuery(function () use ($includeDisabled) {
            $query = $this->db->table($this->table);
            if (!$includeDisabled) {
                $query->where('status', '<>', 0);
            }
            return $query
                ->order('status', 'desc')
                ->order('sort_order', 'asc')
                ->order('id', 'asc')
                ->select();
        });

        $rows = [];
        foreach (DataValue::rowsToArray($result) as $row) {
            if (is_array($row)) {
                $rows[] = $this->mapper->map($row);
            }
        }
        if ($this->snapshot !== null) {
            $this->snapshot[$key] = $rows;
        }
        return $rows;
    }

    /**
     * 在一次运行时构建中复用配置行；退出后立即丢弃，避免跨操作读取旧配置。
     *
     * @param callable $callback 构建运行时的回调。
     * @return mixed 回调结果；异常继续向调用方抛出。
     */
    public function withRowsSnapshot(callable $callback)
    {
        if ($this->snapshot !== null) {
            return call_user_func($callback);
        }
        $this->snapshot = [];
        try {
            return call_user_func($callback);
        } finally {
            $this->snapshot = null;
        }
    }

    /**
     * 查询启用的 JSON 容器字段，保留配置页使用的作用域和字段排序。
     *
     * @param string $tableName 业务作用域，空字符串查询全部作用域。
     * @return array 原始字段配置行，由 facade 保留可覆写的映射入口。
     */
    public function jsonRows($tableName)
    {
        $query = $this->db->table($this->table)
            ->where('status', '<>', 0)
            ->where('field_category', 'table_json');
        if ($tableName !== '') {
            $query->where('scope_key', $tableName);
        }
        $result = $this->runQuery(function () use ($query) {
            return $query->order('scope_key', 'asc')->order('field_code', 'asc')->select();
        });
        return DataValue::rowsToArray($result);
    }

    /**
     * 查询指定业务表可用字段配置行，包含通用字段和本表字段。
     *
     * @param string $tableName 业务表名。
     * @param array $context feature_key、module。
     * @return array
     */
    public function runtimeRows($tableName, array $context = [])
    {
        $tableName = (string)$tableName;
        $cacheKey = $tableName . ':' . md5(serialize([
            isset($context['feature_key']) ? (string)$context['feature_key'] : '',
            isset($context['module']) ? (string)$context['module'] : '',
        ]));
        if (isset($this->runtimeRowsCache[$cacheKey])) {
            return $this->runtimeRowsCache[$cacheKey];
        }

        // 优先按当前表/模块/页面作用域下推 SQL 过滤，避免报表和 fieldOptions 请求全表扫描无关业务表。
        $sourceRows = ($this->snapshot !== null && isset($this->snapshot['active']))
            ? $this->snapshot['active']
            : $this->scopedActiveRows($tableName, $context);
        $rows = $this->selectRuntimeRows($tableName, $context, $sourceRows);
        $this->runtimeRowsCache[$cacheKey] = $rows;
        return $rows;
    }

    /**
     * 仅读取当前运行时上下文可能命中的启用配置行（全局 + 本表 + 模块/页面级）。
     *
     * 与 selectRuntimeRows() 和 commonScopeRank() 匹配的 scope_key 集合保持严格一致，
     * 避免拉取无关业务表的大量 JSON 配置行。
     *
     * @param string $tableName 业务表名。
     * @param array $context feature_key、module。
     * @return array 已映射的启用字段配置行。
     */
    private function scopedActiveRows($tableName, array $context)
    {
        $featureKey = isset($context['feature_key']) ? trim((string)$context['feature_key']) : '';
        $module = isset($context['module']) ? trim((string)$context['module']) : '';
        $scopeKeys = ['', 'all'];
        if ($tableName !== '') {
            $scopeKeys[] = $tableName;
        }
        if ($module !== '') {
            $scopeKeys[] = 'module:' . $module;
        }
        if ($featureKey !== '') {
            $scopeKeys[] = 'feature:' . $featureKey;
        }
        $scopeKeys = array_values(array_unique($scopeKeys));
        $snapshotKey = 'scoped:' . md5(implode('|', $scopeKeys));
        if ($this->snapshot !== null && isset($this->snapshot[$snapshotKey])) {
            return $this->snapshot[$snapshotKey];
        }

        $result = $this->runQuery(function () use ($scopeKeys) {
            return $this->db->table($this->table)
                ->where('status', '<>', 0)
                ->where('scope_key', 'in', $scopeKeys)
                ->order('status', 'desc')
                ->order('sort_order', 'asc')
                ->order('id', 'asc')
                ->select();
        });

        $rows = [];
        foreach (DataValue::rowsToArray($result) as $row) {
            if (is_array($row)) {
                $rows[] = $this->mapper->map($row);
            }
        }
        if ($this->snapshot !== null) {
            $this->snapshot[$snapshotKey] = $rows;
        }
        return $rows;
    }

    /**
     * 执行绑定字段配置表的查询，并复用缺表降级策略。
     *
     * @param callable $query 查询回调。
     * @return mixed
     */
    public function execute($query)
    {
        return $this->runQuery($query);
    }

    private function selectRuntimeRows($tableName, array $context, array $rows)
    {
        $featureKey = isset($context['feature_key']) ? trim((string)$context['feature_key']) : '';
        $module = isset($context['module']) ? trim((string)$context['module']) : '';
        $common = [];
        $selected = [];
        foreach ($rows as $row) {
            $kind = isset($row['field_kind']) ? (string)$row['field_kind'] : '';
            $scope = isset($row['scope_key']) ? (string)$row['scope_key'] : '';
            $rowTable = isset($row['table_name']) ? (string)$row['table_name'] : '';
            if ($kind === 'common') {
                /*
                 * 旧字段配置把报表内通用字段存成 scope=table、table_name=<业务表>。
                 * 映射后仍按当前业务表直接选中，避免 schema runtime 丢失这类字段。
                 */
                if ($rowTable !== '' && $rowTable === $tableName && $scope === $rowTable) {
                    $selected[] = $row;
                    continue;
                }
                $rank = $this->commonScopeRank($scope, $featureKey, $module);
                if ($rank < 0) {
                    continue;
                }
                $fieldKey = isset($row['field_key']) ? (string)$row['field_key'] : '';
                if ($fieldKey === '') {
                    continue;
                }
                if (!isset($common[$fieldKey]) || $rank > $common[$fieldKey]['rank']) {
                    $common[$fieldKey] = ['rank' => $rank, 'row' => $row];
                }
                continue;
            }
            if ($rowTable === $tableName) {
                $selected[] = $row;
            }
        }
        foreach ($common as $item) {
            $selected[] = $item['row'];
        }
        return $selected;
    }

    private function commonScopeRank($scope, $featureKey, $module)
    {
        if ($scope === '' || $scope === 'all') {
            return 1;
        }
        if ($module !== '' && $scope === 'module:' . $module) {
            return 2;
        }
        if ($featureKey !== '' && $scope === 'feature:' . $featureKey) {
            return 3;
        }
        return -1;
    }

    private function runQuery($query)
    {
        if ($this->tableMissing) {
            return [];
        }
        try {
            return $query();
        } catch (\Throwable $exception) {
            if ($this->required || !$this->isMissingTable($exception)) {
                throw $exception;
            }
            $this->tableMissing = true;
            if ($this->warningLogger !== null) {
                call_user_func(
                    $this->warningLogger,
                    '[DeckCore] field config table missing, using code-only fields: ' . $this->table,
                    'warning'
                );
            }
            return [];
        }
    }

    private function isMissingTable(\Throwable $exception)
    {
        $message = (string)$exception->getMessage();
        $sqlState = '';
        $driverCode = 0;
        if (method_exists($exception, 'getData')) {
            $data = $exception->getData();
            if (isset($data['PDO Error Info']) && is_array($data['PDO Error Info'])) {
                $info = $data['PDO Error Info'];
                $sqlState = isset($info['SQLSTATE']) ? strtoupper((string)$info['SQLSTATE']) : '';
                $driverCode = isset($info['Driver Error Code']) ? (int)$info['Driver Error Code'] : 0;
            }
        }

        $missingCode = $sqlState === '42S02'
            || $driverCode === 1146
            || strpos($message, '42S02') !== false
            || preg_match('/\b1146\b/', $message) === 1
            || stripos($message, 'no such table') !== false;
        if (!$missingCode) {
            return false;
        }

        $table = preg_quote($this->table, '/');
        return preg_match('/(?:^|[.`\'"\s\/])' . $table . '(?:[`\'"\s;]|$)/i', $message) === 1;
    }
}
