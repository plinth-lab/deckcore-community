<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 字段选项展示文案服务。
 *
 * 固定选项直接从配置生成映射，查表选项复用完整快照服务；来源兼容修正
 * 通过回调注入，避免该类了解历史字段配置或 TP5 请求上下文。
 */
class FieldConfigOptionLabelService
{
    /** @var FieldConfigOptions */
    private $options;

    /** @var FieldConfigOptionSnapshotService */
    private $snapshots;

    /**
     * @param FieldConfigOptions $options 选项配置解析器。
     * @param FieldConfigOptionSnapshotService $snapshots 查表快照服务。
     */
    public function __construct(FieldConfigOptions $options, FieldConfigOptionSnapshotService $snapshots)
    {
        $this->options = $options;
        $this->snapshots = $snapshots;
    }

    /**
     * 从一份已解析 option_config 生成 value => label 映射。
     *
     * @param array $config option_config。
     * @param callable|null $normalizeSource 历史来源兼容归一化回调。
     * @return array
     */
    public function map(array $config, ?callable $normalizeSource = null)
    {
        $fixed = $this->fixed($config);
        if (!empty($fixed)) {
            return $fixed;
        }

        foreach ($this->options->tableSources($config) as $source) {
            if ($normalizeSource !== null) {
                $source = call_user_func($normalizeSource, $source);
            }
            return $this->table($source);
        }
        return [];
    }

    /**
     * @param array $config option_config。
     * @return array
     */
    public function fixed(array $config)
    {
        $labels = [];
        foreach ($this->options->fixedItems($config) as $item) {
            $value = isset($item['value']) ? (string)$item['value'] : '';
            if ($value === '') {
                continue;
            }
            $label = isset($item['label']) && (string)$item['label'] !== '' ? (string)$item['label'] : $value;
            $displayMode = isset($item['display_option']) ? $item['display_option'] : 'label';
            $labels[$value] = $this->options->displayLabel($value, $label, $displayMode);
        }
        return $labels;
    }

    /**
     * @param array $source 查表来源配置。
     * @return array
     */
    public function table(array $source)
    {
        $labels = [];
        foreach ($this->snapshots->items($source) as $item) {
            if (isset($item['children']) && is_array($item['children'])) {
                foreach ($item['children'] as $child) {
                    if (isset($child['value'])) {
                        $labels[(string)$child['value']] = isset($child['label'])
                            ? (string)$child['label']
                            : (string)$child['value'];
                    }
                }
                continue;
            }
            if (isset($item['value'])) {
                $labels[(string)$item['value']] = isset($item['label'])
                    ? (string)$item['label']
                    : (string)$item['value'];
            }
        }
        return $labels;
    }
}
