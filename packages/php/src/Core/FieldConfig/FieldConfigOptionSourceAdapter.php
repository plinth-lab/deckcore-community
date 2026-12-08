<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Query\ThinkPHP5DatabaseAdapter;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 查表选项来源适配器。
 *
 * 该类只负责连接选择、来源表查询和字段元数据读取；缓存、选项树、
 * 数据范围和配置行生命周期仍由 FieldConfigSupport 组合。
 */
class FieldConfigOptionSourceAdapter implements FieldConfigOptionSourceInterface
{
    /**
     * @var mixed
     */
    private $db;

    /** @var callable|null 由宿主决定是否替换指定配置来源。 */
    private $queryFactory;

    /** @var callable|null 由宿主提供命名连接解析回调。 */
    private $connectionResolver;

    /**
     * @param mixed $db 业务默认数据库连接。
     * @param callable|null $queryFactory 接收连接对象和来源配置；返回查询构造器或 null 使用普通表。
     * @param callable|null $connectionResolver 按连接名解析数据库连接；为空时回退 HostRuntime::db。
     */
    public function __construct($db, ?callable $queryFactory = null, ?callable $connectionResolver = null)
    {
        $this->db = $db;
        $this->queryFactory = $queryFactory;
        $this->connectionResolver = $connectionResolver;
    }

    /**
     * 查询一份完整的 table option 来源快照。
     *
     * 请求 cursor/search 不进入 SQL；调用方在快照上执行分页和搜索，
     * 从而保证缓存、流式响应与普通响应使用同一批排序稳定的数据。
     *
     * @param array $source 查表来源配置。
     * @param array $filters 已归一化过滤条件。
     * @return array
     */
    public function rows(array $source, array $filters = [])
    {
        $sourceTable = DataValue::safeIdentifier(isset($source['table_name']) ? $source['table_name'] : '');
        $valueField = DataValue::safeIdentifier(isset($source['value_field']) ? $source['value_field'] : '');
        $labelField = DataValue::safeIdentifier(isset($source['label_field']) ? $source['label_field'] : '');
        if ($sourceTable === '' || $valueField === '' || $labelField === '') {
            return [];
        }

        $groupField = DataValue::safeIdentifier(isset($source['group_field']) ? $source['group_field'] : '');
        $groupLabelField = DataValue::safeIdentifier(isset($source['group_label_field']) ? $source['group_label_field'] : '');
        $stoppedGroupField = DataValue::safeIdentifier(isset($source['stopped_group_field']) ? $source['stopped_group_field'] : '');
        $orderField = DataValue::safeIdentifier(isset($source['order_field']) ? $source['order_field'] : '');
        $orderDir = strtolower(isset($source['order_dir']) ? (string)$source['order_dir'] : 'asc') === 'desc' ? 'desc' : 'asc';
        $valueOrderDir = strtolower(isset($source['value_order_dir']) ? (string)$source['value_order_dir'] : $orderDir) === 'desc' ? 'desc' : 'asc';
        $additionalFields = isset($source['additional_fields']) && is_array($source['additional_fields']) ? $source['additional_fields'] : [];

        $query = $this->query($source);
        $this->applyFilters($query, $filters);
        if (!empty($source['distinct_values']) && method_exists($query, 'distinct')) {
            $selectFields = array_values(array_unique(array_filter(array_merge(
                [$valueField, $labelField, $groupField, $groupLabelField, $stoppedGroupField],
                $additionalFields
            ), 'strlen')));
            if (method_exists($query, 'field')) {
                $query->field(implode(',', $selectFields));
            }
            $query->distinct(true);
        }
        $primaryOrder = $orderField !== '' ? $orderField : $valueField;
        $query->order($primaryOrder, $orderDir);
        if ($primaryOrder !== $valueField) {
            $query->order($valueField, $valueOrderDir);
        }
        return DataValue::rowsToArray($query->select());
    }

