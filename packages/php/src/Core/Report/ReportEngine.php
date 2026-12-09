<?php

namespace Plinth\DeckCore\Core\Report;

/** Builds a query plan from a report definition and maps raw rows into declared metrics. */
class ReportEngine
{
    private $definition;

    public function __construct(ReportDefinition $definition)
    {
        $this->definition = $definition;
    }

    public function plan(array $params = [], array $whereSql = [])
    {
        $dimensions = $this->selectedDimensions(isset($params['dimension']) ? $params['dimension'] : []);
        $headers = [];
        $dimensionSqlFields = [];
        $groupFields = [];
        $position = 0;
        foreach ($dimensions as $field) {
            $headers[$field] = [
                'key' => $field,
                'title' => $this->definition->dimensionLabel($field),
                'type' => 'dimension',
            ];
            $dimensionSqlFields[$field] = $this->definition->dimensionExpression($field);
            $groupFields[] = ++$position;
        }

        $metricRefs = [];
        $this->appendHeaderDefinitions($headers, $metricRefs, $this->definition->commonHeadersConfig());

        $content = isset($params['content']) && $params['content'] !== '' ? (string)$params['content'] : $this->defaultContent();
        $contentHeaders = $this->definition->contentHeadersConfig();
        if ($content !== '' && isset($contentHeaders[$content])) {
            $this->appendContentHeaders($headers, $metricRefs, $contentHeaders[$content]);
        }

        $planContext = [
            'dimensions' => $dimensions,
            'content' => $content,
            'params' => $params,
        ];
        $metricSqlFields = $this->metricSqlFields($metricRefs, $planContext);
        $headers = $this->compactMetricHeaderKeys($headers);
        $sql = $this->buildSql($dimensionSqlFields, $metricSqlFields, $whereSql, $groupFields);

        return [
            'dimensions' => $dimensions,
            'headers' => $headers,
            'metricFields' => array_keys($metricRefs),
            'dimensionSqlFields' => $dimensionSqlFields,
            'metricSqlFields' => $metricSqlFields,
            'sql' => $sql,
        ];
    }

    public function mapRows(array $rows, array $plan)
    {
        $mapped = [];
        $sumRaw = [];
        foreach ($rows as $row) {
            $row = is_array($row) ? $row : [];
            foreach (isset($plan['metricFields']) ? $plan['metricFields'] : [] as $field) {
                if (!isset($row[$field]) || !is_numeric($row[$field])) {
                    continue;
                }
                if (!isset($sumRaw[$field])) {
                    $sumRaw[$field] = 0.0;
                }
                $sumRaw[$field] += (float)$row[$field];
            }
            $mapped[] = $this->mapRow($row, $plan);
        }

        $sum = $this->mapRow($sumRaw, $plan, true);
        return [
            'rows' => $mapped,
            'sum' => $sum,
        ];
    }

    private function selectedDimensions($requested)
    {
        $requested = is_array($requested) ? $requested : [$requested];
        $requestedMap = [];
        foreach ($requested as $field) {
            $field = (string)$field;
            if ($field !== '') {
                $requestedMap[$field] = true;
            }
        }
        $selected = [];
        foreach ($this->definition->dimensionsConfig() as $field => $_) {
            if (isset($requestedMap[$field])) {
                $selected[] = $field;
            }
        }
        if (empty($selected)) {
            foreach ($this->definition->dimensionsConfig() as $field => $_) {
                $selected[] = $field;
                break;
            }
        }
        return $selected;
    }

    private function defaultContent()
    {
        foreach ($this->definition->contentOptionsConfig() as $key => $_) {
            return (string)$key;
        }
        return '';
    }

    private function appendHeaderDefinitions(array &$headers, array &$metricRefs, array $definitions)
    {
        foreach ($definitions as $field => $desc) {
            if (is_array($desc) && isset($desc['line']) && is_array($desc['line'])) {
                $key = implode('|', array_keys($desc['line']));
                $headers[$key] = [
                    'key' => $key,
                    'title' => isset($desc['name']) ? (string)$desc['name'] : $key,
                    'type' => 'multiline',
                    'lines' => $desc['line'],
                ];
                if (isset($desc['help']) && $desc['help'] !== '') {
                    $headers[$key]['help'] = (string)$desc['help'];
                }
                foreach (array_keys($desc['line']) as $lineField) {
                    $this->collectMetricRefs($metricRefs, $lineField);
                }
                continue;
            }
            $title = is_array($desc)
                ? (isset($desc['name']) ? $desc['name'] : (isset($desc['title']) ? $desc['title'] : $field))
                : $desc;
            $headers[$field] = [
                'key' => $field,
                'title' => (string)$title,
                'type' => 'metric',
            ];
            if (is_array($desc) && isset($desc['help']) && $desc['help'] !== '') {
                $headers[$field]['help'] = (string)$desc['help'];
            }
            $this->collectMetricRefs($metricRefs, $field);
        }
    }

