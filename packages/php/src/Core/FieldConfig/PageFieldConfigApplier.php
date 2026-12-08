<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Form\Field;

/** Applies operator field metadata to a compiled page without overriding business-owned safety rules. */
class PageFieldConfigApplier
{
    private $scopeKey;
    private $runtime;
    private $options;

    public function __construct($scopeKey, FieldConfigRuntime $runtime, PageFieldConfigBuilder $options)
    {
        $this->scopeKey = (string)$scopeKey;
        $this->runtime = $runtime;
        $this->options = $options->toArray();
    }

    public function apply(array $schema)
    {
        if (!empty($schema['filters']) && is_array($schema['filters'])) {
            $schema['filters'] = $this->applyToFilters($schema['filters']);
        }
        if (!empty($schema['forms']) && is_array($schema['forms'])) {
            $formKeys = $this->targetFormKeys($schema['forms']);
            foreach ($formKeys as $formKey) {
                if (!isset($schema['forms'][$formKey]) || !is_array($schema['forms'][$formKey])) {
                    continue;
                }
                $schema['forms'][$formKey] = $this->applyToForm($schema['forms'][$formKey]);
                if (!empty($this->options['relativeFormFields'][$formKey])) {
                    $schema['forms'][$formKey] = $this->applyRelativeFormFields($schema['forms'][$formKey], $this->options['relativeFormFields'][$formKey]);
                }
                if (!empty($this->options['formLayouts'][$formKey]) && is_array($this->options['formLayouts'][$formKey])) {
                    $schema['forms'][$formKey] = $this->applyFormLayout($schema['forms'][$formKey], $this->options['formLayouts'][$formKey]);
                }
            }
        }

        if (!empty($schema['table']) && is_array($schema['table'])) {
            $schema['table'] = $this->applyToTable($schema['table']);
        }

        return $schema;
    }

    /** 排序后仅移动唯一的代码字段；锚点或字段不明确时保留原顺序。 */
    private function applyRelativeFormFields(array $form, array $rules)
    {
        if (empty($form['sections']) || !is_array($form['sections'])) {
            return $form;
        }
        // 字段跨组时可能留下稀疏下标，array_splice 需要连续的位置索引。
        foreach ($form['sections'] as &$section) {
            if (isset($section['fields']) && is_array($section['fields'])) {
                $section['fields'] = array_values($section['fields']);
            }
        }
        unset($section);
        foreach ($rules as $rule) {
            $locations = [];
            foreach ($form['sections'] as $sectionIndex => $section) {
                foreach (isset($section['fields']) && is_array($section['fields']) ? $section['fields'] : [] as $fieldIndex => $field) {
                    if (is_array($field) && isset($field['key']) && ($field['key'] === $rule['field'] || $field['key'] === $rule['anchor'])) {
                        $locations[$field['key']][] = [$sectionIndex, $fieldIndex];
                    }
                }
            }
            if ($rule['field'] === $rule['anchor'] || count(isset($locations[$rule['field']]) ? $locations[$rule['field']] : []) !== 1
                || count(isset($locations[$rule['anchor']]) ? $locations[$rule['anchor']] : []) !== 1) {
                continue;
            }
            list($fromSection, $fromIndex) = $locations[$rule['field']][0];
            list($toSection, $toIndex) = $locations[$rule['anchor']][0];
            $field = $form['sections'][$fromSection]['fields'][$fromIndex];
            $metadata = isset($field['flowdeskFieldConfig']) && is_array($field['flowdeskFieldConfig']) ? $field['flowdeskFieldConfig'] : [];
            array_splice($form['sections'][$fromSection]['fields'], $fromIndex, 1);
            if ($fromSection === $toSection && $fromIndex < $toIndex) {
                --$toIndex;
            }
            array_splice($form['sections'][$toSection]['fields'], $toIndex + ($rule['after'] ? 1 : 0), 0, [$field]);
        }
        return $form;
    }

