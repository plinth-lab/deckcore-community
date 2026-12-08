<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * Convert a compiled form to an editable ordering tree and validate a submitted layout.
 *
 * The supplied form must be the current server-generated form, not a client payload.
 * Duplicate or missing keys make its ordering ambiguous and are rejected. This class
 * neither authorizes callers nor persists data; callers must handle both separately.
 */
class FormLayoutOrder
{
    /**
     * Build the fieldOrder UI value from the complete compiled form.
     *
     * @param array $form Compiled form with uniquely keyed sections and fields.
     * @param string $tableName Display context for the ordering editor.
     * @return array Field ordering tree, including the UI's empty ungrouped area.
     */
    public function tree(array $form, $tableName)
    {
        if (!isset($form['sections']) || !is_array($form['sections'])) {
            throw new \InvalidArgumentException('表单分组数据不正确');
        }
        $sections = [['section_key' => '', 'section_title' => '未分组', 'fields' => []]];
        $sectionKeys = [];
        $fieldKeys = [];
        foreach ($form['sections'] as $section) {
            $key = $this->key($section, 'key');
            if ($key === '' || isset($sectionKeys[$key]) || !isset($section['fields']) || !is_array($section['fields'])) {
                throw new \InvalidArgumentException('表单分组标识缺失或重复');
            }
            $sectionKeys[$key] = true;
            $items = [];
            foreach ($section['fields'] as $field) {
                $fieldKey = $this->key($field, 'key');
                if ($fieldKey === '' || isset($fieldKeys[$fieldKey])) {
                    throw new \InvalidArgumentException('表单字段标识缺失或重复');
                }
                $fieldKeys[$fieldKey] = true;
                $items[] = [
                    'id' => $fieldKey,
                    'field_key' => $fieldKey,
                    'field_label' => isset($field['label']) ? (string)$field['label'] : $fieldKey,
                    'component' => isset($field['type']) ? (string)$field['type'] : '',
                ];
            }
            $sections[] = [
                'section_key' => $key,
                'section_title' => isset($section['title']) ? (string)$section['title'] : $key,
                'fields' => $items,
            ];
        }
        return ['table_name' => (string)$tableName, 'sections' => $sections];
    }

    /**
     * Validate a submitted tree against the current form and return builder layout entries.
     *
     * Each server-declared section and field must appear exactly once; cross-section moves
     * are allowed, but the synthetic ungrouped area must stay empty. A stale or malformed
     * submission raises InvalidArgumentException and must not be persisted.
     *
     * @param array $form Current compiled form.
     * @param array $order Untrusted fieldOrder value.
     * @return array Entries suitable for PageFieldConfigBuilder::formLayout().
     */
    public function layout(array $form, array $order)
    {
        $expected = $this->tree($form, '');
        $sections = [];
        $fields = [];
        foreach ($expected['sections'] as $section) {
            $sections[$section['section_key']] = true;
            foreach ($section['fields'] as $field) {
                $fields[$field['field_key']] = true;
            }
        }
        if (!isset($order['sections']) || !is_array($order['sections'])) {
            throw new \InvalidArgumentException('表单排序数据不正确');
        }
        $layout = [];
        $seenSections = [];
        $seenFields = [];
        foreach ($order['sections'] as $section) {
            $key = $this->key($section, 'section_key');
            if (!is_array($section) || !isset($section['section_key']) || !is_scalar($section['section_key'])
                || !isset($sections[$key]) || isset($seenSections[$key])
                || !isset($section['fields']) || !is_array($section['fields'])) {
                throw new \InvalidArgumentException('表单分组已变更或排序数据不正确');
            }
            $seenSections[$key] = true;
            $orderedFields = [];
            foreach ($section['fields'] as $field) {
                $fieldKey = $this->key($field, 'field_key');
                if ($key === '' || $fieldKey === '' || !isset($fields[$fieldKey]) || isset($seenFields[$fieldKey])) {
                    throw new \InvalidArgumentException('表单字段已变更或排序数据不正确');
                }
                $seenFields[$fieldKey] = true;
                $orderedFields[] = $fieldKey;
            }
            if ($key !== '') {
                $layout[] = ['key' => $key, 'fields' => $orderedFields];
            }
        }
        if (count($seenSections) !== count($sections) || count($seenFields) !== count($fields)) {
            throw new \InvalidArgumentException('表单字段或分组已变更，请重新加载');
        }
        return $layout;
    }

    private function key($row, $name)
    {
        return is_array($row) && isset($row[$name]) && is_scalar($row[$name]) ? (string)$row[$name] : '';
    }
}
