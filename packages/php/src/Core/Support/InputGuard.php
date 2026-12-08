<?php

namespace Plinth\DeckCore\Core\Support;

/**
 * Framework-free input primitives shared by database repositories.
 *
 * Strings are trimmed only by optional-string/node normalization. Integer parsing
 * rejects overflow before casting. Repositories retain their legacy wire errors
 * and any deliberately more permissive conversion in small boundary adapters.
 */
class InputGuard
{
    /**
     * Normalize an optional node identifier; blank input uses the supplied default.
     *
     * @param mixed $nodeKey
     * @param string $default
     * @return string
     * @throws \InvalidArgumentException When the input violates the contract.
     */
    public static function normalizeNodeKey(
        $nodeKey,
        $default = 'default'
    ) {
        $node = self::requireOptionalString($nodeKey, 'node_key');
        if ($node === '') {
            return $default;
        }
        if (preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $node) !== 1) {
            throw new \InvalidArgumentException('无效的节点标识 node_key');
        }
        return $node;
    }

    /**
     * Accept null or scalar text and trim it without accepting booleans.
     *
     * @param mixed $value
     * @param string $fieldName
     * @return string
     * @throws \InvalidArgumentException When the input violates the contract.
     */
    public static function requireOptionalString(
        $value,
        $fieldName
    ) {
        if ($value === null) {
            return '';
        }
        if (
            !is_string($value)
            && !is_int($value)
            && !is_float($value)
        ) {
            throw new \InvalidArgumentException('参数 ' . $fieldName . ' 必须为字符串');
        }
        return trim((string) $value);
    }

    /**
     * Parse a positive integer within the bound without overflowing a string cast.
     *
     * @param mixed $value
     * @param string $fieldName
     * @param int $maxValue
     * @return int
     * @throws \InvalidArgumentException When the input violates the contract.
     */
    public static function parsePositiveInt(
        $value,
        $fieldName,
        $maxValue = PHP_INT_MAX
    ) {
        if (is_int($value)) {
            if ($value <= 0 || $value > $maxValue) {
                throw new \InvalidArgumentException('参数 ' . $fieldName . ' 必须在 1 ~ ' . $maxValue . ' 之间');
            }
            return $value;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('参数 ' . $fieldName . ' 必须为正整数');
        }
        $trimmed = trim($value);
        if (preg_match('/^[1-9][0-9]*$/', $trimmed) !== 1) {
            throw new \InvalidArgumentException('参数 ' . $fieldName . ' 必须为正整数');
        }
        $maxStr = (string) $maxValue;
        if (
            strlen($trimmed) > strlen($maxStr)
            || (strlen($trimmed) === strlen($maxStr) && strcmp($trimmed, $maxStr) > 0)
        ) {
            throw new \InvalidArgumentException('参数 ' . $fieldName . ' 超出允许范围');
        }
        return (int) $trimmed;
    }

    /**
     * Recognize the historical Access retry signals, including generic integrity errors.
     *
     * @param \Throwable $e
     * @return bool
     */
    public static function isDuplicateKeyException(\Throwable $e)
    {
        $msg = strtolower($e->getMessage());
        $code = (string) $e->getCode();
        return $code === '23000'
            || strpos($msg, 'duplicate entry') !== false
            || strpos($msg, 'unique constraint') !== false
            || strpos($msg, 'integrity constraint violation') !== false;
    }

    /**
     * Recognize only PDO uniqueness failures, following wrapped exceptions.
     *
     * @param \Throwable $e
     * @return bool
     */
    public static function isUniqueConstraintException(\Throwable $e)
    {
        // PostgreSQL 23505, MySQL 1062, SQLite 19/2067: retry only uniqueness failures.
        if (
            $e instanceof \PDOException
            && isset($e->errorInfo)
            && is_array($e->errorInfo)
        ) {
            $info = $e->errorInfo;
            return (isset($info[0]) && $info[0] === '23505')
                || (isset($info[1]) && in_array((int) $info[1], [1062, 2067], true))
                || (
                    isset($info[1])
                    && (int) $info[1] === 19
                    && stripos($e->getMessage(), 'UNIQUE constraint') !== false
                );
        }
        return $e->getPrevious() !== null && self::isUniqueConstraintException($e->getPrevious());
    }

    /**
     * Encode unescaped Unicode/slashes and reject serialization failures.
     *
     * @param mixed $value
     * @param string $fieldName
     * @return string
     * @throws \InvalidArgumentException When the input violates the contract.
     */
    public static function encodeJsonStrict(
        $value,
        $fieldName
    ) {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException('字段 ' . $fieldName . ' JSON 序列化失败: ' . json_last_error_msg());
        }
        return $encoded;
    }
}
