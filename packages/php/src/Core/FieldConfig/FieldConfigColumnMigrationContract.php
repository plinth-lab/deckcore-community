<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * Describes the non-destructive bridge between the legacy extension columns and
 * the merged columns planned for the DBA migration.
 *
 * The bridge is deliberately storage-agnostic: it never executes DDL and does
 * not decide when the application may stop writing the legacy columns. During
 * the compatibility window, reads prefer non-empty canonical values and writes
 * can emit both shapes for an atomic backfill or rollback.
 */
class FieldConfigColumnMigrationContract
{
    /**
     * Read merged values from a mixed legacy/canonical row.
     *
     * @param array $row Persisted row in either schema shape.
     * @return array{json_containers: array, group_title: string}
     */
    public function read(array $row)
    {
        $containers = $this->nonEmptyList(
            isset($row['json_containers']) ? $row['json_containers'] : null,
            isset($row['table_name']) ? $row['table_name'] : ''
        );
        if (empty($containers)) {
            $containers = $this->legacyContainers($row);
        }

        $groupTitle = $this->nonEmptyString(isset($row['group_title']) ? $row['group_title'] : '');
        if ($groupTitle === '') {
            $groupTitle = $this->nonEmptyString(isset($row['section_title']) ? $row['section_title'] : '');
        }
        if ($groupTitle === '') {
            $groupTitle = $this->nonEmptyString(isset($row['section_key']) ? $row['section_key'] : '');
        }

        return [
            'json_containers' => $containers,
            'group_title' => $groupTitle,
        ];
    }

    /**
     * Generate the dual-write shape without dropping legacy columns.
     *
     * @param array $data Editor payload using either naming convention.
     * @param string $tableName Used to qualify legacy parent JSON paths.
     * @return array
     */
    public function dualWrite(array $data, $tableName = '')
    {
        $canonical = $this->read($data);
        $containers = $canonical['json_containers'];
        $qualifiedParents = [];
        foreach ($containers as $container) {
            $qualifiedParents[] = $this->qualifyContainer($container, $tableName);
        }

        $data['json_containers'] = $containers;
        $data['group_title'] = $canonical['group_title'];
        $data['parent_json_field'] = implode(',', $qualifiedParents);
        $data['json_field'] = empty($containers) ? 'root' : $this->unqualifyContainer($containers[0], $tableName);
        $data['section_key'] = $canonical['group_title'];
        $data['section_title'] = $canonical['group_title'];
        return $data;
    }

    private function legacyContainers(array $row)
    {
        $containers = [];
        $parent = isset($row['parent_json_field']) ? $row['parent_json_field'] : '';
        foreach ($this->nonEmptyList($parent) as $item) {
            $containers[] = $this->unqualifyContainer($item, isset($row['table_name']) ? $row['table_name'] : '');
        }
        if (empty($containers)) {
            $jsonField = $this->nonEmptyString(isset($row['json_field']) ? $row['json_field'] : '');
            if ($jsonField !== '') {
                $containers[] = $jsonField;
            }
        }
        return array_values(array_unique($containers));
    }

    private function nonEmptyList($value, $tableName = '')
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : preg_split('/[,\n]+/', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $items = [];
        foreach ($value as $item) {
            $item = trim((string)$item);
            if ($item !== '') {
                $items[] = $this->unqualifyContainer($item, $tableName);
            }
        }
        return array_values(array_unique($items));
    }

    private function nonEmptyString($value)
    {
        if (is_array($value)) {
            return '';
        }
        return trim((string)$value);
    }

    private function qualifyContainer($container, $tableName)
    {
        $container = trim((string)$container);
        $tableName = trim((string)$tableName);
        if ($container === '' || $tableName === '' || strpos($container, '.') !== false) {
            return $container;
        }
        return $tableName . '.' . $container;
    }

    private function unqualifyContainer($container, $tableName)
    {
        $container = trim((string)$container);
        $prefix = trim((string)$tableName) . '.';
        if ($prefix !== '.' && strpos($container, $prefix) === 0) {
            return substr($container, strlen($prefix));
        }
        $parts = explode('.', $container);
        return (string)end($parts);
    }
}
