<?php

namespace Plinth\DeckCore\Core\System;

use Plinth\DeckCore\Core\FieldConfig\FieldConfigFormSchema;
use Plinth\DeckCore\Core\FieldConfig\FieldConfigSupportInterface;
use Plinth\DeckCore\Core\FieldConfig\FieldConfigValidationException;

/**
 * 选择器配置核心业务服务（范围展开、保存上下文预处理、排序树与重排）。
 */
class SelectorConfigService
{
    /** @var SelectorConfigStoreInterface */
    private $store;

    /** @var FieldConfigSupportInterface */
    private $support;

    public function __construct(SelectorConfigStoreInterface $store, FieldConfigSupportInterface $support)
    {
        $this->store = $store;
        $this->support = $support;
    }

    /**
     * 准备字段配置保存 payload。
     *
     * @param array $data 字段配置表单提交数据。
     * @return array 保存上下文。
     */
    public function prepareSave(array $data)
    {
        $component = isset($data['component']) ? (string)$data['component'] : '';
        if (!isset($data['component']) || !in_array($component, array_keys(FieldConfigFormSchema::selectorComponentOptions()), true)) {
            return ['data' => $data, 'errors' => ['component' => '选择器配置只允许单选、单选按钮、多选或复选框']];
        }
        $data = $this->preserveExtensionFields($data);
        try {
            $payloads = [];
            foreach ($this->scopeKeysFromData($data) as $scopeKey) {
                $row = $data;
                $row['scope_key'] = $scopeKey;
                $payloads[] = $this->support->normalizePayload($row);
            }
        } catch (FieldConfigValidationException $exception) {
            return ['data' => $data, 'errors' => $exception->errors()];
        }
        return [
            'data' => $data,
            'payload' => $payloads[0],
            'payloads' => $payloads,
        ];
    }

    /**
     * Preserve extension-form layout data while the selector editor saves the same row.
     *
     * @param array $data Selector form payload.
     * @return array Payload with extension-owned values retained for edits.
     */
    private function preserveExtensionFields(array $data)
    {
        if (empty($data['id'])) {
            return $data;
        }
        $existing = $this->store->findById((int)$data['id']);
        if (!is_array($existing) || empty($existing)) {
            return $data;
        }
        foreach ([
            'parent_json_field',
            'json_field',
            'section_key',
            'section_title',
            'sort_order',
            'auto_fill_rules',
            'additional_fields',
        ] as $field) {
            if (!array_key_exists($field, $data) && array_key_exists($field, $existing)) {
                $data[$field] = $existing[$field];
            }
        }
        return $data;
    }

    /**
     * 字段配置编辑时移动原 id 到目标范围，其余范围按唯一键 upsert。
     *
     * @param array $context 保存上下文。
     * @param array $keyFields 唯一键列表。
     * @return array 保存结果。
     */
    public function savePreparedContext(array $context, array $keyFields = ['field_category', 'scope_key', 'field_code'])
    {
        $data = $context['data'];
        $payloads = isset($context['payloads']) ? $context['payloads'] : [$context['payload']];
        $result = ['saved' => true, 'keys' => []];
        if (!empty($data['id'])) {
            $exists = $this->store->findById((int)$data['id']);
            if (is_array($exists) && !empty($exists)) {
                $index = 0;
                foreach ($payloads as $candidateIndex => $candidate) {
                    if ($candidate['scope_key'] === $exists['scope_key']) {
                        $index = $candidateIndex;
                        break;
                    }
                }
                $this->store->updateById((int)$data['id'], $payloads[$index]);
                if (count($payloads) === 1) {
                    return ['saved' => true, 'key' => (int)$data['id']];
                }
                $result['keys'][] = (int)$data['id'];
                unset($payloads[$index]);
            }
        }

        foreach ($payloads as $payload) {
            $result['keys'][] = $this->store->upsertRow($keyFields, $payload);
        }
        return $result;
    }

