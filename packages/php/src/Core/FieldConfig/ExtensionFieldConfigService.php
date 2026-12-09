<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Page\PageActionBuilder;
use Plinth\DeckCore\Core\Page\PageFilterBuilder;
use Plinth\DeckCore\Core\Page\PageSchema;
use Plinth\DeckCore\Core\Page\PageTableBuilder;
use Plinth\DeckCore\Core\Query\ThinkPHP5DatabaseAdapter;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 单功能扩展字段配置服务。
 *
 * 功能所在 Controller 声明可扩展 JSON 容器和分组；本服务负责列表、编辑、
 * 导入导出确认和排序持久化，业务 Model 不再复制扩展表单配置逻辑。
 */
class ExtensionFieldConfigService
{
    /** @var FieldConfigSupportInterface */
    private $support;
    private $tableName;
    private $featureKey;
    private $jsonFields;
    private $groups;
    private $fieldConfigTable;
    private $database;

    /**
     * @param FieldConfigSupportInterface $support 字段配置支持对象。
     * @param string $tableName 当前业务表。
     * @param string $featureKey 当前功能 key。
     * @param array $jsonFields 可扩展 JSON 容器。
     * @param array $groups 表单分组中文名；顺序即表单分组顺序。
     */
    public function __construct($support, $tableName, $featureKey, array $jsonFields = [], array $groups = [])
    {
        $this->support = $support;
        $this->tableName = trim((string)$tableName);
        $this->featureKey = trim((string)$featureKey);
        $this->jsonFields = array_values(array_filter(array_map('strval', $jsonFields), 'strlen'));
        $this->groups = $groups;
        $this->fieldConfigTable = 'flowdesk_field_config';
        $this->database = new ThinkPHP5DatabaseAdapter($support->database());
    }