    private function appendContentHeaders(array &$headers, array &$metricRefs, array $contentHeader)
    {
        $gaps = $this->formatGaps(isset($contentHeader['gaps']) ? $contentHeader['gaps'] : '');
        foreach ($gaps as $gap) {
            if (isset($contentHeader['multiline']) && is_array($contentHeader['multiline'])) {
                $lines = [];
                foreach ($contentHeader['multiline'] as $field => $label) {
                    $expandedField = $this->replaceGap($field, $gap);
                    $lines[$expandedField] = (string)$label;
                    $this->collectMetricRefs($metricRefs, $expandedField);
                }
                $key = implode('|', array_keys($lines));
                $headers[$key] = [
                    'key' => $key,
                    'title' => $this->replaceGap(isset($contentHeader['header']) ? $contentHeader['header'] : 'N', $gap),
                    'type' => 'multiline',
                    'lines' => $lines,
                ];
            } elseif (isset($contentHeader['field'])) {
                $field = $this->replaceGap($contentHeader['field'], $gap);
                $headers[$field] = [
                    'key' => $field,
                    'title' => $this->replaceGap(isset($contentHeader['header']) ? $contentHeader['header'] : 'N', $gap),
                    'type' => 'metric',
                ];
                $this->collectMetricRefs($metricRefs, $field);
            }
        }

        if (isset($contentHeader['tied']) && is_array($contentHeader['tied'])) {
            $this->appendFlatGapHeaders($headers, $metricRefs, $contentHeader['tied'], $gaps);
        }
        if (isset($contentHeader['interval']) && is_array($contentHeader['interval'])) {
            $this->appendFlatGapHeaders($headers, $metricRefs, $contentHeader['interval'], $gaps);
        }
    }

    private function appendFlatGapHeaders(array &$headers, array &$metricRefs, array $definitions, array $gaps)
    {
        $expanded = [];
        foreach ($gaps as $gap) {
            foreach ($definitions as $field => $label) {
                $expandedField = $this->replaceGap($field, $gap);
                if (isset($expanded[$expandedField])) {
                    continue;
                }
                $expanded[$expandedField] = $this->replaceGap($label, $gap);
                $this->collectMetricRefs($metricRefs, $expandedField);
            }
        }

        foreach ($expanded as $field => $label) {
            $headers[$field] = [
                'key' => $field,
                'title' => (string)$label,
                'type' => 'metric',
            ];
        }
    }

    private function collectMetricRefs(array &$metricRefs, $expression)
    {
        if (strpos((string)$expression, 'empty_line_') === 0) {
            return;
        }
        foreach (ReportMath::references($expression) as $field) {
            if (strpos($field, 'empty_line_') === 0) {
                continue;
            }
            $metricRefs[$field] = !$this->definition->isExtField($field);
        }
    }

    private function metricSqlFields(array $metricRefs, array $planContext = [])
    {
        $fields = [];
        foreach ($metricRefs as $field => $queryFromMainSource) {
            if (!$queryFromMainSource) {
                continue;
            }
            $compiled = $this->definition->compileMetricSql($field, $planContext);
            if ($compiled !== null && $compiled !== '') {
                $fields[$field] = $compiled;
            }
        }
        return $fields;
    }

    /**
     * Replace long single-value formula keys with stable transport aliases.
     *
     * SQL keeps the original expression field names, while every mapped row would
     * otherwise repeat the same formula name once per row. Multiline headers keep
     * their public key because callers treat that key as a stable contract. The
     * source expression stays on the header, so calculation/export behavior is
     * unchanged.
     */
    private function compactMetricHeaderKeys(array $headers)
    {
        $compact = [];
        $position = 0;
        foreach ($headers as $key => $header) {
            if (!is_array($header) || (isset($header['type']) && $header['type'] === 'dimension')
                || (isset($header['type']) && $header['type'] === 'multiline')
                || !(isset($header['key']) && (strpos((string)$header['key'], "\n") !== false || strlen((string)$header['key']) > 64))
            ) {
                $compact[$key] = $header;
                continue;
            }
            $alias = '__fd_metric_' . ++$position;
            $header['sourceKey'] = (string)$header['key'];
            $header['key'] = $alias;
            $compact[$alias] = $header;
        }
        return $compact;
    }