    /**
     * 展开通用字段的范围选择。数据库仍按一范围一行保存。
     *
     * @param array $data 字段配置表单数据。
     * @return string[]
     */
    private function scopeKeysFromData(array $data)
    {
        $category = isset($data['field_category']) ? (string)$data['field_category']
            : (isset($data['field_kind']) ? (string)$data['field_kind'] : '');
        if ($category !== 'common') {
            return [isset($data['scope_key']) ? (string)$data['scope_key'] : (isset($data['table_name']) ? (string)$data['table_name'] : '')];
        }

        $mode = isset($data['scope_mode']) ? (string)$data['scope_mode'] : '';
        if ($mode === 'module') {
            return $this->scopeValues('module:', isset($data['scope_modules']) ? $data['scope_modules'] : []);
        }
        if ($mode === 'feature') {
            return $this->scopeValues('feature:', isset($data['scope_features']) ? $data['scope_features'] : []);
        }
        if ($mode === 'all') {
            return ['all'];
        }
        throw new FieldConfigValidationException(['scope_mode' => '请选择通用范围']);
    }

    private function scopeValues($prefix, $values)
    {
        if (!is_array($values)) {
            $values = preg_split('/[\s,]+/', (string)$values, -1, PREG_SPLIT_NO_EMPTY);
        }
        $result = [];
        foreach ($values as $value) {
            $value = trim((string)$value);
            if ($value !== '') {
                $result[] = $prefix . $value;
            }
        }
        if ($result === []) {
            $field = $prefix === 'module:' ? 'scope_modules' : 'scope_features';
            throw new FieldConfigValidationException([$field => '请至少选择一项适用范围']);
        }
        return $result;
    }

    /**
     * 返回字段排序管理器需要的分组树。
     *
     * @param array $params 支持 table_name。
     * @param string $defaultTableName 宿主默认排序表名。
     * @return array
     */
    public function fieldOrderTree(array $params = [], $defaultTableName = '')
    {
        $tableName = isset($params['table_name']) ? trim((string)$params['table_name']) : '';
        if ($tableName === '') {
            $tableName = trim((string)$defaultTableName);
        }
        if ($tableName === '') {
            return [
                'table_name' => '',
                'sections' => [],
            ];
        }

        $rows = $this->mappedOrderRows();
        $sections = [];
        $sectionIndexes = [];
        foreach ($rows as $row) {
            if (!$this->rowBelongsToOrderTable($row, $tableName)) {
                continue;
            }
            $sectionKey = isset($row['section_key']) ? (string)$row['section_key'] : '';
            if ($sectionKey === '') {
                $sectionKey = 'default';
            }
            $sectionTitle = isset($row['section_title']) && (string)$row['section_title'] !== ''
                ? (string)$row['section_title']
                : ($sectionKey === 'default' ? '未分组' : $sectionKey);
            if (!isset($sectionIndexes[$sectionKey])) {
                $sectionIndexes[$sectionKey] = count($sections);
                $sections[] = [
                    'section_key' => $sectionKey,
                    'section_title' => $sectionTitle,
                    'collapsed' => false,
                    'fields' => [],
                ];
            }
            $sections[$sectionIndexes[$sectionKey]]['fields'][] = [
                'id' => isset($row['id']) ? (int)$row['id'] : 0,
                'field_kind' => isset($row['field_kind']) ? (string)$row['field_kind'] : '',
                'table_name' => isset($row['table_name']) ? (string)$row['table_name'] : '',
                'field_key' => isset($row['field_key']) ? (string)$row['field_key'] : '',
                'field_label' => isset($row['field_label']) ? (string)$row['field_label'] : '',
                'component' => isset($row['component']) ? (string)$row['component'] : '',
                'sort_order' => isset($row['sort_order']) ? (int)$row['sort_order'] : 0,
            ];
        }

        return [
            'table_name' => $tableName,
            'sections' => array_values($sections),
        ];
    }

