<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Report\ReportDefinition;

/** Reads report dimensions, metrics and transport policy from compiled page schema. */
class ReportConfig
{
    public static function normalize(array $config, $fallbackTable = '', array $fallbackAliases = [])
    {
        $config['table'] = isset($config['table']) && $config['table'] !== '' ? (string)$config['table'] : (string)$fallbackTable;
        $config['joins'] = isset($config['joins']) && is_array($config['joins']) ? $config['joins'] : [];
        $config['dimension_header'] = isset($config['dimension_header']) && is_array($config['dimension_header']) ? $config['dimension_header'] : [];
        $config['common_header'] = isset($config['common_header']) && is_array($config['common_header']) ? $config['common_header'] : [];
        $config['content'] = isset($config['content']) && is_array($config['content']) ? $config['content'] : [];
        $config['content_header'] = isset($config['content_header']) && is_array($config['content_header']) ? $config['content_header'] : [];
        $config['field_aliases'] = isset($config['field_aliases']) && is_array($config['field_aliases']) ? $config['field_aliases'] : $fallbackAliases;
        $config['ext_field'] = isset($config['ext_field']) && is_array($config['ext_field']) ? $config['ext_field'] : [];
        $config['default_dimensions'] = isset($config['default_dimensions']) && is_array($config['default_dimensions'])
            ? array_values($config['default_dimensions'])
            : ReportValue::firstKeys($config['dimension_header'], 1);
        $config['default_content'] = isset($config['default_content']) && $config['default_content'] !== ''
            ? (string)$config['default_content']
            : ReportValue::firstKey($config['content']);
        $config['skip_where'] = isset($config['skip_where']) && is_array($config['skip_where'])
            ? array_values($config['skip_where'])
            : [];
        $config['filter_schema'] = isset($config['filter_schema']) && is_array($config['filter_schema'])
            ? array_values($config['filter_schema'])
            : [];
        return $config;
    }

    public static function definition(array $config)
    {
        return ReportDefinition::make(
            isset($config['key']) ? $config['key'] : 'flowdesk.report',
            isset($config['title']) ? $config['title'] : 'DeckCore 报表'
        )
            ->from($config['table'])
            ->joins($config['joins'])
            ->dimensions(self::dimensionHeaders($config['dimension_header']))
            ->commonHeaders($config['common_header'])
            ->contentOptions($config['content'])
            ->contentHeaders($config['content_header'])
            ->searchAliases($config['field_aliases'])
            ->extFields($config['ext_field']);
    }

    private static function dimensionHeaders(array $headers)
    {
        $result = [];
        foreach ($headers as $key => $desc) {
            if (is_array($desc)) {
                $result[$key] = $desc;
                if (empty($result[$key]['label'])) {
                    $result[$key]['label'] = (string)$key;
                }
            } else {
                $result[$key] = [
                    'label' => (string)$desc,
                ];
            }
        }
        return $result;
    }
}
