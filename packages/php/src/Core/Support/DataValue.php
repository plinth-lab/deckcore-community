<?php

namespace Plinth\DeckCore\Core\Support;

/**
 * DeckCore 通用数据读取和展示转换工具。
 */
class DataValue
{
    /**
     * 从数组读取非空值；空字符串按默认值处理。
     *
     * @param array $data 数据源。
     * @param string $key 字段名。
     * @param mixed $default 默认值。
     * @return mixed
     */
    public static function value(array $data, $key, $default = '')
    {
        return isset($data[$key]) && $data[$key] !== '' ? $data[$key] : $default;
    }

    /**
     * 从数组读取字符串值，非标量值回退默认值。
     *
     * @param array $data 数据源。
     * @param string $key 字段名。
     * @param string $default 默认字符串。
     * @return string
     */
    public static function string(array $data, $key, $default = '')
    {
        $value = self::value($data, $key, $default);
        return is_scalar($value) ? (string)$value : $default;
    }

    /**
     * 把数组或对象编码为 JSON 文本；字符串保持原样。
     *
     * @param mixed $value 待保存值。
     * @return string
     */
    public static function jsonText($value)
    {
        if (is_string($value)) {
            return $value;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 把 JSON 文本解码为数组，失败时返回默认数组。
     *
     * @param mixed $value JSON 文本或数组。
     * @param array $default 解码失败时默认值。
     * @return array
     */
    public static function decodeJson($value, array $default)
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return $default;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : $default;
    }

    /**
     * 把开关值转为 0/1。
     *
     * @param mixed $value 原始值。
     * @return int
     */
    public static function boolInt($value)
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true) ? 1 : 0;
    }

    /**
     * 使用 PHP 映射表读取展示文案，并兼容数字/字符串 key。
     *
     * @param mixed $value 原始值。
     * @param array $labels value => label 映射。
     * @param string $default 未命中时默认文案。
     * @return string
     */
    public static function labelFromMap($value, array $labels, $default = '')
    {
        if (array_key_exists($value, $labels)) {
            return (string)$labels[$value];
        }

        $key = is_scalar($value) ? (string)$value : '';
        if (array_key_exists($key, $labels)) {
            return (string)$labels[$key];
        }

        return $default !== '' ? $default : $key;
    }

    /**
     * 从数组字段读取值并映射展示文案。
     *
     * @param array $data 数据源。
     * @param string $key 字段名。
     * @param array $labels value => label 映射。
     * @param string $default 未命中时默认文案。
     * @return string
     */
    public static function label(array $data, $key, array $labels, $default = '')
    {
        return self::labelFromMap(self::value($data, $key, null), $labels, $default);
    }

    /**
     * 把 TP5 collection、数组或空值统一为数组。
     *
     * @param mixed $rows 查询结果。
     * @return array
     */
    public static function rowsToArray($rows)
    {
        if (!$rows) {
            return [];
        }
        if (is_object($rows) && method_exists($rows, 'toArray')) {
            return $rows->toArray();
        }
        return is_array($rows) ? $rows : [];
    }

    /**
     * 校验数据库标识符，避免配置项直接拼危险 SQL。
     *
     * @param mixed $value 标识符。
     * @param bool $allowEmpty 是否允许空值。
     * @return string
     */
    public static function safeIdentifier($value, $allowEmpty = false)
    {
        $value = trim((string)$value);
        if ($value === '') {
            return $allowEmpty ? '' : '';
        }
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value) ? $value : '';
    }
}
