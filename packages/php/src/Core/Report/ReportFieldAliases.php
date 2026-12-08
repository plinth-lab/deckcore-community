<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Report\ReportMath;

/** Resolves raw search fields separately from display-label dimension expressions. */
class ReportFieldAliases
{
    public static function merge(array $defaultAliases, array $explicitAliases, array $config, $metricAlias = 'a')
    {
        return array_merge(
            $defaultAliases,
            self::metricAliases($config, $metricAlias),
            $explicitAliases
        );
    }

    public static function metricAliases(array $config, $alias = 'a')
    {
        $aliases = [];
        foreach (self::metricReferences($config) as $field) {
            if (strpos($field, 'empty_line_') === 0) {
                continue;
            }
            if (!isset($aliases[$field])) {
                $aliases[$field] = [$alias];
            }
        }
        return $aliases;
    }

    public static function metricReferences(array $config)
    {
        $refs = [];
        foreach (['common_header', 'content_header'] as $section) {
            foreach (isset($config[$section]) && is_array($config[$section]) ? $config[$section] : [] as $field => $desc) {
                if (is_array($desc)) {
                    $hasMetricDefinition = false;
                    foreach (['line', 'multiline', 'tied', 'interval'] as $key) {
                        if (isset($desc[$key]) && is_array($desc[$key])) {
                            $hasMetricDefinition = true;
                            foreach (array_keys($desc[$key]) as $lineField) {
                                self::collectExpressionRefs($refs, $lineField);
                            }
                        }
                    }
                    if (isset($desc['field'])) {
                        $hasMetricDefinition = true;
                        self::collectExpressionRefs($refs, $desc['field']);
                    }
                    if ($section === 'common_header' && !$hasMetricDefinition) {
                        self::collectExpressionRefs($refs, $field);
                    }
                    continue;
                }
                self::collectExpressionRefs($refs, $field);
            }
        }
        return array_values($refs);
    }

    private static function collectExpressionRefs(array &$refs, $expression)
    {
        foreach (ReportMath::references($expression) as $ref) {
            $refs[$ref] = $ref;
        }
    }
}