    /**
     * 构建扩展字段配置页 schema。
     *
     * @param string $schemaApi 自身 schema API，仅用于导出等派生地址。
     * @return array
     */
    public function schema($schemaApi)
    {
        $resourceApi = preg_replace('#/formExtSchema$#', '', (string)$schemaApi);
        $jsonFieldOptions = [
            ['label' => '普通字段', 'value' => '__table_field'],
        ];
        foreach ($this->availableJsonFields() as $jsonField) {
            $jsonFieldOptions[] = ['label' => $jsonField, 'value' => $jsonField];
        }
        $groupOptions = [['label' => '未分组', 'value' => '']];
        foreach ($this->availableGroups() as $title) {
            $groupOptions[] = ['label' => (string)$title, 'value' => (string)$title];
        }
        return PageSchema::make('flowadmin.form-ext', '扩展表单配置')
            ->listApi($resourceApi . '/formExtData')
            ->saveApi($resourceApi . '/formExtSave')
            ->metadataApi('record', $resourceApi . '/formExtRecord')
            ->metadataApi('source', $resourceApi . '/formExtSource')
            ->metadataApi('order', $resourceApi . '/formExtOrder')
            ->filters(function (PageFilterBuilder $filter) use ($jsonFieldOptions, $groupOptions) {
                $filter->text('field_code')->hint('字段key')->width(150)->fuzzy('contains');
                $filter->text('field_label')->hint('字段名称')->width(150)->fuzzy('contains');
                $filter->multiSelect('json_field')->hint('所属JSON字段')->width(190)->options($jsonFieldOptions);
                $filter->select('section_key')->hint('表单分组')->width(130)->options($groupOptions);
                $filter->select('status')->hint('状态')->width(105)->options([
                    ['label' => '正常', 'value' => 1],
                    ['label' => '停用', 'value' => 0],
                ]);
            })
            ->table('id', function (PageTableBuilder $table) {
                $table->cellCopy()->multiline(true, true)->reorderColumns();
                $table->text('field_code', '字段key');
                $table->text('field_label', '字段名称');
                $table->text('component', '组件');
                $table->text('jsonFieldLabel', '所属JSON字段');
                $table->text('section_title', '表单分组');
                $table->text('sort_order', '排序');
                $table->text('value_type', '值类型');
                $table->tag('statusLabel', '状态')->switchAction('changeExtFieldStatus', 'status', [0 => '停用', 1 => '正常']);
                $table->text('updated_at', '更新时间');
                $table->text('id', 'ID');
                $table->actions(['editExtField', 'openExtFieldDetail'])->fixedRight();
            })
            ->actions(function (PageActionBuilder $action) use ($resourceApi) {
                $action->create('addExtField', '新增')->form('extFieldForm');
                $action->toolbar('orderExtField', '批量重排')->form('extFieldOrderForm')->api($resourceApi . '/formExtOrderSave')->reload(true);
                $action->toolbar('exportExtField', '导出JSON')->type('formExtExport');
                $action->toolbar('importExtField', '导入JSON')
                    ->form('extFieldImportForm')
                    ->api($resourceApi . '/formExtImportSave')
                    ->previewApi($resourceApi . '/formExtImportPreview')
                    ->reload(true);
                $action->edit('editExtField', '编辑')->form('extFieldForm');
                $action->detail('openExtFieldDetail', '详情')->form('extFieldForm');
                $action->row('changeExtFieldStatus', '启停')->api($resourceApi . '/formExtStatus')->reload(true)
                    ->confirm('确认修改状态', '确定要修改该扩展字段状态吗？');
            })
            ->form('extFieldForm', '扩展字段', function ($form) use ($resourceApi) {
                ExtensionFieldConfigFormSchema::configure(
                    $form,
                    $this->context(),
                    $this->featureKey,
                    $resourceApi . '/formExtSource',
                    $resourceApi . '/formExtRecord'
                );
            })
            ->form('extFieldImportForm', '导入扩展字段', function ($form) use ($resourceApi) {
                $form->drawer()->width(720);
                $form->section('import', '导入确认', function ($section) use ($resourceApi) {
                    $section->textarea('import_json', 'JSON内容')->required()->height(220);
                });
            })
            ->form('extFieldOrderForm', '扩展字段排序', function ($form) use ($resourceApi) {
                $form->modal()->width(1080);
                $form->section('order', '排序范围', function ($section) use ($resourceApi) {
                    $section->fieldOrder('field_order', '字段顺序')
                        ->orderApi($resourceApi . '/formExtOrder')
                        ->width(920);
                });
            })
            ->permissions([
                'addExtField' => true,
                'orderExtField' => true,
                'exportExtField' => true,
                'importExtField' => true,
                'editExtField' => true,
                'openExtFieldDetail' => true,
                'changeExtFieldStatus' => true,
            ])
            ->columnPrefs()
            ->tablePreferences()
            ->description('维护当前功能的扩展表单字段；JSON 容器由所属功能声明。')->toArray();
    }

    public function context()
    {
        return [
            // 列表筛选、编辑表单和保存校验必须使用同一份上下文。
            // 旧配置可能先导入数据库、后补功能声明，不能因此让编辑器丢选项。
            'scopeKey' => $this->tableName,
            'jsonFields' => $this->availableJsonFields(),
            'groups' => $this->availableGroups(),
        ];
    }