    /** 只移动唯一存在的字段；遗漏、过期或重复配置不能丢失表单字段。 */
    private function applyFormLayout(array $form, array $layout)
    {
        if (empty($form['sections']) || !is_array($form['sections'])) {
            return $form;
        }
        $sections = array_values($form['sections']);
        $sectionIndexes = [];
        $fields = [];
        $counts = [];
        foreach ($sections as $index => $section) {
            $key = isset($section['key']) ? (string)$section['key'] : '';
            if ($key !== '' && !isset($sectionIndexes[$key])) {
                $sectionIndexes[$key] = $index;
            }
            foreach (isset($section['fields']) && is_array($section['fields']) ? $section['fields'] : [] as $field) {
                if (!is_array($field) || !isset($field['key']) || (string)$field['key'] === '') {
                    continue;
                }
                $fieldKey = (string)$field['key'];
                $counts[$fieldKey] = isset($counts[$fieldKey]) ? $counts[$fieldKey] + 1 : 1;
                $fields[$fieldKey] = $field;
            }
        }
        $assigned = [];
        $layoutFields = [];
        $orderedSections = [];
        $sectionOrder = [];
        foreach ($layout as $entry) {
            if (!is_array($entry) || !isset($entry['key']) || !is_scalar($entry['key'])) {
                continue;
            }
            $key = (string)$entry['key'];
            if (!isset($sectionIndexes[$key]) || isset($sectionOrder[$key])) {
                continue;
            }
            $sectionOrder[$key] = true;
            $orderedSections[] = $sectionIndexes[$key];
            $orderedFields = isset($entry['fields']) && is_array($entry['fields']) ? $entry['fields'] : [];
            foreach ($orderedFields as $fieldKey) {
                if (!is_scalar($fieldKey)) {
                    continue;
                }
                $fieldKey = (string)$fieldKey;
                if (isset($assigned[$fieldKey]) || !isset($counts[$fieldKey]) || $counts[$fieldKey] !== 1) {
                    continue;
                }
                $assigned[$fieldKey] = $sectionIndexes[$key];
                $layoutFields[$sectionIndexes[$key]][] = $fields[$fieldKey];
            }
        }
        foreach ($sections as $index => &$section) {
            $remaining = [];
            foreach (isset($section['fields']) && is_array($section['fields']) ? $section['fields'] : [] as $field) {
                $fieldKey = is_array($field) && isset($field['key']) ? (string)$field['key'] : '';
                if ($fieldKey === '' || !isset($assigned[$fieldKey])) {
                    $remaining[] = $field;
                }
            }
            $section['fields'] = array_merge(isset($layoutFields[$index]) ? $layoutFields[$index] : [], $remaining);
            if (!in_array($index, $orderedSections, true)) {
                $orderedSections[] = $index;
            }
        }
        unset($section);
        $form['sections'] = array_map(function ($index) use ($sections) { return $sections[$index]; }, $orderedSections);
        return $form;
    }

    private function applyToFilters(array $filters)
    {
        foreach ($filters as $index => $filter) {
            if (!is_array($filter) || empty($filter['key']) || $this->fieldConfigDisabled($filter)) {
                continue;
            }
            $configured = $this->runtime->formFieldForTableField($this->scopeKey, $filter['key']);
            if (!is_array($configured) || !$this->sameComponent($filter, $configured)) {
                continue;
            }
            $options = isset($configured['options']) && is_array($configured['options']) ? $configured['options'] : [];
            $source = isset($options['source']) && is_array($options['source']) ? $options['source'] : [];
            $dynamicOptions = $this->requiresRemoteOptions($filter);
            // 页面代码已经声明的选项是显式覆盖；字段配置只补齐代码未声明的小选项。
            $codeOptionsOwner = isset($filter['options']) && $this->hasCodeOptionPayload($filter['options']);
            if (!$dynamicOptions && !$codeOptionsOwner && !empty($options['items'])) {
                $filter['options'] = ['items' => $options['items']];
            }
            if ($this->isSharedLookupSource($source)) {
                $source['mode'] = 'sharedLookup';
                $source['key'] = (string)$source['shared_source_key'];
                $source['fieldKey'] = (string)$filter['key'];
                $source['chunkSize'] = isset($source['chunk_size']) ? (int)$source['chunk_size'] : 5000;
                $source['lazyRender'] = !empty($source['lazy_render']);
                $source['levels'] = $this->runtime->sharedLookupLevels($this->scopeKey, $source['key']);
                $filter['optionSource'] = $source;
            }
            if (!$codeOptionsOwner
                && (empty($filter['optionsApi']) || $this->isSharedLookupSource($source))
                && ($dynamicOptions || $this->hasTableOptionSource($configured, $dynamicOptions))) {
                $runtimeOptions = $dynamicOptions && !$this->hasTableOptionSource($configured, true);
                $optionsApi = $this->configuredOptionsApi($filter, $configured, $runtimeOptions);
                if ($optionsApi !== '') {
                    $filter['optionsApi'] = $optionsApi;
                    if ($this->isSessionCacheableOption($filter, $configured, $source)) {
                        $filter['optionSessionCache'] = true;
                        $filter['optionIdentity'] = $this->optionIdentity($filter, $configured);
                    }
                }
            }
            foreach (['virtualThreshold', 'optionPinning'] as $key) {
                if (!isset($filter[$key]) && isset($configured[$key])) {
                    $filter[$key] = $configured[$key];
                }
            }
            $filters[$index] = $filter;
        }
        return $filters;
    }

