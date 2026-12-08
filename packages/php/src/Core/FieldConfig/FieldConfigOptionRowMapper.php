<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 将已查询的 table option 行映射为 DeckCore 选项树。
 *
 * 该 mapper 不负责数据库查询或分组标签解析；调用方先完成这些宿主相关操作，
 * 再传入本批次使用的 group label map。这样分页映射仍保持稳定的 scope metadata，
 * 同时可以在不引入 TP5 依赖的情况下单独验证选项树合同。
 */
class FieldConfigOptionRowMapper
{
    /**
     * @var FieldConfigOptions
     */
    private $options;

    /**
     * @param FieldConfigOptions $options 选项显示模式和标签格式化器。
     */
    public function __construct(FieldConfigOptions $options)
    {
        $this->options = $options;
    }

    /**
     * 将一批已查询行转换为分组/平铺选项树。
     *
     * @param array $source 查表选项来源配置。
     * @param array $rows 已完成过滤和排序的数据库行。
     * @param array $groupLabelMap 分组值到展示标签的映射。
     * @return array
     */
    public function map(array $source, array $rows, array $groupLabelMap = [])
    {
        $valueField = DataValue::safeIdentifier(isset($source['value_field']) ? $source['value_field'] : '');
        $labelField = DataValue::safeIdentifier(isset($source['label_field']) ? $source['label_field'] : '');
        $groupField = DataValue::safeIdentifier(isset($source['group_field']) ? $source['group_field'] : '');
        $groupLabelField = DataValue::safeIdentifier(isset($source['group_label_field']) ? $source['group_label_field'] : '');
        $stoppedGroupField = DataValue::safeIdentifier(isset($source['stopped_group_field']) ? $source['stopped_group_field'] : '');
        $stoppedGroupValue = isset($source['stopped_group_value']) ? (string)$source['stopped_group_value'] : '';
        $stoppedGroupLabel = isset($source['stopped_group_label']) && (string)$source['stopped_group_label'] !== ''
            ? (string)$source['stopped_group_label']
            : '停投';
        $displayOption = $this->options->displayMode(isset($source['display_option']) ? $source['display_option'] : 'label');
        $displayGroup = $this->options->displayMode(isset($source['display_group']) ? $source['display_group'] : 'label');
        $additionalFields = isset($source['additional_fields']) && is_array($source['additional_fields']) ? $source['additional_fields'] : [];
        $items = [];
        $groups = [];
        $stoppedChildren = [];

        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($valueField, $row) || !array_key_exists($labelField, $row)) {
                continue;
            }
            $value = (string)$row[$valueField];
            if ($value === '') {
                continue;
            }
            $item = [
                'label' => $this->options->displayLabel($value, (string)$row[$labelField], $displayOption),
                'value' => $value,
                '__scope' => [$valueField => $value],
            ];
            $additionalValues = $this->additionalValues($row, $additionalFields);
            if (!empty($additionalValues)) {
                $item['additional_values'] = $additionalValues;
                foreach ($additionalValues as $additionalField => $additionalValue) {
                    $item['__scope'][(string)$additionalField] = (string)$additionalValue;
                }
            }
            if ($groupField !== '' && isset($row[$groupField])) {
                $groupValue = (string)$row[$groupField];
                if ($groupValue !== '') {
                    $groupLabel = isset($groupLabelMap[$groupValue])
                        ? (string)$groupLabelMap[$groupValue]
                        : ($groupLabelField !== '' && isset($row[$groupLabelField]) ? (string)$row[$groupLabelField] : $groupValue);
                    $item['__scope'][$groupField] = $groupValue;
                    if (
                        $stoppedGroupField !== ''
                        && $stoppedGroupValue !== ''
                        && array_key_exists($stoppedGroupField, $row)
                        && (string)$row[$stoppedGroupField] === $stoppedGroupValue
                    ) {
                        $item['label'] = '[' . $value . '][' . $groupLabel . ']' . (string)$row[$labelField];
                        $stoppedChildren[] = $item;
                        continue;
                    }
                    if (!isset($groups[$groupValue])) {
                        $groups[$groupValue] = [
                            'label' => $this->options->displayLabel($groupValue, $groupLabel, $displayGroup),
                            'value' => $groupValue,
                            'children' => [],
                            '__scope' => [$groupField => $groupValue],
                        ];
                    }
                    $groups[$groupValue]['children'][] = $item;
                    continue;
                }
            }
            $items[] = $item;
        }

        $result = array_merge(array_values($groups), $items);
        if (!empty($stoppedChildren)) {
            $result[] = [
                'label' => $stoppedGroupLabel,
                'value' => '__stopped__',
                'children' => $stoppedChildren,
            ];
        }
        return $result;
    }

    /**
     * @param array $row 数据库行。
     * @param array $fields 附加字段名列表。
     * @return array
     */
    private function additionalValues(array $row, array $fields)
    {
        $values = [];
        foreach ($fields as $field) {
            $key = DataValue::safeIdentifier($field);
            if ($key === '' || !array_key_exists($key, $row)) {
                continue;
            }
            $values[$key] = $row[$key];
        }
        return $values;
    }
}