    /** 返回当前功能扩展字段行。 */
    public function rows(array $params = [])
    {
        $query = $this->db()->table($this->fieldConfigTable)
            ->where('scope_key', $this->tableName)
            ->where('field_category', '<>', 'table_json')
            ->where('field_category', '<>', 'common');
        if (!empty($params['field_code'])) {
            $query->whereLike('field_code', '%' . (string)$params['field_code'] . '%');
        }
        if (!empty($params['field_label'])) {
            $query->whereLike('field_label', '%' . (string)$params['field_label'] . '%');
        }
        if (!empty($params['status']) || isset($params['status']) && $params['status'] !== '') {
            $query->where('status', (int)$params['status']);
        }
        $jsonFilters = $this->jsonFilterValues(DataValue::value($params, 'json_field', []));
        if (!empty($jsonFilters)) {
            $query->where(function ($query) use ($jsonFilters) {
                $first = true;
                foreach ($jsonFilters as $jsonField) {
                    if ($jsonField === '__table_field') {
                        if ($first) {
                            $query->where('field_category', 'table_field');
                        } else {
                            $query->whereOr('field_category', 'table_field');
                        }
                    } else {
                        $condition = function ($query) use ($jsonField) {
                            $query->where('json_field', $jsonField)
                                ->whereOr('parent_json_field', 'like', '%' . $this->tableName . '.' . $jsonField . '%');
                        };
                        if ($first) {
                            $query->where($condition);
                        } else {
                            $query->whereOr($condition);
                        }
                    }
                    $first = false;
                }
            });
        }
        $section = trim((string)DataValue::value($params, 'section_key', ''));
        if ($section !== '') {
            $query->where(function ($query) use ($section) {
                $query->where('section_key', $section)->whereOr('section_title', $section);
            });
        }
        $rows = [];
        foreach (DataValue::rowsToArray($query->order('status', 'desc')->order('sort_order', 'asc')->order('id', 'asc')->select()) as $row) {
            if (!$this->belongsToContext($row)) {
                continue;
            }
            $rows[] = $this->map($row);
        }
        return ['rows' => $rows, 'total' => count($rows), 'pagination' => ['page' => 1, 'pageSize' => max(1, count($rows)), 'total' => count($rows)]];
    }

    /** 读取单条扩展字段。 */
    public function record(array $params)
    {
        $id = (int)DataValue::value($params, 'id');
        $row = $this->find($id);
        return ['row' => $this->map($row)];
    }

    /**
     * 更新当前作用域字段的启停状态，不修改其他配置或业务数据。
     *
     * @param array $data 包含字段 id 和 0/1 状态的请求参数。
     * @return array 更新结果；无效状态或不属于当前作用域时抛出异常。
     */
    public function changeStatus(array $data)
    {
        $id = (int)DataValue::value($data, 'id');
        $this->find($id);
        $status = DataValue::value($data, 'status', null);
        if (!in_array($status, [0, 1, '0', '1'], true)) {
            throw new \InvalidArgumentException('字段状态无效');
        }
        $this->db()->table($this->fieldConfigTable)->where('id', $id)->update(['status' => (int)$status]);
        return ['saved' => true, 'id' => $id];
    }

    /** 保存或更新当前功能扩展字段。 */
    public function save(array $data)
    {
        $id = (int)DataValue::value($data, 'id');
        if ($id > 0) {
            $existing = $this->find($id);
            $data = $this->mergeExistingEditorData($data, $existing);
        }
        $jsonFields = $this->jsonFieldsFromData($data);
        $data['field_category'] = empty($jsonFields) ? 'table_field' : 'json_child';
        $data['scope_key'] = $this->tableName;
        if (!empty($jsonFields)) {
            $data['parent_json_field'] = $this->parentJsonFields($jsonFields);
            $data['json_field'] = $jsonFields[0];
        }
        $sectionTitle = $this->sectionTitle(DataValue::string($data, 'section_key'));
        $data['section_key'] = $sectionTitle;
        $data['section_title'] = $sectionTitle;
        try {
            $payload = $this->support->normalizePayload($data);
        } catch (FieldConfigValidationException $exception) {
            return ['saved' => false, 'errors' => $exception->errors()];
        }
        $payload['field_category'] = empty($jsonFields) ? 'table_field' : 'json_child';
        $payload['section_key'] = $sectionTitle;
        $payload['section_title'] = $sectionTitle;
        if ($id > 0) {
            $duplicate = $this->findByCode($payload['field_category'], $payload['field_code']);
            if ($duplicate && (int)(isset($duplicate['id']) ? $duplicate['id'] : 0) !== $id) {
                return ['saved' => false, 'errors' => ['field_code' => '字段代码已存在']];
            }
            $this->db()->table($this->fieldConfigTable)->where('id', $id)->update($payload);
            return ['saved' => true, 'id' => $id];
        }
        return $this->database->upsert($this->fieldConfigTable, ['field_category', 'scope_key', 'field_code'], $payload);
    }