    /** Only generated, independent, single-table snapshots may use browser session caching. */
    private function isSessionCacheableOption(array $field, array $configured, array $source)
    {
        if (array_key_exists('frontendCacheApi', $field) && !$field['frontendCacheApi']) {
            return false;
        }
        $entries = isset($configured['flowdeskFieldConfig']['option_config'])
            ? $configured['flowdeskFieldConfig']['option_config'] : [];
        if (!is_array($entries) || count($entries) !== 1 || !is_array(reset($entries))) {
            return false;
        }
        $entry = reset($entries);
        return isset($entry['type']) && $entry['type'] === 'table'
            && !$this->isSharedLookupSource($source) && empty($field['dependsOn'])
            && empty($field['options']['dependsOn']) && empty($field['options']['remoteOnDependencyChange'])
            && !$this->requiresRemoteOptions($field) && empty($field['remoteOnOpen']);
    }

    /**
     * 相同来源和实际授权范围共享浏览器快照；UI宽度、默认值与API路径不参与来源身份。
     * 缺少宿主权限解析器时保守隔离到接口，禁止仅凭字段同名跨资源共享。
     */
    private function optionIdentity(array $field, array $configured)
    {
        $metadata = isset($configured['flowdeskFieldConfig']) ? $configured['flowdeskFieldConfig'] : [];
        $fieldKey = isset($field['key']) ? (string)$field['key'] : '';
        $scope = isset($this->options['optionScopeResolver']) && is_callable($this->options['optionScopeResolver'])
            ? call_user_func($this->options['optionScopeResolver'], $fieldKey, $metadata)
            : ['isolatedApi' => isset($field['optionsApi']) ? $field['optionsApi'] : '', 'field' => $fieldKey];
        if (!is_array($scope)) {
            $scope = ['isolatedApi' => isset($field['optionsApi']) ? $field['optionsApi'] : '', 'field' => $fieldKey];
        }
        $identity = [
            'sources' => isset($metadata['option_config']) ? $metadata['option_config'] : [],
            'source' => isset($configured['options']['source']) ? $configured['options']['source'] : [],
            'rules' => isset($metadata['option_filter_rules']) ? $metadata['option_filter_rules'] : [],
            'additional' => isset($metadata['additional_fields']) ? $metadata['additional_fields'] : [],
            'scope' => $scope,
            // 相同scope条件在不同字段上的解释可能不同，授权维度必须一致。
            'scopeField' => $scope ? $fieldKey : '',
        ];
        return 'fd-option-v1:' . hash('sha256', json_encode($this->canonicalOptionIdentity($identity)));
    }

    /** 对象键排序使等价配置稳定；数组顺序保留选项排序与组合语义。 */
    private function canonicalOptionIdentity(array $value)
    {
        foreach ($value as $key => $entry) {
            if (in_array($key, ['cache_enabled', 'cache_ttl'], true)) {
                unset($value[$key]);
            } elseif (is_array($entry)) {
                $value[$key] = $this->canonicalOptionIdentity($entry);
            }
        }
        if ($value && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }
        return $value;
    }

    private function isSharedLookupSource(array $source)
    {
        return !empty($source['shared_source_key']) && !empty($source['shared_level']);
    }

    private function applyToTable(array $table)
    {
        if (empty($table['columns']) || !is_array($table['columns'])) {
            return $table;
        }

        foreach ($table['columns'] as $index => $column) {
            if (!is_array($column)) {
                continue;
            }
            $fieldKey = isset($column['key']) ? (string)$column['key'] : '';
            if ($fieldKey === '' || $fieldKey === '_actions' || $this->fieldConfigDisabled($column)) {
                continue;
            }

            $configured = $this->runtime->formFieldForTableField($this->scopeKey, $fieldKey);
            if (!is_array($configured)) {
                continue;
            }

            $table['columns'][$index] = $this->mergeConfiguredColumn($column, $configured);
        }

        return $table;
    }

