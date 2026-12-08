<?php

namespace Plinth\DeckCore\Core\Report;

/**
 * Builds a small dependency-free XLSX workbook for DeckCore reports.
 *
 * The exporter accepts the same column/row contract as ReportCsvExporter, so
 * report models only describe business columns once. Values are emitted as
 * typed Excel cells where the schema permits it and otherwise as safe text.
 */
class ReportExcelExporter
{
    /**
     * @param array $rows Report rows.
     * @param array $columns Export columns with key/title/type/export metadata.
     * @return string XLSX binary content.
     */
    public static function encode(array $rows, array $columns)
    {
        $sheetXml = self::sheetXml($rows, $columns);
        $tempFile = tempnam(sys_get_temp_dir(), 'flowdesk-report-xlsx-');
        if ($tempFile === false) {
            return '';
        }

        $zip = new \ZipArchive();
        if ($zip->open($tempFile, \ZipArchive::OVERWRITE) !== true) {
            @unlink($tempFile);
            return '';
        }
        $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
        $zip->addFromString('_rels/.rels', self::rootRelsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml());
        $zip->addFromString('xl/styles.xml', self::stylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();

        $content = file_get_contents($tempFile);
        @unlink($tempFile);
        return $content === false ? '' : $content;
    }

    /** @param mixed $title @return string */
    public static function fileName($title)
    {
        $title = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '_', (string)$title);
        $title = trim((string)$title, " ._\t\n\r\0\x0B");
        return ($title === '' ? 'flowdesk-report' : $title) . '-' . date('Ymd-His') . '.xlsx';
    }