    /**
     * 查询分组展示名称。
     *
     * @param array $source 查表来源配置。
     * @param array $groupValues 已出现的分组值。
     * @param mixed $legacyDb 调用方显式提供的兼容连接；仅来源声明使用时生效。
     * @return array
     */
    public function groupLabels(array $source, array $groupValues, $legacyDb = null)
    {
        $table = DataValue::safeIdentifier(isset($source['group_label_table']) ? $source['group_label_table'] : '');
        $valueField = DataValue::safeIdentifier(isset($source['group_label_value_field']) ? $source['group_label_value_field'] : '');
        $labelField = DataValue::safeIdentifier(isset($source['group_label_label_field']) ? $source['group_label_label_field'] : '');
        if ($table === '' || $valueField === '' || $labelField === '' || empty($groupValues)) {
            return [];
        }

        $db = !empty($source['group_label_use_legacy_connection']) && $legacyDb !== null
            ? $legacyDb
            : $this->database($source);
        $groupSource = $source;
        $groupSource['table_name'] = $table;
        $query = $db->table($table);
        if ($this->queryFactory !== null) {
            $mappedQuery = call_user_func($this->queryFactory, $db, $groupSource);
            if ($mappedQuery !== null) {
                if (!is_object($mappedQuery) || !is_callable([$mappedQuery, 'select'])) {
                    throw new \UnexpectedValueException('DeckCore option source factory must return a query or null.');
                }
                $query = $mappedQuery;
            }
        }
        $query->where($valueField, 'in', array_values($groupValues));
        $map = [];
        foreach (DataValue::rowsToArray($query->select()) as $row) {
            if (!isset($row[$valueField])) {
                continue;
            }
            $value = (string)$row[$valueField];
            if ($value === '') {
                continue;
            }
            if (isset($row[$labelField]) && (string)$row[$labelField] !== '') {
                $map[$value] = (string)$row[$labelField];
            } elseif (!isset($map[$value])) {
                $map[$value] = $value;
            }
        }
        return $map;
    }

    /**
     * 读取来源表字段列表。
     *
     * @param string $tableName 表名。
     * @param string $connection 连接名。
     * @return array
     */
    public function columns($tableName, $connection = '')
    {
        $db = $this->database(['connection' => $connection]);
        if (!method_exists($db, 'query')) {
            throw new \RuntimeException('DeckCore option source database cannot read table columns.');
        }
        return (new ThinkPHP5DatabaseAdapter($db))->columns($tableName);
    }

    /**
     * @param array $source 查表来源配置。
     * @return mixed
     */
    public function database(array $source = [])
    {
        $connection = isset($source['connection']) ? (string)$source['connection'] : '';
        if ($connection === '' || !method_exists($this->db, 'getConfig')) {
            return $this->db;
        }
        if ($this->connectionResolver !== null) {
            return call_user_func($this->connectionResolver, $connection);
        }
        $resolved = HostRuntime::db($connection);
        if ($resolved === null) {
            throw new \RuntimeException('DeckCore option source database connection is unavailable: ' . $connection);
        }
        return $resolved;
    }

    /**
     * 创建选项查询，宿主只能通过代码注册固定来源，配置本身不能注入 SQL。
     *
     * 例如工厂可对受控来源返回 `$db->table($fixedSubquery)`，不处理时返回 null。
     * 调用方随后统一附加过滤、排序和字段选择；工厂异常直接向上抛出。
     *
     * @param array $source 已校验表名的查表来源配置。
     * @return mixed TP5 查询构造器。
     */
    public function query(array $source)
    {
        $table = DataValue::safeIdentifier(isset($source['table_name']) ? $source['table_name'] : '');
        if ($table === '') {
            throw new \InvalidArgumentException('DeckCore option source table is invalid.');
        }
        $db = $this->database($source);
        if ($this->queryFactory !== null) {
            $query = call_user_func($this->queryFactory, $db, $source);
            if ($query !== null) {
                if (!is_object($query) || !is_callable([$query, 'select'])) {
                    throw new \UnexpectedValueException('DeckCore option source factory must return a query or null.');
                }
                return $query;
            }
        }
        return $db->table($table);
    }

    /**
     * @param mixed $query TP5 查询构造器。
     * @param array $filters 已归一化过滤条件。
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
                if (empty($values)) {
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
}