    private function applyToForm(array $form)
    {
        if (empty($form['sections']) || !is_array($form['sections'])) {
            return $form;
        }

        $present = [];
        $relocated = [];
        foreach ($form['sections'] as $sectionIndex => $section) {
            $fields = isset($section['fields']) && is_array($section['fields']) ? $section['fields'] : [];
            foreach ($fields as $fieldIndex => $field) {
                if (!is_array($field)) {
                    continue;
                }
                $fieldKey = isset($field['key']) ? (string)$field['key'] : '';
                if ($fieldKey === '') {
                    continue;
                }

                $configured = $this->fieldConfigDisabled($field)
                    ? null
                    : $this->runtime->formFieldForTableField($this->scopeKey, $fieldKey);
                if (is_array($configured)) {
                    if ($this->sameComponent($field, $configured)) {
                        $field = $this->mergeConfiguredField($field, $configured);
                        $field = $this->applyDefaultFieldWidth($field);
                    } elseif (!empty($this->options['sortConfiguredFields'])) {
                        // 布局与控件类型无关；类型不匹配时不能带入选项或业务规则。
                        $layout = isset($configured['flowdeskFieldConfig']) && is_array($configured['flowdeskFieldConfig'])
                            ? array_intersect_key($configured['flowdeskFieldConfig'], array_flip(['table_name', 'section_key', 'section_title', 'sort_order']))
                            : [];
                        if ($layout) {
                            $existing = isset($field['flowdeskFieldConfig']) && is_array($field['flowdeskFieldConfig'])
                                ? $field['flowdeskFieldConfig'] : [];
                            $field['flowdeskFieldConfig'] = array_merge($existing, $layout);
                        }
                    }
                    if (($this->sameComponent($field, $configured) || !empty($this->options['sortConfiguredFields']))
                        && $this->injectConfiguredFields() && $this->shouldRelocateField($section, $field)) {
                        unset($form['sections'][$sectionIndex]['fields'][$fieldIndex]);
                        $relocated[$fieldKey] = $field;
                        $present[$fieldKey] = true;
                        continue;
                    }
                }
                $field = $this->applyDetailVisibility($fieldKey, $field);
                $form['sections'][$sectionIndex]['fields'][$fieldIndex] = $this->applyFieldEnhancer($field);
                $present[$fieldKey] = true;
            }
        }

        if (!$this->injectConfiguredFields()) {
            $form['sections'] = $this->sortConfiguredFormFields($form['sections']);
            $form['sections'] = $this->removeEmptySections($form['sections']);
            return $form;
        }

        $pendingFields = $this->runtime->formFieldsForTable($this->scopeKey);
        $pendingOrder = [];
        $orderIndex = 0;
        foreach (array_keys($pendingFields) as $pendingKey) {
            $pendingOrder[$pendingKey] = $orderIndex++;
        }
        foreach ($relocated as $fieldKey => $field) {
            $pendingFields[$fieldKey] = $field;
            if (!isset($pendingOrder[$fieldKey])) {
                $pendingOrder[$fieldKey] = $orderIndex++;
            }
        }
        uksort($pendingFields, function ($leftKey, $rightKey) use ($pendingFields, $pendingOrder) {
            $left = $pendingFields[$leftKey];
            $right = $pendingFields[$rightKey];
            $leftSort = $this->fieldSortOrder($left);
            $rightSort = $this->fieldSortOrder($right);
            if ($leftSort !== $rightSort) {
                return $leftSort - $rightSort;
            }
            return $pendingOrder[$leftKey] - $pendingOrder[$rightKey];
        });

        foreach ($pendingFields as $fieldKey => $field) {
            if (isset($present[$fieldKey])) {
                if (!isset($relocated[$fieldKey])) {
                    continue;
                }
            }

            if (isset($relocated[$fieldKey])) {
                unset($relocated[$fieldKey]);
            } elseif (isset($present[$fieldKey])) {
                continue;
            }

            $sectionIndex = $this->ensureSectionForField($form['sections'], $field);
            if ($sectionIndex === null) {
                continue;
            }

            if (!isset($form['sections'][$sectionIndex]['fields']) || !is_array($form['sections'][$sectionIndex]['fields'])) {
                $form['sections'][$sectionIndex]['fields'] = [];
            }
            $field = $this->applyDetailVisibility($fieldKey, $field);
            $form['sections'][$sectionIndex]['fields'][] = $this->applyDefaultFieldWidth($this->applyFieldEnhancer($field));
            $present[$fieldKey] = true;
        }

        $form['sections'] = $this->sortConfiguredFormFields($form['sections']);
        $form['sections'] = $this->removeEmptySections($form['sections']);
        return $form;
    }

