<?php

namespace Plinth\DeckCore\Core\Report;

/** Legacy CSV serializer retained for compatibility; new UI exports use the Excel runtime. */
class ReportCsvExporter
{
    public static function encode(array $rows, array $columns)
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return "\xEF\xBB\xBF";
        }

        fputcsv($stream, array_map(function ($column) {
            return isset($column['title']) ? (string)$column['title'] : (isset($column['key']) ? (string)$column['key'] : '');
        }, $columns), ',', '"', '\\');

        foreach ($rows as $row) {
            $row = is_array($row) ? $row : [];
            $values = [];
            foreach ($columns as $column) {
                $values[] = self::cellText($row, $column);
            }
            fputcsv($stream, $values, ',', '"', '\\');
        }

        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return "\xEF\xBB\xBF" . ($content === false ? '' : $content);
    }

    public static function fileName($title)
    {
        $title = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '_', (string)$title);
        $title = trim((string)$title, " ._\t\n\r\0\x0B");
        return ($title === '' ? 'flowdesk-report' : $title) . '-' . date('Ymd-His') . '.csv';
    }

    private static function cellText(array $row, array $column)
    {
        $key = isset($column['key']) ? (string)$column['key'] : '';
        $value = isset($row[$key]) ? $row[$key] : '';
        if (isset($column['type']) && $column['type'] === 'multiline') {
            return self::multilineText($value, isset($column['metricLines']) && is_array($column['metricLines']) ? $column['metricLines'] : []);
        }
        // Detail arrays are structured payloads, including objects with a business "text" key.
        // Preserve their JSON structure before the display-label/list flattening used by other cells.
        if (isset($column['type']) && $column['type'] === 'detail' && is_array($value)) {
            return self::safeSpreadsheetText(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        if (is_array($value)) {
            if (isset($value['text'])) {
                return self::safeSpreadsheetText($value['text']);
            }
            return self::safeSpreadsheetText(implode(', ', array_map('strval', $value)));
        }
        if (is_object($value)) {
            return self::safeSpreadsheetText(json_encode($value, JSON_UNESCAPED_UNICODE));
        }
        $text = isset($column['type']) && $column['type'] === 'html'
            ? trim(strip_tags((string)$value))
            : (string)$value;
        return self::safeSpreadsheetText($text);
    }

    private static function multilineText($value, array $labels)
    {
        // Server CSV accepts both legacy key maps and the compact positional arrays
        // produced by ReportEngine; metricLines order defines positional indexes.
        $record = is_array($value) ? $value : [];
        $isPositional = $record === array_values($record);
        if (empty($labels)) {
            $labelSource = $isPositional ? array_values($record) : $record;
            $labels = array_combine(array_keys($labelSource), array_keys($labelSource));
        }
        $position = 0;
        $lines = [];
        foreach ((array)$labels as $key => $label) {
            $lineValue = $isPositional && isset($record[$position])
                ? $record[$position]
                : (isset($record[$key]) ? $record[$key] : '');
            $lines[] = (string)$label . ': ' . (string)$lineValue;
            $position++;
        }
        return self::safeSpreadsheetText(implode("\n", $lines));
    }

    private static function safeSpreadsheetText($value)
    {
        $text = (string)$value;
        $formulaProbe = preg_replace('/^[\x00-\x20\x7F]+/', '', $text);
        if (preg_match('/^[=+@]/', $formulaProbe) || (strpos($formulaProbe, '-') === 0 && !preg_match('/^-\d+(?:\.\d+)?%?$/', $formulaProbe))) {
            return "'" . $text;
        }
        return $text;
    }
}