    private function buildSql(array $dimensionSqlFields, array $metricSqlFields, array $whereSql, array $groupFields)
    {
        $select = array_merge(array_values($dimensionSqlFields), array_values($metricSqlFields));
        $parts = [];
        $parts[] = 'select ' . implode(',', $select);
        $parts[] = 'from ' . $this->definition->fromTable();
        $join = $this->definition->joinSql();
        if ($join !== '') {
            $parts[] = $join;
        }
        if (!empty($whereSql)) {
            $parts[] = 'where ' . implode(' and ', $whereSql);
        }
        if (!empty($groupFields)) {
            $parts[] = 'group by ' . implode(',', $groupFields);
        }
        return implode("\n", $parts);
    }

    private function mapRow(array $row, array $plan, $sum = false)
    {
        $mapped = [];
        foreach ($plan['headers'] as $key => $header) {
            if ($header['type'] === 'dimension') {
                $mapped[$key] = $sum ? null : (array_key_exists($key, $row) ? $row[$key] : '');
            } elseif ($header['type'] === 'multiline') {
                // Metric lines are positional in the response because repeated
                // formula keys dominate JSON size on large report pages; column
                // metricLines remains the ordered label/key contract.
                $lines = [];
                foreach ($header['lines'] as $lineField => $_label) {
                    $lines[] = $this->formattedExpressionValue($lineField, $row, true);
                }
                $mapped[$key] = $lines;
            } else {
                $sourceKey = isset($header['sourceKey']) ? (string)$header['sourceKey'] : (string)$key;
                $mapped[$key] = $this->formattedExpressionValue($sourceKey, $row);
            }
        }
        return $mapped;
    }

    private function formattedExpressionValue($expression, array $row, $multiline = false)
    {
        if (strpos((string)$expression, 'empty_line_') === 0) {
            return '';
        }
        $percent = strpos((string)$expression, '%') !== false;
        if (isset($row[$expression]) && !$percent) {
            // Legacy multiline atoms use calculated-metric precision too, so a small ad income
            // keeps the same precision as the total-income expression beside it.
            return $this->formatNumber($row[$expression], $multiline);
        }
        $value = ReportMath::calculate($expression, $row);
        if ($value === null) {
            return '';
        }
        if ($percent) {
            return $this->formatNumber($value * 100) . '%';
        }
        return $this->formatNumber($value, true);
    }

    private function formatNumber($value, $computed = false)
    {
        if (!is_numeric($value)) {
            return $value === null ? '' : (string)$value;
        }
        $number = (float)$value;
        if (abs($number - round($number)) < 0.0000000001) {
            $text = sprintf('%.0F', $number);
            return $text === '-0' ? '0' : $text;
        }

        if ($number !== 0.0 && round($number, 2) == 0.0) {
            $precision = min(6, max(2, (int)(-floor(log10(abs($number))) + 1)));
            $text = sprintf('%.' . $precision . 'F', $number);
            return preg_match('/^-?0(?:\.0+)?$/', $text) ? '0' : $text;
        }

        // Legacy calculated metrics keep four places when two-place rounding
        // yields 0.01 (notably advertising ARPU). Keep the tiny-number branch
        // above so already supported sub-0.0001 values retain their precision.
        if ($computed && abs(round($number, 2)) == 0.01) {
            return rtrim(rtrim(sprintf('%.4F', $number), '0'), '.');
        }

        $text = sprintf('%.2F', round($number, 2));
        return $text === '-0' ? '0' : $text;
    }

    private function formatGaps($gaps)
    {
        $result = [];
        foreach (explode(',', (string)$gaps) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (strpos($part, '-') !== false) {
                list($start, $end) = array_map('intval', explode('-', $part, 2));
                if ($start <= $end) {
                    for ($i = $start; $i <= $end; $i++) {
                        $result[] = $i;
                    }
                } else {
                    for ($i = $start; $i >= $end; $i--) {
                        $result[] = $i;
                    }
                }
                continue;
            }
            $result[] = (int)$part;
        }
        return $result;
    }

    private function replaceGap($text, $gap)
    {
        $text = preg_replace_callback('/N([+-]\d+)/', function ($matches) use ($gap) {
            return (string)($gap + (int)$matches[1]);
        }, (string)$text);
        return str_replace('N', (string)$gap, $text);
    }
}