    private function sortConfiguredFormFields(array $sections)
    {
        if (empty($this->options['sortConfiguredFields'])) {
            return $sections;
        }
        foreach ($sections as &$section) {
            if (empty($section['fields']) || !is_array($section['fields'])) {
                continue;
            }
            $ordered = [];
            foreach ($section['fields'] as $index => $field) {
                if (is_array($field) && isset($field['flowdeskFieldConfig']['sort_order'])) {
                    $ordered[] = ['index' => $index, 'field' => $field];
                }
            }
            usort($ordered, function ($left, $right) {
                $comparison = $this->fieldSortOrder($left['field']) <=> $this->fieldSortOrder($right['field']);
                return $comparison !== 0 ? $comparison : $left['index'] <=> $right['index'];
            });
            $next = 0;
            foreach ($section['fields'] as $index => $field) {
                if (is_array($field) && isset($field['flowdeskFieldConfig']['sort_order'])) {
                    $section['fields'][$index] = $ordered[$next++]['field'];
                }
            }
        }
        unset($section);
        return $sections;
    }

    /** Business modules enhance declared fields unless extra configured fields are explicitly enabled. */
    private function injectConfiguredFields()
    {
        return !array_key_exists('injectConfiguredFields', $this->options)
            || (bool)$this->options['injectConfiguredFields'];
    }

    private function fieldConfigDisabled(array $item)
    {
        if (isset($item['fieldConfig']) && $item['fieldConfig'] === false) {
            return true;
        }
        $key = isset($item['key']) ? (string)$item['key'] : '';
        $disabledFields = empty($this->options['disabledFieldConfig']) || !is_array($this->options['disabledFieldConfig'])
            ? []
            : $this->options['disabledFieldConfig'];
        return $key !== '' && in_array($key, $disabledFields, true);
    }

    /** 表单/搜索组件必须与字段配置声明同一控件类型；multiSelect 只是 select 的多选形态。 */
    private function sameComponent(array $item, array $configured)
    {
        $left = $this->componentFamily(isset($item['type']) ? (string)$item['type'] : '');
        $right = $this->componentFamily(isset($configured['type']) ? (string)$configured['type'] : '');
        return $left !== '' && $right !== '' && $left === $right;
    }

    private function componentFamily($type)
    {
        $type = (string)$type;
        if (in_array($type, ['select', 'multiSelect', 'treeSelect'], true)) {
            return 'select';
        }
        if ($type === 'readonlyText') {
            return 'text';
        }
        return $type;
    }

    /** 详情页沿用编辑表单字段声明，但由页面规则排除敏感或仅编辑态字段。 */
    private function applyDetailVisibility($fieldKey, array $field)
    {
        $detailFields = isset($this->options['detailFields']) && is_array($this->options['detailFields'])
            ? array_map('strval', $this->options['detailFields'])
            : null;
        if ($detailFields !== null && !in_array((string)$fieldKey, $detailFields, true)) {
            $field['detailVisible'] = false;
        }
        $excluded = isset($this->options['detailExcludeFields']) && is_array($this->options['detailExcludeFields'])
            ? $this->options['detailExcludeFields']
            : [];
        if (in_array((string)$fieldKey, array_map('strval', $excluded), true)) {
            $field['detailVisible'] = false;
        }
        return $field;
    }