    private static function sheetXml(array $rows, array $columns)
    {
        $table = [array_map(function ($column) {
            return isset($column['title']) ? (string)$column['title'] : (isset($column['key']) ? (string)$column['key'] : '');
        }, $columns)];
        foreach ($rows as $row) {
            $line = [];
            $row = is_array($row) ? $row : [];
            foreach ($columns as $column) {
                $line[] = self::cellValue($row, $column);
            }
            $table[] = $line;
        }

        $sheetRows = [];
        foreach ($table as $rowIndex => $row) {
            $cells = [];
            foreach ($row as $columnIndex => $value) {
                $column = isset($columns[$columnIndex]) ? $columns[$columnIndex] : [];
                $format = $rowIndex === 0 ? 'text' : self::columnFormat($column);
                $cellRef = self::columnName($columnIndex + 1) . ($rowIndex + 1);
                $cells[] = self::cellXml($cellRef, $value, $format);
            }
            $sheetRows[] = '<row r="' . ($rowIndex + 1) . '">' . implode('', $cells) . '</row>';
        }

        $columnCount = max(1, count($columns));
        $dimension = 'A1:' . self::columnName($columnCount) . max(1, count($table));
        $widths = [];
        foreach ($columns as $index => $column) {
            $maxLength = 0;
            foreach ($table as $row) {
                $value = isset($row[$index]) ? (string)$row[$index] : '';
                $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
                $maxLength = max($maxLength, $length);
            }
            $title = isset($column['title']) ? (string)$column['title'] : '';
            $titleLength = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
            $width = min(60, max(10, (int)ceil(max($titleLength, $maxLength) * 1.1 + 2)));
            $widths[] = '<col min="' . ($index + 1) . '" max="' . ($index + 1) . '" width="' . $width . '" customWidth="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="' . $dimension . '"/><sheetViews><sheetView workbookViewId="0"/></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/><cols>' . implode('', $widths) . '</cols>'
            . '<sheetData>' . implode('', $sheetRows) . '</sheetData></worksheet>';
    }

    private static function cellValue(array $row, array $column)
    {
        $key = isset($column['key']) ? (string)$column['key'] : '';
        $value = array_key_exists($key, $row) ? $row[$key] : '';
        if (isset($column['type']) && $column['type'] === 'multiline') {
            return self::multilineText($value, isset($column['metricLines']) && is_array($column['metricLines']) ? $column['metricLines'] : []);
        }
        // Detail arrays are structured payloads, including objects with a business "text" key.
        // Preserve their JSON structure before the display-label/list flattening used by other cells.
        if (isset($column['type']) && $column['type'] === 'detail' && is_array($value)) {
            return self::safeSpreadsheetText(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        if (is_array($value)) {
            $value = isset($value['text']) ? $value['text'] : implode(', ', array_map('strval', $value));
        } elseif (is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (isset($column['type']) && $column['type'] === 'html') {
            $value = trim(strip_tags((string)$value));
        }
        return self::safeSpreadsheetText($value);
    }

    private static function multilineText($value, array $labels)
    {
        $record = is_array($value) ? $value : [];
        $isPositional = $record === array_values($record);
        if (empty($labels)) {
            $source = $isPositional ? array_values($record) : $record;
            $labels = array_combine(array_keys($source), array_keys($source));
        }
        $position = 0;
        $lines = [];
        foreach ($labels as $key => $label) {
            $lineValue = $isPositional && array_key_exists($position, $record)
                ? $record[$position]
                : (array_key_exists($key, $record) ? $record[$key] : '');
            $lines[] = (string)$label . ': ' . (string)$lineValue;
            $position++;
        }
        return self::safeSpreadsheetText(implode("\n", $lines));
    }

    private static function columnFormat(array $column)
    {
        return ReportExportColumns::format($column, isset($column['type']) ? $column['type'] : '');
    }

    private static function cellXml($cellRef, $value, $format)
    {
        if (in_array($format, ['number', 'money'], true) && is_numeric($value)) {
            // Excel only preserves 15 significant digits in numeric cells. Keep
            // long integer identifiers as text so the downloaded value remains
            // exact and is not rendered in scientific notation.
            if (self::isLongInteger($value)) {
                return '<c r="' . $cellRef . '" s="1" t="inlineStr"><is><t xml:space="preserve">'
                    . self::xmlText(self::cellText($value)) . '</t></is></c>';
            }
            $style = $format === 'money' ? ' s="2"' : '';
            return '<c r="' . $cellRef . '"' . $style . '><v>' . self::xmlText(trim((string)$value)) . '</v></c>';
        }
        if ($format === 'dateTime') {
            $serial = self::dateSerial($value);
            if ($serial !== null) {
                return '<c r="' . $cellRef . '" s="3"><v>' . $serial . '</v></c>';
            }
        }
        return '<c r="' . $cellRef . '" s="1" t="inlineStr"><is><t xml:space="preserve">'
            . self::xmlText(self::cellText($value)) . '</t></is></c>';
    }

    private static function cellText($value)
    {
        $text = (string)$value;
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > 32767 ? mb_substr($text, 0, 32750, 'UTF-8') . "\n[truncated]" : $text;
        }
        return strlen($text) > 32767 ? substr($text, 0, 32750) . "\n[truncated]" : $text;
    }

    private static function safeSpreadsheetText($value)
    {
        $text = (string)$value;
        $probe = preg_replace('/^[\x00-\x20\x7F]+/', '', $text);
        // A lone dash is the business empty-value marker, not a formula. Keep
        // it readable while retaining escaping for other minus-prefixed text.
        if (preg_match('/^[=+@]/', $probe) || ($probe !== '-' && strpos($probe, '-') === 0 && !preg_match('/^-\d+(?:\.\d+)?%?$/', $probe))) {
            return "'" . $text;
        }
        return $text;
    }

    private static function isLongInteger($value)
    {
        $text = trim((string)$value);
        return preg_match('/^-?\d{11,}$/D', $text) === 1;
    }

    private static function dateSerial($value)
    {
        $text = trim((string)$value);
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $text, new \DateTimeZone('UTC'));
            $errors = \DateTime::getLastErrors();
            if ($date && (!is_array($errors) || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && $date->format($format) === $text) {
                return rtrim(rtrim(number_format($date->getTimestamp() / 86400 + 25569, 10, '.', ''), '0'), '.');
            }
        }
        return null;
    }

    private static function columnName($index)
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)) . $name;
            $index = (int)floor($index / 26);
        }
        return $name;
    }

    private static function xmlText($text)
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$text);
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function contentTypesXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>';
    }

    private static function rootRelsXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    }

    private static function workbookXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="报表" sheetId="1" r:id="rId1"/></sheets></workbook>';
    }

    private static function workbookRelsXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    }

    private static function stylesXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="0.0000"/><numFmt numFmtId="165" formatCode="yyyy-mm-dd hh:mm:ss"/></numFmts><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts><fills count="1"><fill><patternFill patternType="none"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
}
