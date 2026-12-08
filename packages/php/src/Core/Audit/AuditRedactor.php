<?php

namespace Plinth\DeckCore\Core\Audit;

/**
 * Recursive sensitive-field redactor for audit snapshots and metadata.
 *
 * Normalizes key separators (-, _, space, .) so variants such as X-Api-Key,
 * private-key, and sessionId are reliably masked, enforces UTF-8 safe truncation,
 * caps recursion depth, and handles environments without mbstring.
 */
class AuditRedactor
{
    const MASK = '[REDACTED]';
    const DEFAULT_MAX_DEPTH = 10;
    const DEFAULT_MAX_STRING_LEN = 4096;

    /** @var array<int, string> Normalized alphanumeric lowercase patterns */
    private $sensitivePatterns;
    /** @var int */
    private $maxDepth;
    /** @var int Max UTF-8 characters when truncation is enabled */
    private $maxStringLength;

    /**
     * @param array $extraPatterns Additional key substrings (case/separator-insensitive) to redact
     * @param int $maxDepth
     * @param int $maxStringLength Max UTF-8 characters
     */
    public function __construct(
        array $extraPatterns = [],
        $maxDepth = self::DEFAULT_MAX_DEPTH,
        $maxStringLength = self::DEFAULT_MAX_STRING_LEN
    ) {
        $defaults = [
            'password',
            'passwd',
            'pwd',
            'secret',
            'token',
            'apikey',
            'privatekey',
            'authorization',
            'cookie',
            'sessionid',
            'credential',
            'accesskey',
            'signkey',
        ];
        $merged = [];
        foreach (array_merge($defaults, $extraPatterns) as $p) {
            if (is_string($p)) {
                $norm = self::normalizeKeyName($p);
                if ($norm !== '' && !in_array($norm, $merged, true)) {
                    $merged[] = $norm;
                }
            }
        }
        $this->sensitivePatterns = $merged;
        $this->maxDepth = max(1, (int)$maxDepth);
        $this->maxStringLength = max(64, (int)$maxStringLength);
    }

    /**
     * Redact any value (array, scalar, null, object) into a JSON-safe structure.
     *
     * @param mixed $value
     * @param bool $truncateStrings Set false when comparing full non-sensitive values before diffing
     * @return mixed
     */
    public function redact($value, $truncateStrings = true)
    {
        return $this->walk($value, 0, (bool)$truncateStrings);
    }

    /**
     * Check whether a field key is considered sensitive (case- and separator-insensitive).
     *
     * @param string $key
     * @return bool
     */
    public function isSensitiveKey($key)
    {
        $norm = self::normalizeKeyName((string)$key);
        if ($norm === '') {
            return false;
        }
        foreach ($this->sensitivePatterns as $pattern) {
            if (strpos($norm, $pattern) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sanitize invalid UTF-8 and optionally truncate cleanly on UTF-8 character boundaries.
     *
     * @param string $str
     * @param int $maxChars 0 disables truncation
     * @return string
     */
    public static function sanitizeUtf8String($str, $maxChars = 0)
    {
        $str = (string)$str;
        if (preg_match('//u', $str) !== 1) {
            if (function_exists('mb_convert_encoding')) {
                $str = (string)mb_convert_encoding($str, 'UTF-8', 'UTF-8');
            }
            if (preg_match('//u', $str) !== 1) {
                $cleaned = @iconv('UTF-8', 'UTF-8//IGNORE', $str);
                $str = is_string($cleaned) && preg_match('//u', $cleaned) === 1
                    ? $cleaned
                    : '[BINARY:' . strlen($str) . 'B]';
            }
        }
        if ($maxChars > 0) {
            $charLen = self::utf8Length($str);
            if ($charLen > $maxChars) {
                return self::utf8Substr($str, $maxChars) . '...[TRUNCATED]';
            }
        }
        return $str;
    }

    /**
     * Count UTF-8 characters without requiring mbstring.
     *
     * @param string $str
     * @return int
     */
    public static function utf8Length($str)
    {
        if (function_exists('mb_strlen')) {
            return (int)mb_strlen($str, 'UTF-8');
        }
        $count = preg_match_all('/./us', $str, $m);
        return $count !== false ? (int)$count : strlen($str);
    }

    /**
     * Slice the first $length UTF-8 characters without cutting multi-byte codepoints.
     *
     * @param string $str
     * @param int $length
     * @return string
     */
    public static function utf8Substr($str, $length)
    {
        $length = max(0, (int)$length);
        if ($length === 0) {
            return '';
        }
        if (function_exists('mb_substr')) {
            return (string)mb_substr($str, 0, $length, 'UTF-8');
        }
        if (preg_match('/^.{0,' . $length . '}/us', $str, $m) === 1) {
            return $m[0];
        }
        return substr($str, 0, $length);
    }

    private static function normalizeKeyName($key)
    {
        $clean = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string)$key)));
        return is_string($clean) ? $clean : '';
    }

    private function walk($value, $depth, $truncateStrings)
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (is_nan($value) || is_infinite($value)) ? null : $value;
        }
        if (is_string($value)) {
            return self::sanitizeUtf8String($value, $truncateStrings ? $this->maxStringLength : 0);
        }
        if ($depth >= $this->maxDepth) {
            return '[TRUNCATED_DEPTH]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $safeKey = is_string($k) ? self::sanitizeUtf8String($k, 256) : $k;
                if (is_string($safeKey) && $this->isSensitiveKey($safeKey)) {
                    $out[$safeKey] = self::MASK;
                    continue;
                }
                $out[$safeKey] = $this->walk($v, $depth + 1, $truncateStrings);
            }
            return $out;
        }
        if (is_object($value)) {
            if ($value instanceof \JsonSerializable) {
                return $this->walk($value->jsonSerialize(), $depth + 1, $truncateStrings);
            }
            if (method_exists($value, 'toArray')) {
                return $this->walk($value->toArray(), $depth + 1, $truncateStrings);
            }
            return '[OBJECT:' . get_class($value) . ']';
        }
        return '[UNSERIALIZABLE]';
    }
}