    private function mergeConfiguredField(array $field, array $configured)
    {
        $baseFieldConfig = isset($field['flowdeskFieldConfig']) && is_array($field['flowdeskFieldConfig'])
            ? $field['flowdeskFieldConfig']
            : [];
        $baseOptions = isset($field['options']) && is_array($field['options']) ? $field['options'] : [];
        $dynamicOptions = $this->requiresRemoteOptions($field);
        $codeOptionsApi = !empty($field['optionsApi']) || !empty($baseOptions['api']);
        $optionsLocked = isset($field['options']['locked']) && !empty($field['options']['locked']);
        // 显式业务 API 与内联选项都可能包含专用资格筛选，不能改成同名通用来源。
        // 未声明来源的字段仍由选择器配置提供选项和缓存身份。
        $codeOptionsOwner = $codeOptionsApi || $this->hasCodeOptionPayload($baseOptions);
        $baseValidation = isset($field['validation']) && is_array($field['validation']) ? $field['validation'] : [];
        $excludedKeys = [
            'key' => true,
            // 组件配置优先：label/type/宽度/默认值等已声明属性不会被字段配置覆盖。
            'type' => true,
            'label' => true,
            'fieldConfig' => true,
            // 元数据表单字段的 350 只是无代码声明时的兜底，不能让配置默认值
            // 覆盖业务控制器为 notify_url、商品行等有意声明的宽度。
            'width' => true,
            'flowdeskFieldConfig' => true,
            'options' => true,
            'optionsApi' => true,
            'validation' => true,
        ];

        foreach ($configured as $key => $value) {
            if (isset($excludedKeys[$key]) || array_key_exists($key, $field)) {
                continue;
            }
            $field[$key] = $value;
        }

        if (isset($configured['flowdeskFieldConfig'])) {
            $field['flowdeskFieldConfig'] = array_merge($configured['flowdeskFieldConfig'], $baseFieldConfig);
        }
        if (isset($configured['options']) && !$optionsLocked && !$codeOptionsOwner) {
            $configuredOptions = $configured['options'];
            if ($dynamicOptions && $this->hasResolvedStaticOptions($configured)) {
                unset($configuredOptions['items'], $configuredOptions['source']);
            }
            $field['options'] = $this->mergeOptions($baseOptions, $configuredOptions);
        }
        if (isset($configured['optionsApi']) && !$optionsLocked && !$codeOptionsOwner) {
            $field['optionsApi'] = $configured['optionsApi'];
        } elseif (!$optionsLocked && !$codeOptionsOwner
            && ($dynamicOptions || $this->hasTableOptionSource($configured, $dynamicOptions))) {
            $runtimeOptions = $dynamicOptions && !$this->hasTableOptionSource($configured, true);
            $optionsApi = $this->configuredOptionsApi($field, $configured, $runtimeOptions);
            if ($optionsApi !== '') {
                $field['optionsApi'] = $optionsApi;
                if (!isset($field['options']) || !is_array($field['options'])) {
                    $field['options'] = [];
                }
                $field['options']['api'] = $optionsApi;
                $source = isset($configured['options']['source']) && is_array($configured['options']['source'])
                    ? $configured['options']['source'] : [];
                if (!$codeOptionsApi && $this->isSessionCacheableOption($field, $configured, $source)) {
                    $field['optionSessionCache'] = true;
                    $field['optionIdentity'] = $this->optionIdentity($field, $configured);
                }
            }
        }
        if (isset($configured['validation'])) {
            $field['validation'] = $this->mergeValidation($baseValidation, $configured['validation']);
        }

        return $field;
    }

    private function mergeConfiguredColumn(array $column, array $configured)
    {
        // 业务接口可能包含专属权限和资格筛选；通用字段选项及其缓存策略不能覆盖它。
        if (!empty($column['optionsApi'])) {
            return $column;
        }

        $options = isset($configured['options']) && is_array($configured['options']) ? $configured['options'] : [];
        $source = isset($options['source']) && is_array($options['source']) ? $options['source'] : [];
        $sharedLookup = $this->isSharedLookupSource($source);
        $hasOptions = !empty($options['items'])
            || (!$sharedLookup && $this->hasTableOptionSource($configured))
            || !empty($configured['optionsApi']);
        if (!$hasOptions) {
            return $column;
        }

        if (!isset($column['display']) || !is_array($column['display'])) {
            $column['display'] = [];
        }

        if (!empty($options['items']) && !isset($column['options'])) {
            $column['options'] = ['items' => $options['items']];
        }

        if (!empty($column['options'])) {
            return $column;
        }

        if (!empty($configured['optionsApi'])) {
            $column['optionsApi'] = $configured['optionsApi'];
        } elseif ($this->hasTableOptionSource($configured) && empty($column['optionsApi'])) {
            $optionsApi = $this->configuredOptionsApi($column, $configured);
            if ($optionsApi !== '') {
                $column['optionsApi'] = $optionsApi;
            }
        }
        if ($this->isSessionCacheableOption($column, $configured, $source)) {
            $column['optionSessionCache'] = true;
            $column['optionIdentity'] = $this->optionIdentity($column, $configured);
        }

        return $column;
    }

    private function mergeOptions(array $base, array $configured)
    {
        $options = $configured;
        foreach (['dependsOn', 'remoteOnDependencyChange', 'locked'] as $key) {
            if (!isset($options[$key]) && isset($base[$key])) {
                $options[$key] = $base[$key];
            }
        }
        return $options;
    }

    private function applyFieldEnhancer(array $field)
    {
        $field = $this->applySharedFieldOptions($field);
        $fieldKey = isset($field['key']) ? (string)$field['key'] : '';
        if ($fieldKey === '' || empty($this->options['enhanceFields']) || !is_array($this->options['enhanceFields'])) {
            return $field;
        }
        if (empty($this->options['enhanceFields'][$fieldKey]) || !is_callable($this->options['enhanceFields'][$fieldKey])) {
            return $field;
        }

        $builder = Field::fromArray($field);
        call_user_func($this->options['enhanceFields'][$fieldKey], $builder);
        return $builder->toArray();
    }