    /**
     * 补齐编辑表单未提交的字段配置值。
     *
     * 配置表单允许按页面能力省略部分字段，例如 allow_data_scope；更新时只
     * 合并缺失键，明确提交的空字符串、空数组和 0 仍然表示用户主动清空或关闭。
     * 这样可以避免 payload normalizer 的默认值覆盖已有 canonical 配置。
     *
     * @param array $data 当前表单提交值。
     * @param array $existing 已映射为编辑器结构的现有字段配置。
     * @return array
     */
    /** 局部更新保留完整的编辑器视图，包括字段所属的全部 JSON 容器。 */
    private function mergeExistingEditorData(array $data, array $existing)
    {
        return $this->mergeMissingEditorData($data, $this->map($existing));
    }

    private function mergeMissingEditorData(array $data, array $existing)
    {
        foreach ([
            'field_code', 'field_label', 'json_field', 'section_key', 'section_title',
            'sort_order', 'component', 'value_type', 'help', 'remark', 'allow_data_scope',
            'option_config', 'option_filter_rules', 'field_visibility_rules', 'linkage_rules',
            'validation_rules', 'auto_fill_rules', 'additional_fields', 'status',
        ] as $field) {
            if (!array_key_exists($field, $data) && array_key_exists($field, $existing)) {
                $data[$field] = $existing[$field];
            }
        }
        return $data;
    }

    /** 可复用的当前功能扩展字段选项。 */
    public function sourceOptions()
    {
        $items = [];
        $result = $this->rows();
        foreach ($result['rows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (isset($row['field_code'])) {
                $items[] = ['label' => $row['field_label'] . ' (' . $row['field_code'] . ')', 'value' => $row['id']];
            }
        }
        return ['items' => $items];
    }

    /** 返回当前功能扩展字段排序树。 */
    public function orderTree()
    {
        $ungrouped = ['section_key' => '', 'section_title' => '未分组', 'collapsed' => false, 'fields' => []];
        $sections = [];
        $result = $this->rows();
        foreach ($result['rows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = (string)(isset($row['section_key']) ? $row['section_key'] : '');
            $title = (string)(isset($row['section_title']) ? $row['section_title'] : '');
            if ($key === '' && $title !== '') {
                $key = $title;
            }
            if ($key === '') {
                $ungrouped['fields'][] = $row;
                continue;
            }
            if (!isset($sections[$key])) {
                $sections[$key] = ['section_key' => $key, 'section_title' => $title ?: $key, 'collapsed' => false, 'fields' => []];
            }
            $sections[$key]['fields'][] = $row;
        }
        return ['table_name' => $this->tableName, 'sections' => array_merge([$ungrouped], array_values($sections))];
    }

    /** 保存排序树；只接受当前功能声明的分组（整批原子提交）。 */
    public function saveOrder(array $params)
    {
        $order = DataValue::value($params, 'field_order');
        if (is_string($order)) {
            $order = json_decode($order, true);
        }
        $sections = isset($order['sections']) && is_array($order['sections']) ? $order['sections'] : [];
        $sort = 10;
        $updates = [];
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $key = (string)(isset($section['section_key']) ? $section['section_key'] : '');
            $title = (string)(isset($section['section_title']) ? $section['section_title'] : '');
            if ($key !== '' && $title === '') {
                $title = $key;
            }
            foreach ((array)(isset($section['fields']) ? $section['fields'] : []) as $field) {
                $id = (int)(isset($field['id']) ? $field['id'] : 0);
                if (!$id || !$this->find($id)) {
                    continue;
                }
                $updates[] = [
                    'id' => $id,
                    'payload' => [
                        'section_key' => $key,
                        'section_title' => $key === '' ? '' : ($title ?: $key),
                        'sort_order' => $sort,
                    ],
                ];
                $sort += 10;
            }
        }
        $this->runInTransaction(function () use ($updates) {
            foreach ($updates as $item) {
                $this->db()->table($this->fieldConfigTable)->where('id', $item['id'])->update($item['payload']);
            }
        });
        return ['saved' => true, 'count' => count($updates)];
    }

