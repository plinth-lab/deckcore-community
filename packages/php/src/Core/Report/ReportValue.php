<?php

namespace Plinth\DeckCore\Core\Report;

/** 统一报表请求值的日期、范围、列表和默认值语义，供参数解析与 SQL 构建共用。 */
class ReportValue
{
    /** 把报表请求中的日期值归一为事实表统一使用的 YYYY-MM-DD。 */
    public static function dateValue($value)
    {
        return date('Y-m-d', strtotime((string)$value));
    }

    /** 把相对日期声明解析为默认日期范围，避免 Controller 固化执行当天。 */
    public static function dateDefault(array $relative)
    {
        $start = isset($relative[0]) ? $relative[0] : 'today';
        $end = isset($relative[1]) ? $relative[1] : 'today';
        return [date('Y-m-d', strtotime((string)$start)), date('Y-m-d', strtotime((string)$end))];
    }

    /** 兼容数组、JSON 和逗号文本的范围输入，只保留前两个有效边界。 */
    public static function rangeValue($value)
    {
        if ($value === '' || $value === null) {
            return [];
        }
        if (is_array($value)) {
            $range = array_values($value);
        } else {
            $decoded = is_string($value) ? json_decode($value, true) : null;
            $range = is_array($decoded) ? array_values($decoded) : explode(',', (string)$value);
        }
        $result = [];
        foreach ($range as $item) {
            if ($item === '' || $item === null || !is_scalar($item)) {
                continue;
            }
            $result[] = (string)$item;
            if (count($result) === 2) {
                break;
            }
        }
        return $result;
    }

    /** 从请求/上下文数组读取指定字段，并按范围值规则归一化。 */
    public static function rangeFrom(array $data, $key, $default = [])
    {
        return self::rangeValue(isset($data[$key]) ? $data[$key] : $default);
    }

    /** 兼容数组、JSON 和逗号文本的多选输入，并去除空值和重复值。 */
    public static function listValue($value)
    {
        if ($value === '' || $value === null) {
            return [];
        }
        if (is_array($value)) {
            $list = $value;
        } else {
            $decoded = is_string($value) ? json_decode($value, true) : null;
            $list = is_array($decoded) ? $decoded : explode(',', (string)$value);
        }
        $result = [];
        foreach ($list as $item) {
            if ($item === '' || $item === null) {
                continue;
            }
            $result[] = (string)$item;
        }
        return array_values(array_unique($result));
    }

    /** 从请求/上下文数组读取指定字段，并按多选值规则归一化。 */
    public static function listFrom(array $data, $key, $default = [])
    {
        return self::listValue(isset($data[$key]) ? $data[$key] : $default);
    }

    /** 从单值或多选输入中取得首个有效值，供单选兼容和默认项解析。 */
    public static function firstValue($value, $default = '')
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($item !== '' && $item !== null) {
                    return (string)$item;
                }
            }
            return (string)$default;
        }
        return $value === '' || $value === null ? (string)$default : (string)$value;
    }

    /** 从请求/上下文数组读取指定字段，并取得首个有效单值。 */
    public static function firstFrom(array $data, $key, $default = '')
    {
        return self::firstValue(isset($data[$key]) ? $data[$key] : $default, $default);
    }

    /** 读取配置字典的首个 key，作为未显式声明时的单项默认值。 */
    public static function firstKey(array $items)
    {
        foreach ($items as $key => $_) {
            return (string)$key;
        }
        return '';
    }

    /** 按配置顺序读取指定数量的 key，作为维度等多选项的默认值。 */
    public static function firstKeys(array $items, $limit)
    {
        $keys = [];
        foreach ($items as $key => $_) {
            $keys[] = (string)$key;
            if (count($keys) >= $limit) {
                break;
            }
        }
        return $keys;
    }
}