    /** Apply page-wide component endpoints without repeating one closure per configured field. */
    private function applySharedFieldOptions(array $field)
    {
        $type = isset($field['type']) ? (string)$field['type'] : '';
        $uploadApi = isset($this->options['uploadApi']) ? trim((string)$this->options['uploadApi']) : '';
        if ($uploadApi !== '' && in_array($type, ['upload', 'imageUpload'], true)) {
            $field['uploadApi'] = $uploadApi;
        }
        return $field;
    }

    private function applyDefaultFieldWidth(array $field)
    {
        $currentWidth = isset($field['width']) ? (int)$field['width'] : 0;
        $defaultWidth = isset($this->options['defaultWidth']) ? (int)$this->options['defaultWidth'] : 0;
        if ($currentWidth <= 0 && $defaultWidth > 0) {
            $field['width'] = $defaultWidth;
        }
        return $field;
    }

    private function mergeValidation(array $base, array $configured)
    {
        $baseHasRequired = !empty($base['required'])
            || isset($base['requiredWhen'])
            || (isset($base['requiredRules']) && is_array($base['requiredRules']) && $base['requiredRules']);
        foreach ($configured as $key => $value) {
            if ($baseHasRequired && in_array($key, ['required', 'requiredMessage', 'requiredWhen', 'requiredRules'], true)) {
                continue;
            }
            $base[$key] = $value;
        }

        return $base;
    }

    private function shouldRelocateField(array $section, array $field)
    {
        $targetKey = $this->fieldSectionKey($field);
        if ($targetKey === '') {
            return false;
        }
        $currentKey = isset($section['key']) ? (string)$section['key'] : '';
        return $currentKey !== '' && $currentKey !== $targetKey;
    }

    /** Only real option payloads override config; dependency metadata should still merge. */
    private function hasCodeOptionPayload($options)
    {
        return is_array($options) && (!empty($options['items']) || !empty($options['source']));
    }

    private function hasTableOptionSource(array $configured, $allowResolvedStatic = false)
    {
        if ($this->hasResolvedStaticOptions($configured) && !$allowResolvedStatic) {
            return false;
        }
        if (empty($configured['flowdeskFieldConfig']['option_config']) || !is_array($configured['flowdeskFieldConfig']['option_config'])) {
            return false;
        }
        foreach ($configured['flowdeskFieldConfig']['option_config'] as $option) {
            // 查表和 AUC 都必须走统一 options API，避免完整快照撑爆页面 schema。
            if (is_array($option) && isset($option['type']) && in_array($option['type'], ['table', 'auc'], true)) {
                return true;
            }
        }
        return false;
    }

    private function hasResolvedStaticOptions(array $configured)
    {
        return !empty($configured['flowdeskFieldConfig']['option_resolved_static']);
    }

    /** Dependency-driven controls must query the exhaustive snapshot for the current dependency values. */
    private function requiresRemoteOptions(array $field)
    {
        $options = isset($field['options']) && is_array($field['options']) ? $field['options'] : [];
        $remote = isset($field['remoteOnDependencyChange'])
            ? $field['remoteOnDependencyChange']
            : (isset($options['remoteOnDependencyChange']) ? $options['remoteOnDependencyChange'] : false);
        return (bool)$remote && !empty($this->remoteOptionDependencyKeys($field));
    }