    /** 解析导入 JSON 并返回变更预览。 */
    public function importPreview(array $params)
    {
        $rows = $this->importRows($params);
        $changes = [];
        foreach ($rows as $row) {
            $payload = $this->normalizeImportRow($row);
            $existing = $this->findByCode($payload['field_category'], $payload['field_code']);
            $changes[] = [
                'action' => $existing ? 'update' : 'create',
                'field_code' => $payload['field_code'],
                'field_label' => $payload['field_label'],
                'json_field' => $payload['json_field'],
                'section_title' => $payload['section_title'],
                'before' => $existing ? $this->map($existing) : null,
                'after' => $existing ? $this->mergeImportPayload($this->find((int)$existing['id']), $payload) : $payload,
            ];
        }
        return ['changes' => $changes, 'previewToken' => md5(json_encode($rows))];
    }

    /** 执行已确认的导入（先全量校验，再整批原子提交）。 */
    public function importSave(array $params)
    {
        $rows = $this->importRows($params);
        $prepared = [];
        foreach ($rows as $row) {
            $prepared[] = $this->normalizeImportRow($row);
        }
        $changes = [];
        $this->runInTransaction(function () use ($prepared, &$changes) {
            foreach ($prepared as $payload) {
                $existing = $this->findByCode($payload['field_category'], $payload['field_code']);
                if ($existing) {
                    $payload = $this->mergeImportPayload($this->find((int)$existing['id']), $payload);
                    $this->db()->table($this->fieldConfigTable)->where('id', (int)$existing['id'])->update($payload);
                } else {
                    $this->database->upsert($this->fieldConfigTable, ['field_category', 'scope_key', 'field_code'], $payload);
                }
                $changes[] = $payload;
            }
        });
        return ['saved' => true, 'count' => count($changes)];
    }