    /**
     * 批量重写某个业务表字段配置的排序号。
     *
     * @param array $params 支持 table_name、section_key、sort_start、sort_step。
     * @return array
     */
    public function reorderFields(array $params)
    {
        $tableName = isset($params['table_name']) ? trim((string)$params['table_name']) : '';
        if ($tableName === '') {
            return [
                'saved' => false,
                'errors' => ['table_name' => '表名必填'],
            ];
        }

        if (isset($params['field_order'])) {
            return $this->saveFieldOrderTree($tableName, $params);
        }

        $sectionKey = isset($params['section_key']) ? trim((string)$params['section_key']) : '';
        $sort = isset($params['sort_start']) ? (int)$params['sort_start'] : 10;
        $step = isset($params['sort_step']) ? (int)$params['sort_step'] : 10;
        if ($step <= 0) {
            $step = 10;
        }

        $ids = $this->store->scopeOrderIds($tableName, $sectionKey);
        $count = 0;
        foreach ($ids as $id) {
            $this->store->updateById((int)$id, ['sort_order' => $sort]);
            $sort += $step;
            $count++;
        }

        return [
            'saved' => true,
            'count' => $count,
            'table_name' => $tableName,
            'section_key' => $sectionKey,
        ];
    }

    private function saveFieldOrderTree($tableName, array $params)
    {
        $fieldOrder = $params['field_order'];
        if (is_string($fieldOrder)) {
            $decoded = json_decode($fieldOrder, true);
            $fieldOrder = is_array($decoded) ? $decoded : [];
        }
        $sections = isset($fieldOrder['sections']) && is_array($fieldOrder['sections']) ? $fieldOrder['sections'] : [];
        if (empty($sections)) {
            return [
                'saved' => false,
                'errors' => ['field_order' => '字段顺序不能为空'],
            ];
        }

        $sort = isset($params['sort_start']) ? (int)$params['sort_start'] : 10;
        $step = isset($params['sort_step']) ? (int)$params['sort_step'] : 10;
        if ($step <= 0) {
            $step = 10;
        }

        $allowed = [];
        foreach ($this->mappedOrderRows() as $row) {
            if (!$this->rowBelongsToOrderTable($row, $tableName) || empty($row['id'])) {
                continue;
            }
            $allowed[(int)$row['id']] = $row;
        }

        $seen = [];
        $count = 0;
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $sectionKey = isset($section['section_key']) ? trim((string)$section['section_key']) : '';
            $sectionTitle = isset($section['section_title']) ? trim((string)$section['section_title']) : '';
            if ($sectionKey === '') {
                $sectionKey = 'default';
            }
            if ($sectionTitle === '') {
                $sectionTitle = $sectionKey === 'default' ? '未分组' : $sectionKey;
            }
            $fields = isset($section['fields']) && is_array($section['fields']) ? $section['fields'] : [];
            foreach ($fields as $field) {
                if (!is_array($field) || empty($field['id'])) {
                    continue;
                }
                $id = (int)$field['id'];
                if (isset($seen[$id]) || !isset($allowed[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $payload = [
                    'section_key' => $sectionKey === 'default' ? '' : $sectionKey,
                    'section_title' => $sectionKey === 'default' ? '' : $sectionTitle,
                    'sort_order' => $sort,
                ];
                $this->store->updateById($id, $payload);
                $sort += $step;
                $count++;
            }
        }

        return [
            'saved' => true,
            'count' => $count,
            'table_name' => $tableName,
        ];
    }

    private function mappedOrderRows()
    {
        $mapped = [];
        foreach ($this->store->enabledOrderRows() as $row) {
            if (is_array($row)) {
                $mapped[] = $this->support->mapRow($row);
            }
        }
        return $mapped;
    }

    private function rowBelongsToOrderTable(array $row, $tableName)
    {
        $fieldKind = isset($row['field_kind']) ? (string)$row['field_kind'] : '';
        $rowTable = isset($row['table_name']) ? (string)$row['table_name'] : '';
        $sectionKey = isset($row['section_key']) ? (string)$row['section_key'] : '';
        if ($fieldKind === 'json_child' && $rowTable === (string)$tableName) {
            return true;
        }
        if ($fieldKind === 'common' && $sectionKey !== '') {
            return true;
        }
        return false;
    }
}
