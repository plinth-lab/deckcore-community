<?php

namespace Plinth\DeckCore\Core\Support;

/** Normalizes associative, flat and grouped option payloads into one schema representation. */
class OptionItems
{
    public static function normalize(array $options)
    {
        $items = [];
        foreach ($options as $key => $option) {
            if (is_array($option)) {
                if (!self::isExplicitOption($option)) {
                    $items[] = [
                        'label' => (string)$key,
                        'value' => (string)$key,
                        'children' => self::normalize($option),
                    ];
                    continue;
                }
                if (isset($option['children']) && is_array($option['children'])) {
                    $option['children'] = self::normalize($option['children']);
                }
                $value = isset($option['value']) ? $option['value'] : $key;
                $label = isset($option['label']) ? $option['label'] : $value;
                $option['value'] = (string)$value;
                $option['label'] = (string)$label;
                $items[] = $option;
                continue;
            }

            $items[] = [
                'label' => (string)$option,
                'value' => (string)$key,
            ];
        }

        return $items;
    }

    private static function isExplicitOption(array $option)
    {
        return isset($option['value']) || isset($option['label']) || isset($option['children']);
    }
}