    private function remoteOptionDependencyKeys(array $field)
    {
        $options = isset($field['options']) && is_array($field['options']) ? $field['options'] : [];
        $dependsOn = isset($field['dependsOn']) ? $field['dependsOn'] : (isset($options['dependsOn']) ? $options['dependsOn'] : []);
        if (!is_array($dependsOn)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('strval', $dependsOn), 'strlen')));
    }

    private function configuredOptionsApi(array $field, array $configured, $runtime = false)
    {
        $base = isset($this->options['optionsApi']) ? (string)$this->options['optionsApi'] : '';
        $fieldKey = isset($field['key']) ? (string)$field['key'] : '';
        if ($fieldKey === '' && !empty($configured['key'])) {
            $fieldKey = (string)$configured['key'];
        }
        if ($base === '' || $fieldKey === '') {
            return '';
        }

        $separator = strpos($base, '?') === false ? '?' : '&';
        return $base . $separator . 'field_code=' . rawurlencode($fieldKey) . '&scope_key=' . rawurlencode($this->scopeKey)
            . ($runtime ? '&runtime=1' : '');
    }

    private function ensureSectionForField(array &$sections, array $field)
    {
        $sectionKey = $this->fieldSectionKey($field);
        if ($sectionKey !== '') {
            $index = $this->sectionIndexByKey($sections, $sectionKey);
            if ($index !== null) {
                return $index;
            }
            return $this->insertConfiguredSection(
                $sections,
                $sectionKey,
                $this->fieldSectionTitle($field),
                $this->fieldSortOrder($field)
            );
        }

        $defaultSection = isset($this->options['defaultSection']) ? (string)$this->options['defaultSection'] : '';
        if ($defaultSection !== '') {
            $index = $this->sectionIndexByKey($sections, $defaultSection);
            if ($index !== null) {
                return $index;
            }
        }

        return empty($sections) ? null : 0;
    }

    private function insertConfiguredSection(array &$sections, $sectionKey, $sectionTitle, $sectionSort = null)
    {
        $section = [
            'key' => (string)$sectionKey,
            'title' => $sectionTitle !== '' ? (string)$sectionTitle : (string)$sectionKey,
            'fields' => [],
        ];

        $defaultSection = isset($this->options['defaultSection']) ? (string)$this->options['defaultSection'] : '';
        $defaultIndex = $defaultSection !== '' ? $this->sectionIndexByKey($sections, $defaultSection) : null;
        if ($defaultIndex === null) {
            $sections[] = $section;
            return count($sections) - 1;
        }

        /*
         * 动态分组的先后由字段配置中的 sort_order 决定，而不是由首次遇到
         * 某个字段的顺序决定。表单初始字段和注入字段来自不同来源，按首次
         * 遍历插入会把“平台配置”放到“应用配置”前面，造成旧后台同一表单
         * 的分组顺序漂移。新分组尚无字段时只负责占位，后续字段追加到该组。
         */
        $sectionSort = $sectionSort === null ? PHP_INT_MAX : (int)$sectionSort;
        $offset = $defaultIndex + 1;
        while (isset($sections[$offset]) && $this->isConfiguredSection($sections[$offset])) {
            $existingSort = $this->sectionSortOrder($sections[$offset]);
            if ($sectionSort < $existingSort) {
                break;
            }
            $offset++;
        }
        array_splice($sections, $offset, 0, [$section]);
        return $offset;
    }

    private function sectionSortOrder(array $section)
    {
        $sort = null;
        $fields = isset($section['fields']) && is_array($section['fields']) ? $section['fields'] : [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $fieldSort = $this->fieldSortOrder($field);
            if ($sort === null || $fieldSort < $sort) {
                $sort = $fieldSort;
            }
        }
        return $sort === null ? PHP_INT_MAX : $sort;
    }

    private function isConfiguredSection(array $section)
    {
        $key = isset($section['key']) ? (string)$section['key'] : '';
        $defaultSection = isset($this->options['defaultSection']) ? (string)$this->options['defaultSection'] : '';
        return $key !== '' && $key !== $defaultSection && $key !== 'dynamicConfig';
    }

    private function fieldSectionKey(array $field)
    {
        if (!empty($field['flowdeskFieldConfig']['section_key'])) {
            return (string)$field['flowdeskFieldConfig']['section_key'];
        }
        if (!empty($field['section_key'])) {
            return (string)$field['section_key'];
        }
        return '';
    }

    private function fieldSectionTitle(array $field)
    {
        if (!empty($field['flowdeskFieldConfig']['section_title'])) {
            return (string)$field['flowdeskFieldConfig']['section_title'];
        }
        if (!empty($field['section_title'])) {
            return (string)$field['section_title'];
        }
        return '';
    }

    private function fieldSortOrder(array $field)
    {
        if (isset($field['flowdeskFieldConfig']['sort_order'])) {
            return (int)$field['flowdeskFieldConfig']['sort_order'];
        }
        if (isset($field['sort_order'])) {
            return (int)$field['sort_order'];
        }
        return 0;
    }

    private function sectionIndexByKey(array $sections, $key)
    {
        foreach ($sections as $index => $section) {
            if (isset($section['key']) && (string)$section['key'] === (string)$key) {
                return $index;
            }
        }

        return null;
    }

    private function removeEmptySections(array $sections)
    {
        $next = [];
        foreach ($sections as $section) {
            $fields = isset($section['fields']) && is_array($section['fields']) ? $section['fields'] : [];
            if (empty($fields)) {
                continue;
            }
            $section['fields'] = array_values($fields);
            $next[] = $section;
        }

        return $next;
    }

    private function targetFormKeys(array $forms)
    {
        if (isset($this->options['form'])) {
            if (is_array($this->options['form'])) {
                return array_values(array_filter(array_map('strval', $this->options['form']), 'strlen'));
            }
            $form = (string)$this->options['form'];
            return $form === '' ? array_keys($forms) : [$form];
        }

        return array_keys($forms);
    }
}
