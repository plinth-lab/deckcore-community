<?php

namespace Plinth\DeckCore\Core\Report;

/**
 * 声明式多事实表查询构建与同维度合并器。
 *
 * 适用于“主纵表 + 成本表 + 至今收入表”等多事实表按相同维度合并的场景，
 * 避免每个业务 Model 重复手写 queryCostRows / queryNowRows / mergeRows 样板代码。
 */
class ReportSecondaryFactMerger
{
    /**
     * 判断该附加事实表在当前请求下是否需要执行。
     *
     * @param array $spec
     * @param array $context
     * @param array $params
     * @return bool
     */
    public static function shouldRun(array $spec, array $context, array $params = [])
    {
        if (isset($spec['when']) && is_callable($spec['when'])) {
            if (!call_user_func($spec['when'], $context, $params)) {
                return false;
            }
        }

        if (!empty($spec['when_fields']) && is_array($spec['when_fields'])) {
            $planMetrics = isset($context['plan']['metricFields']) && is_array($context['plan']['metricFields'])
                ? array_flip($context['plan']['metricFields'])
                : [];
            $matched = false;
            foreach ($spec['when_fields'] as $field) {
                if (isset($planMetrics[(string)$field])) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * 根据主查询上下文与附加事实声明生成参数化 SQL 与绑定值。
     *
     * @param array $spec
     * @param array $context 主查询上下文（含 plan/where/bindings/normal/config）。
     * @param array $params
     * @return array{sql:string,bindings:array,dimensions:array}|null
     */
    public static function buildQuery(array $spec, array $context, array $params = [])
    {
        $from = isset($spec['from']) ? $spec['from'] : '';
        if (is_callable($from)) {
            $from = (string)call_user_func($from, $context, $params);
        } else {
            $from = trim((string)$from);
        }
        if ($from === '') {
            return null;
        }

        $mainDimSql = isset($context['plan']['dimensionSqlFields']) && is_array($context['plan']['dimensionSqlFields'])
            ? $context['plan']['dimensionSqlFields']
            : [];
        $dimensionMap = isset($spec['dimension_map']) && is_array($spec['dimension_map'])
            ? $spec['dimension_map']
            : [];

        $dimensions = [];
        $dimSqlParts = [];
        foreach ($mainDimSql as $dimKey => $defaultExpr) {
            if (array_key_exists($dimKey, $dimensionMap)) {
                $mapped = $dimensionMap[$dimKey];
                if ($mapped === false || $mapped === null) {
                    continue;
                }
                $expr = is_callable($mapped)
                    ? trim((string)call_user_func($mapped, $defaultExpr, $context, $params))
                    : trim((string)$mapped);
            } else {
                $expr = trim((string)$defaultExpr);
            }
            if ($expr === '') {
                continue;
            }
            $dimKeyStr = (string)$dimKey;
            if (!preg_match('/\s+(?:as\s+)?[`"]?' . preg_quote($dimKeyStr, '/') . '[`"]?\s*$/i', $expr)) {
                $expr .= ' as ' . $dimKeyStr;
            }
            $dimensions[] = $dimKeyStr;
            $dimSqlParts[] = $expr;
        }

        $metrics = isset($spec['metrics']) ? $spec['metrics'] : [];
        if (is_callable($metrics)) {
            $metrics = call_user_func($metrics, $context, $params);
        }
        if (!is_array($metrics) || empty($metrics)) {
            return null;
        }
        $metricSqlParts = [];
        foreach ($metrics as $alias => $expr) {
            $expr = trim((string)$expr);
            if ($expr === '') {
                continue;
            }
            if (is_string($alias) && $alias !== ''
                && !preg_match('/\s+(?:as\s+)?[`"]?' . preg_quote($alias, '/') . '[`"]?\s*$/i', $expr)) {
                $expr .= ' as ' . $alias;
            }
            $metricSqlParts[] = $expr;
        }
        if (empty($metricSqlParts)) {
            return null;
        }

        $bindings = [];
        if (isset($spec['where_builder']) && is_callable($spec['where_builder'])) {
            $where = call_user_func_array($spec['where_builder'], [$context, $params, &$bindings]);
            $where = is_array($where) ? array_values(array_filter($where)) : [];
        } else {
            $inheritWhere = !array_key_exists('inherit_where', $spec) || (bool)$spec['inherit_where'];
            $where = $inheritWhere && isset($context['where']) && is_array($context['where'])
                ? array_values($context['where'])
                : [];
            $bindings = $inheritWhere && isset($context['bindings']) && is_array($context['bindings'])
                ? array_values($context['bindings'])
                : [];
        }
        if (isset($spec['extra_where']) && is_callable($spec['extra_where'])) {
            $extra = call_user_func_array($spec['extra_where'], [$context, $params, &$bindings]);
            if (is_array($extra) && !empty($extra)) {
                $where = array_merge($where, array_values(array_filter($extra)));
            }
        }

        $joins = isset($spec['joins']) ? $spec['joins'] : [];
        if (is_callable($joins)) {
            $joins = call_user_func($joins, $context, $params);
        }
        $joinParts = [];
        if (is_array($joins)) {
            foreach ($joins as $join) {
                $join = trim((string)$join);
                if ($join !== '') {
                    $joinParts[] = $join;
                }
            }
        } elseif (is_string($joins) && trim($joins) !== '') {
            $joinParts[] = trim($joins);
        }

        $selectParts = array_merge($dimSqlParts, $metricSqlParts);
        $sqlParts = [
            'select ' . implode(',', $selectParts),
            'from ' . $from,
        ];
        if (!empty($joinParts)) {
            $sqlParts[] = implode("\n", $joinParts);
        }
        if (!empty($where)) {
            $sqlParts[] = 'where ' . implode(' and ', $where);
        }
        if (!empty($dimSqlParts)) {
            $sqlParts[] = 'group by ' . implode(',', range(1, count($dimSqlParts)));
        }

        return [
            'sql' => implode("\n", $sqlParts),
            'bindings' => $bindings,
            'dimensions' => $dimensions,
        ];
    }

    /**
     * 按同维度复合键将附加事实行合并回主结果行。
     *
     * @param array $mainRows
     * @param array $factRows
     * @param array $dimensions
     * @param array $spec
     * @param array $context 主查询上下文，供 transform 回调读取请求与权限范围。
     * @param array $params 当前报表参数，供 transform 回调按请求调整事实值。
     * @return array
     */
    public static function mergeRows(
        array $mainRows,
        array $factRows,
        array $dimensions,
        array $spec = [],
        array $context = [],
        array $params = []
    ) {
        $joinKeys = isset($spec['join_keys']) && is_array($spec['join_keys']) && !empty($spec['join_keys'])
            ? array_values($spec['join_keys'])
            : array_values($dimensions);
        $joinMode = isset($spec['join_mode']) && strtolower((string)$spec['join_mode']) === 'outer'
            ? 'outer'
            : 'left';
        $conflict = isset($spec['conflict']) ? strtolower((string)$spec['conflict']) : 'overwrite';
        $allowedFields = isset($spec['fields']) && is_array($spec['fields']) && !empty($spec['fields'])
            ? array_flip(array_map('strval', $spec['fields']))
            : null;
        $defaults = isset($spec['defaults']) && is_array($spec['defaults']) ? $spec['defaults'] : [];
        $joinKeyMap = array_flip($joinKeys);

        $duplicatePolicy = isset($spec['duplicate_policy'])
            ? strtolower((string)$spec['duplicate_policy'])
            : 'last';
        $factIndex = [];
        foreach ($factRows as $factRow) {
            if (!is_array($factRow)) {
                continue;
            }
            $factRow = self::applyTransform($factRow, $spec, $context, $params);
            if ($factRow === null) {
                continue;
            }
            $compositeKey = self::compositeKey($factRow, $joinKeys);
            if (!isset($factIndex[$compositeKey])) {
                $factIndex[$compositeKey] = $factRow;
                continue;
            }
            if ($duplicatePolicy === 'first') {
                continue;
            }
            if ($duplicatePolicy === 'error') {
                throw new \RuntimeException('Duplicate secondary fact composite key: ' . $compositeKey);
            }
            if ($duplicatePolicy === 'sum') {
                foreach ($factRow as $k => $v) {
                    if (isset($joinKeyMap[$k])) {
                        continue;
                    }
                    $existing = isset($factIndex[$compositeKey][$k]) ? $factIndex[$compositeKey][$k] : null;
                    if (is_numeric($v) && is_numeric($existing)) {
                        $factIndex[$compositeKey][$k] = (float)$existing + (float)$v;
                    } elseif ($existing === null) {
                        $factIndex[$compositeKey][$k] = $v;
                    }
                }
                continue;
            }
            // 默认 last：避免把比率/客单价等非可加指标错误累加。
            $factIndex[$compositeKey] = $factRow;
        }

        $matchedKeys = [];
        $merged = [];
        foreach ($mainRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $compositeKey = self::compositeKey($row, $joinKeys);
            if (isset($factIndex[$compositeKey])) {
                $matchedKeys[$compositeKey] = true;
                $factRow = $factIndex[$compositeKey];
                foreach ($factRow as $field => $value) {
                    if (isset($joinKeyMap[$field])) {
                        continue;
                    }
                    if ($allowedFields !== null && !isset($allowedFields[(string)$field])) {
                        continue;
                    }
                    if ($conflict === 'keep_main' && array_key_exists($field, $row)
                        && $row[$field] !== null && $row[$field] !== '') {
                        continue;
                    }
                    if ($conflict === 'sum' && isset($row[$field]) && is_numeric($row[$field]) && is_numeric($value)) {
                        $row[$field] = (float)$row[$field] + (float)$value;
                        continue;
                    }
                    $row[$field] = $value;
                }
            } else {
                foreach ($defaults as $field => $defaultValue) {
                    if (!array_key_exists($field, $row)) {
                        $row[$field] = $defaultValue;
                    }
                }
            }
            $merged[] = $row;
        }

        if ($joinMode === 'outer') {
            foreach ($factIndex as $compositeKey => $factRow) {
                if (isset($matchedKeys[$compositeKey])) {
                    continue;
                }
                $newRow = [];
                foreach ($joinKeys as $dimKey) {
                    $newRow[$dimKey] = array_key_exists($dimKey, $factRow) ? $factRow[$dimKey] : '';
                }
                foreach ($factRow as $field => $value) {
                    if (isset($joinKeyMap[$field])) {
                        continue;
                    }
                    if ($allowedFields !== null && !isset($allowedFields[(string)$field])) {
                        continue;
                    }
                    $newRow[$field] = $value;
                }
                $merged[] = $newRow;
            }
        }

        return $merged;
    }

    /**
     * 对单条附加事实执行声明式 transform 回调。
     *
     * 回调签名：function (array $row, array $context, array $params) { return array|null; }。
     * 返回 null 表示丢弃该事实行；未声明 transform 时原样返回，保持向后兼容。
     *
     * @param array $row 待处理的附加事实行。
     * @param array $spec 附加事实声明。
     * @param array $context 主查询上下文。
     * @param array $params 当前报表参数。
     * @return array|null
     */
    public static function applyTransform(array $row, array $spec, array $context = [], array $params = [])
    {
        if (!isset($spec['transform']) || !is_callable($spec['transform'])) {
            return $row;
        }
        $transformed = call_user_func($spec['transform'], $row, $context, $params);
        if ($transformed === null || $transformed === false) {
            return null;
        }
        if (!is_array($transformed)) {
            throw new \UnexpectedValueException('Secondary fact transform must return an array or null.');
        }
        return $transformed;
    }

    /**
     * 生成无碰撞的复合维度键。
     *
     * @param array $row
     * @param array $joinKeys
     * @return string
     */
    private static function compositeKey(array $row, array $joinKeys)
    {
        $parts = [];
        foreach ($joinKeys as $key) {
            if (!array_key_exists($key, $row) || $row[$key] === null) {
                $parts[] = 'N:';
                continue;
            }
            if (is_scalar($row[$key])) {
                // Keep scalar join semantics loose while distinguishing SQL NULL from
                // an actual empty string, which are different grouping values.
                $parts[] = 'S:' . (string)$row[$key];
                continue;
            }
            $parts[] = 'X:' . serialize($row[$key]);
        }
        return json_encode($parts, JSON_UNESCAPED_UNICODE);
    }
}