    /** 在数据库连接支持事务时执行原子回调。 */
    private function runInTransaction(callable $fn)
    {
        $db = $this->db();
        $canTrans = is_object($db)
            && method_exists($db, 'startTrans')
            && method_exists($db, 'commit')
            && method_exists($db, 'rollback');
        if (!$canTrans) {
            $fn();
            return;
        }
        $db->startTrans();
        try {
            $fn();
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignore) {
            }
            throw $e;
        }
    }

    /** 导出当前功能的扩展字段结构；仅用于 DeckCore 内部配置迁移。 */
    public function export()
    {
        $rows = $this->rows()['rows'];
        foreach ($rows as &$row) {
            unset($row['id'], $row['statusLabel'], $row['jsonFieldLabel']);
        }
        unset($row);
        return [
            'version' => 1,
            'table_name' => $this->tableName,
            'fields' => $rows,
        ];
    }

    /**
     * 合并重复字段：重复记录更新配置，选项配置只追加缺失项，避免导入覆盖已维护选项。
     */
    private function mergeImportPayload(array $existing, array $incoming)
    {
        $existingOptions = DataValue::decodeJson(isset($existing['option_config']) ? $existing['option_config'] : '', []);
        $incomingOptions = DataValue::decodeJson(isset($incoming['option_config']) ? $incoming['option_config'] : '', []);
        $seen = [];
        foreach ($existingOptions as $option) {
            $seen[] = md5(json_encode($option));
        }
        foreach ($incomingOptions as $option) {
            $key = md5(json_encode($option));
            if (!in_array($key, $seen, true)) {
                $existingOptions[] = $option;
                $seen[] = $key;
            }
        }
        $incoming['option_config'] = DataValue::jsonText($existingOptions);
        return $incoming;
    }

    private function importRows(array $params)
    {
        $text = DataValue::string($params, 'import_json');
        $rows = json_decode($text, true);
        if (is_array($rows) && isset($rows['fields']) && is_array($rows['fields'])) {
            $rows = $rows['fields'];
        }
        if (!is_array($rows)) {
            throw new \InvalidArgumentException('导入内容不是有效JSON数组');
        }
        return $rows;
    }

    private function normalizeImportRow(array $row)
    {
        $data = $row;
        $jsonFields = $this->jsonFieldsFromData($data);
        $data['field_category'] = empty($jsonFields) ? 'table_field' : 'json_child';
        $data['scope_key'] = $this->tableName;
        if (!empty($jsonFields)) {
            $data['parent_json_field'] = $this->parentJsonFields($jsonFields);
            $data['json_field'] = $jsonFields[0];
        }
        $sectionTitle = $this->sectionTitle(DataValue::string($data, 'section_key', isset($data['section_title']) ? (string)$data['section_title'] : ''));
        $data['section_key'] = $sectionTitle;
        $data['section_title'] = $sectionTitle;
        $payload = $this->support->normalizePayload($data);
        $payload['section_key'] = $sectionTitle;
        $payload['section_title'] = $sectionTitle;
        return $payload;
    }

    /**
     * 归一化多选搜索值。
     */
    private function jsonFilterValues($value)
    {
        if (is_string($value) && $value !== '' && strpos($value, ',') !== false) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            $value = [$value];
        }
        $values = [];
        foreach ($value as $item) {
            $item = trim((string)$item);
            if ($item !== '' && !in_array($item, $values, true)) {
                $values[] = $item;
            }
        }
        return $values;
    }

    /**
     * 合并功能声明和当前 scope 中已经初始化的 JSON 容器。
     *
     * 旧配置导入可能先于页面声明补齐容器；列表筛选必须仍能显示和查询这些
     * 已存在字段，避免初始化顺序把字段配置误显示成“不完整”。
     *
     * @return array
     */
    private function availableJsonFields()
    {
        $fields = [];
        foreach ($this->jsonFields as $field) {
            if (!in_array($field, $fields, true)) {
                $fields[] = $field;
            }
        }
        if (!is_object($this->db()) || !is_callable([$this->db(), 'table'])) {
            return $fields;
        }
        foreach (DataValue::rowsToArray($this->db()->table($this->fieldConfigTable)
            ->where('scope_key', $this->tableName)
            ->select()) as $row) {
            $category = (string)(isset($row['field_category']) ? $row['field_category'] : '');
            if ($category !== 'table_json' && $category !== 'json_child') {
                continue;
            }
            $field = trim((string)(isset($row['json_field']) ? $row['json_field'] : ''));
            if ($field !== '' && $field !== 'root' && !in_array($field, $fields, true)) {
                $fields[] = $field;
            }
        }
        return $fields;
    }

    /**
     * 合并功能声明和当前 scope 中已有字段的中文分组。
     *
     * @return array
     */
    private function availableGroups()
    {
        $groups = [];
        foreach ($this->groups as $group) {
            $group = trim((string)$group);
            if ($group !== '' && !in_array($group, $groups, true)) {
                $groups[] = $group;
            }
        }
        if (!is_object($this->db()) || !is_callable([$this->db(), 'table'])) {
            return $groups;
        }
        foreach (DataValue::rowsToArray($this->db()->table($this->fieldConfigTable)
            ->where('scope_key', $this->tableName)
            ->order('sort_order', 'asc')
            ->select()) as $row) {
            $group = trim((string)(isset($row['section_title']) ? $row['section_title'] : ''));
            if ($group !== '' && !in_array($group, $groups, true)) {
                $groups[] = $group;
            }
        }
        return $groups;
    }

    /**
     * 读取多选 JSON 容器；兼容旧导出数据的单值或 root。
     */
    private function jsonFieldsFromData(array $data)
    {
        $value = DataValue::value($data, 'json_field', []);
        if (is_string($value) && $value !== '' && strpos($value, ',') !== false) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            $value = [$value];
        }
        $fields = [];
        foreach ($value as $field) {
            $field = trim((string)$field);
            if ($field === '' || $field === 'root') {
                continue;
            }
            if (!in_array($field, $this->availableJsonFields(), true)) {
                throw new \InvalidArgumentException('所属JSON字段不属于当前功能');
            }
            if (!in_array($field, $fields, true)) {
                $fields[] = $field;
            }
        }
        return $fields;
    }

    private function parentJsonFields(array $jsonFields)
    {
        return array_map(function ($jsonField) {
            return $this->tableName . '.' . $jsonField;
        }, $jsonFields);
    }

    private function sectionTitle($key)
    {
        $title = trim((string)$key);
        foreach ($this->availableGroups() as $groupTitle) {
            if ((string)$groupTitle === $title) {
                return (string)$groupTitle;
            }
        }
        return '';
    }

    private function db()
    {
        return $this->support->database();
    }

    private function find($id)
    {
        $row = DataValue::rowsToArray($this->db()->table($this->fieldConfigTable)->where('id', (int)$id)->find());
        if (!$row || !$this->belongsToContext($row)) {
            throw new \InvalidArgumentException('扩展字段不存在');
        }
        return $row;
    }

    private function findByCode($category, $code)
    {
        $row = $this->db()->table($this->fieldConfigTable)
            ->where('scope_key', $this->tableName)
            ->where('field_category', $category)
            ->where('field_code', $code)->find();
        return $row ? DataValue::rowsToArray($row) : [];
    }

    private function belongsToContext(array $row)
    {
        $kind = (string)(isset($row['field_category']) ? $row['field_category'] : (isset($row['field_kind']) ? $row['field_kind'] : ''));
        if (!in_array($kind, ['table_field', 'json_child'], true)) {
            return false;
        }
        return (string)(isset($row['scope_key']) ? $row['scope_key'] : '') === $this->tableName;
    }

    private function map(array $row)
    {
        $mapped = $this->support->mapRow($row);
        $jsonFields = isset($mapped['parent_json_field']) && is_array($mapped['parent_json_field'])
            ? $mapped['parent_json_field']
            : [];
        $jsonFields = array_values(array_filter(array_map(function ($parent) {
            return strrchr((string)$parent, '.') === false ? (string)$parent : substr((string)$parent, strrpos((string)$parent, '.') + 1);
        }, $jsonFields), function ($field) {
            return $field !== '' && $field !== 'root';
        }));
        $jsonField = $jsonFields;
        $mapped['jsonFieldLabel'] = empty($jsonFields) ? '普通字段' : implode(', ', $jsonFields);
        $mapped['statusLabel'] = (int)(isset($mapped['status']) ? $mapped['status'] : 1) === 0 ? '停用' : '正常';
        $mapped['field_code'] = (string)(isset($mapped['field_key']) ? $mapped['field_key'] : (isset($mapped['field_code']) ? $mapped['field_code'] : ''));
        $mapped['field_label'] = (string)(isset($mapped['field_label']) ? $mapped['field_label'] : '');
        $mapped['field_key'] = $mapped['field_code'];
        $mapped['json_field'] = $jsonField;
        $mapped['scope_key'] = $this->tableName;
        $mapped['section_key'] = (string)(isset($mapped['section_key']) ? $mapped['section_key'] : '');
        $mapped['section_title'] = (string)(isset($mapped['section_title']) ? $mapped['section_title'] : '');
        return $mapped;
    }
}
