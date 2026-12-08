<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 共享查表定义服务。
 *
 * 该服务只负责把字段配置行解析为稳定的 shared lookup 层级定义，并生成
 * 查询排序与快照缓存 key。配置行读取、来源归一化和 filter key 生成通过
 * 回调注入，避免把 TP5 数据库仓储依赖带入定义层。
 */
class SharedLookupDefinitionService
{
    /** @var FieldConfigOptions */
    private $options;

    /**
     * @param FieldConfigOptions $options 选项显示规则。
     */
    public function __construct(FieldConfigOptions $options)
    {
        $this->options = $options;
    }

    /**
     * 从当前表和 common 字段配置行中收集一个 shared source 的连续层级。
     *
     * @param string $tableName 当前业务表名。
     * @param string $sourceKey shared_source_key。
     * @param array $rows 已读取的字段配置行。
     * @param callable $sourceProvider 接收字段配置行并返回 table sources。
     * @param callable $filterKeyProvider 接收 filters 并返回 canonical key。
     * @return array
     */
    public function levels($tableName, $sourceKey, array $rows, callable $sourceProvider, callable $filterKeyProvider)
    {
        $levels = [];
        $levelKeys = [];
        $signature = null;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowTable = isset($row['table_name']) ? (string)$row['table_name'] : '';
            $fieldKind = isset($row['field_kind']) ? (string)$row['field_kind'] : '';
            if ($rowTable !== (string)$tableName && !($rowTable === '' && $fieldKind === 'common')) {
                continue;
            }
            $sources = call_user_func($sourceProvider, $row);
            if (!is_array($sources)) {
                continue;
            }
            foreach ($sources as $source) {
                if (!is_array($source) || DataValue::string($source, 'shared_source_key') !== (string)$sourceKey) {
                    continue;
                }
                $currentSignature = implode('|', [
                    DataValue::string($source, 'connection'),
                    DataValue::string($source, 'table_name'),
                    call_user_func($filterKeyProvider, isset($source['filters']) && is_array($source['filters']) ? $source['filters'] : []),
                ]);
                if ($signature === null) {
                    $signature = $currentSignature;
                }
                if ($currentSignature !== $signature) {
                    // 一个 shared group 只能指向一份物理关系，避免静默暴露残缺层级。
                    return [];
                }
                $fieldKey = isset($row['field_key']) ? (string)$row['field_key'] : '';
                $level = isset($source['shared_level']) ? (int)$source['shared_level'] : 0;
                if ($fieldKey === '' || $level < 1) {
                    continue;
                }
                if (isset($levels[$fieldKey]) || isset($levelKeys[$level])) {
                    // 重复字段或层级会使父子关系不明确，运行时必须 fail-closed。
                    return [];
                }
                $levelKeys[$level] = true;
                $levels[$fieldKey] = [
                    'fieldKey' => $fieldKey,
                    'level' => $level,
                    'valueField' => DataValue::string($source, 'value_field'),
                    'labelField' => DataValue::string($source, 'label_field'),
                    'displayOption' => $this->options->displayMode(isset($source['display_option']) ? $source['display_option'] : 'label'),
                ];
            }
        }
        usort($levels, function ($left, $right) {
            return (int)$left['level'] - (int)$right['level'];
        });
        $expectedLevel = 1;
        foreach ($levels as $level) {
            if ((int)$level['level'] !== $expectedLevel) {
                // shared selector 是从 1 开始的连续层级，缺口意味着依赖关系不完整。
                return [];
            }
            $expectedLevel++;
        }
        return array_values($levels);
    }

    /**
     * 生成 shared snapshot 的稳定排序字段。
     *
     * @return array
     */
    public function orderFields(array $source, array $levels)
    {
        $orderField = DataValue::safeIdentifier(isset($source['order_field']) ? $source['order_field'] : '');
        $orderDir = strtolower(isset($source['order_dir']) ? (string)$source['order_dir'] : 'asc') === 'desc' ? 'desc' : 'asc';
        $orders = [];
        if ($orderField !== '') {
            foreach ($levels as $level) {
                if ((string)$level['valueField'] === $orderField) {
                    $orders[] = ['field' => $orderField, 'dir' => $orderDir];
                    break;
                }
            }
        }
        foreach ($levels as $level) {
            $field = DataValue::safeIdentifier((string)$level['valueField']);
            if ($field === '' || $field === $orderField) {
                continue;
            }
            $orders[] = ['field' => $field, 'dir' => 'asc'];
        }
        return $orders;
    }

    /**
     * 生成兼容现有 shared snapshot 的 cache key。
     *
     * @param string $sourceKey shared_source_key。
     * @param array $source 请求的 shared source。
     * @param array $levels 已解析层级。
     * @param string $filterKey 已归一化的 table option filter key。
     * @return string
     */
    public function cacheKey($sourceKey, array $source, array $levels, $filterKey)
    {
        $parts = [];
        foreach ($levels as $level) {
            $parts[] = implode(',', [
                isset($level['fieldKey']) ? (string)$level['fieldKey'] : '',
                isset($level['level']) ? (int)$level['level'] : 0,
                isset($level['valueField']) ? (string)$level['valueField'] : '',
                isset($level['labelField']) ? (string)$level['labelField'] : '',
                isset($level['displayOption']) ? (string)$level['displayOption'] : 'label',
            ]);
        }
        $table = isset($source['table_name']) ? (string)$source['table_name'] : '';
        if ($table === '') {
            return '';
        }
        $scopeFields = [];
        foreach (isset($source['additional_fields']) && is_array($source['additional_fields']) ? $source['additional_fields'] : [] as $field) {
            $field = DataValue::safeIdentifier((string)$field);
            if ($field !== '') {
                $scopeFields[] = $field;
            }
        }
        $scopeFields = array_values(array_unique($scopeFields));
        sort($scopeFields, SORT_STRING);
        return implode(':', [
            'flowdesk',
            'field_option_shared_v4',
            isset($source['connection']) ? (string)$source['connection'] : '',
            $table,
            (string)$filterKey,
            (string)$sourceKey,
            isset($source['order_field']) ? DataValue::safeIdentifier((string)$source['order_field']) : '',
            strtolower(isset($source['order_dir']) ? (string)$source['order_dir'] : 'asc') === 'desc' ? 'desc' : 'asc',
            sha1(implode('|', $parts)),
            sha1(implode(',', $scopeFields)),
        ]);
    }

    /** @return string */
    public function requestedLevelValueField(array $source, array $levels)
    {
        $requestedLevel = (int)(isset($source['shared_level']) ? $source['shared_level'] : 0);
        return $requestedLevel > 0 && isset($levels[$requestedLevel - 1])
            ? DataValue::safeIdentifier(isset($levels[$requestedLevel - 1]['valueField']) ? $levels[$requestedLevel - 1]['valueField'] : '')
            : '';
    }
}
