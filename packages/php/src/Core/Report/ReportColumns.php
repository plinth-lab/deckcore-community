<?php

namespace Plinth\DeckCore\Core\Report;

/** Resolves visible/exportable report columns while preserving declared order. */
class ReportColumns
{
    /**
     * Build columns in plan order; width overrides apply to dimensions only.
     *
     * @param array $plan Report plan containing headers.
     * @param array $dimensionWidths Dimension key to positive integer pixel width.
     * @return array Column metadata for display and export.
     */
    public static function fromPlan(array $plan, array $dimensionWidths = [])
    {
        $columns = [];
        foreach ($plan['headers'] as $key => $header) {
            if (isset($header['type']) && $header['type'] === 'multiline') {
                $column = [
                    'key' => (string)$key,
                    'title' => isset($header['title']) ? (string)$header['title'] : (string)$key,
                    'type' => 'multiline',
                    'reportRole' => 'metric',
                    'metricLines' => isset($header['lines']) && is_array($header['lines']) ? $header['lines'] : [],
                    'sort' => ['empty' => 'last', 'multiLine' => 'firstLine'],
                ];
                if (isset($header['help']) && $header['help'] !== '') {
                    $column['help'] = (string)$header['help'];
                }
                $columns[] = $column;
                continue;
            }
            $type = isset($header['type']) ? (string)$header['type'] : '';
            $column = [
                'key' => (string)$key,
                'title' => isset($header['title']) ? (string)$header['title'] : (string)$key,
                'type' => 'text',
                'reportRole' => $type === 'dimension' ? 'dimension' : 'metric',
                'sort' => ['empty' => 'last', 'multiLine' => 'plainText'],
            ];
            // Only business overrides are fixed widths; generated metrics use the runtime's
            // content measurement so long titles and values remain readable.
            if ($type === 'dimension' && isset($dimensionWidths[$key])
                && is_int($dimensionWidths[$key]) && $dimensionWidths[$key] > 0) {
                $column['width'] = $dimensionWidths[$key];
            }
            if (isset($header['help']) && $header['help'] !== '') {
                $column['help'] = (string)$header['help'];
            }
            $columns[] = $column;
        }
        return $columns;
    }

}
