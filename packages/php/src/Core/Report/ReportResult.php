<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Support\DataValue;

/** Normalizes report rows, totals and metadata before transport or export. */
class ReportResult
{
    public static function withRowIds(array $rows)
    {
        $result = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!isset($row['__fd_report_row_id'])) {
                $row['__fd_report_row_id'] = 'row-' . $index;
            }
            $result[] = $row;
        }
        return $result;
    }

    public static function summaryRow(array $sum, array $columns)
    {
        if (empty($sum)) {
            return [];
        }
        $sum['__fd_report_row_id'] = '__sum';
        if (!empty($columns[0]['key'])) {
            $sum[$columns[0]['key']] = '总计';
        }
        return $sum;
    }

    public static function paginate(array $rows, array $params, array $summary = [])
    {
        $page = max(1, (int)DataValue::value($params, 'page', 1));
        $pageSize = max(1, (int)DataValue::value($params, 'pageSize', DataValue::value($params, 'limit', 50)));
        $total = count($rows);
        $offset = ($page - 1) * $pageSize;
        $pageRows = array_slice($rows, $offset, $pageSize);
        if (!empty($summary)) {
            array_unshift($pageRows, $summary);
        }
        return [
            'rows' => $pageRows,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'total' => $total,
            ],
        ];
    }

    public static function all(array $rows, array $summary = [])
    {
        $resultRows = array_values($rows);
        if (!empty($summary)) {
            array_unshift($resultRows, $summary);
        }
        return [
            'rows' => $resultRows,
            'pagination' => [
                'page' => 1,
                'pageSize' => count($rows),
                'total' => count($rows),
            ],
        ];
    }
}
