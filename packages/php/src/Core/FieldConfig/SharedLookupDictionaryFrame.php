<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/** Encodes one bounded hierarchy frame without repeating parent option text. */
class SharedLookupDictionaryFrame
{
    /**
     * Encode rows as per-column dictionaries and integer references.
     *
     * Dictionaries are local to the frame, so memory is bounded by the frame
     * size even when the complete authorized source has hundreds of thousands
     * of options. Equal values with different labels remain distinct.
     *
     * @param string[] $columns Ordered hierarchy field keys.
     * @param array $rows Authorized rows containing value/label options.
     * @return array A rows frame in dictionary-v1 transport format.
     */
    public static function encode(array $columns, array $rows)
    {
        $nodes = array_fill(0, count($columns), []);
        $indexes = array_fill(0, count($columns), []);
        $relations = [];
        foreach ($rows as $row) {
            $relation = [];
            foreach ($columns as $index => $column) {
                $option = is_array($row) && isset($row[$column]) && is_array($row[$column])
                    ? $row[$column]
                    : [];
                $value = isset($option['value']) ? (string)$option['value'] : '';
                $label = isset($option['label']) ? (string)$option['label'] : '';
                $key = strlen($value) . ':' . $value . $label;
                if (!isset($indexes[$index][$key])) {
                    $indexes[$index][$key] = count($nodes[$index]);
                    $nodes[$index][] = [$value, $label];
                }
                $relation[] = $indexes[$index][$key];
            }
            $relations[] = $relation;
        }
        return [
            'type' => 'rows',
            'encoding' => 'dictionary-v1',
            'nodes' => $nodes,
            'rows' => $relations,
        ];
    }
}
