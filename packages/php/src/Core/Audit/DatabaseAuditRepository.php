<?php

namespace Plinth\DeckCore\Core\Audit;

use Plinth\DeckCore\Core\Support\InputGuard;
use Plinth\DeckCore\Core\Database\ConnectionInterface;

/**
 * Append-only database repository for flowdesk_audit_log working on any ConnectionInterface.
 *
 * Guarantees:
 * - Persistence-layer redaction fallback even when callers invoke append() directly.
 * - Strict UTF-8 character validation for identifiers (rejects overlong keys instead of truncating).
 * - Strict calendar datetime validation for crtime, from/to filters, and purgeBefore().
 * - Overflow-safe positive integer validation for id, page, pageSize, and maxRows.
 * - Case-sensitive node_key isolation including safe retention cleanup in purgeBefore().
 */
class DatabaseAuditRepository implements AuditRepositoryInterface
{
    const MAX_PAGE = 1000000;
    const MAX_PAGE_SIZE = 200;
    const MAX_EXPORT_ROWS = 10000;

    /** @var ConnectionInterface */
    private $db;
    /** @var string */
    private $table;
    /** @var AuditRedactor */
    private $redactor;

    /**
     * Bind the audit table and optional sensitive-field redactor.
     *
     * @param ConnectionInterface $db
     * @param string $table
     * @param AuditRedactor|null $redactor
     * @return void
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function __construct(
        ConnectionInterface $db,
        $table = 'deckcore_audit_log',
        ?AuditRedactor $redactor = null
    ) {
        $this->db = $db;
        $t = self::requireOptionalString($table, 'table');
        $this->table = $t !== '' ? $t : 'deckcore_audit_log';
        $this->redactor = $redactor !== null ? $redactor : new AuditRedactor();
    }

    /**
     * Append an audit event after validation, redaction and JSON encoding.
     *
     * @param array $entry Node, category, action, result and optional before/after/diff/meta.
     * @return array Normalized persisted audit record, including its id.
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function append(array $entry)
    {
        $node = self::normalizeNode(array_key_exists('node_key', $entry) ? $entry['node_key'] : 'default');
        $category = self::requireIdentifierString(array_key_exists('category', $entry) ? $entry['category']
            : 'system', 'category', 64, 'system');
        $action = self::requireIdentifierString(array_key_exists('action', $entry) ? $entry['action'] : '',
            'action', 96, '');
        if ($action === '') {
            throw new \InvalidArgumentException('审计日志缺少 action 字段');
        }
        $targetType = self::requireIdentifierString(array_key_exists('target_type', $entry) ? $entry['target_type']
            : '', 'target_type', 64, '');
        $targetId = self::requireIdentifierString(array_key_exists('target_id', $entry) ? $entry['target_id'] : '',
            'target_id', 120, '');
        $operatorKey = self::requireIdentifierString(array_key_exists('operator_key', $entry)
            ? $entry['operator_key'] : '', 'operator_key', 120, '');
        $operatorIp = self::requireIdentifierString(array_key_exists('operator_ip', $entry) ? $entry['operator_ip']
            : '', 'operator_ip', 64, '');
        $requestId = self::requireIdentifierString(array_key_exists('request_id', $entry) ? $entry['request_id']
            : '', 'request_id', 64, '');
        $httpMethod = strtoupper(self::requireIdentifierString(array_key_exists('http_method', $entry)
            ? $entry['http_method'] : '', 'http_method', 16, ''));
        $httpPath = self::truncateDisplayText(array_key_exists('http_path', $entry) ? $entry['http_path'] : '',
            'http_path', 255);
        $result = self::requireIdentifierString(array_key_exists('result', $entry) ? $entry['result'] : 'success',
            'result', 24, 'success');
        if (!in_array($result, ['success', 'denied', 'failed'], true)) {
            throw new \InvalidArgumentException('审计日志 result 仅支持 success | denied | failed');
        }
        $summary = self::truncateDisplayText(array_key_exists('summary', $entry) ? $entry['summary'] : '',
            'summary', 255);
        $rawCrtime = self::requireOptionalString(array_key_exists('crtime', $entry) ? $entry['crtime'] : '', 'crtime');
        $crtime = $rawCrtime !== '' ? self::parseDatetimeStrict($rawCrtime, 'crtime', false) : date('Y-m-d H:i:s');

        // Persistence-boundary redaction ensures direct append() calls cannot leak raw secrets
        $beforeVal = array_key_exists('before', $entry) && $entry['before'] !== null ? $this->redactor->redact(
            $entry['before'], true) : null;
        $afterVal = array_key_exists('after', $entry) && $entry['after'] !== null ? $this->redactor->redact(
            $entry['after'], true) : null;
        $diffVal = array_key_exists('diff', $entry) && $entry['diff'] !== null ? $this->redactor->redact(
            $entry['diff'], true) : null;
        $metaVal = array_key_exists('meta', $entry) && $entry['meta'] !== null ? $this->redactor->redact(
            $entry['meta'], true) : null;

        $beforeJson = self::encodeNullableJson($beforeVal, 'before');
        $afterJson = self::encodeNullableJson($afterVal, 'after');
        $diffJson = self::encodeNullableJson($diffVal, 'diff');
        $metaJson = self::encodeNullableJson($metaVal, 'meta');

        $record = [
            'node_key' => $node,
            'category' => $category,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'operator_key' => $operatorKey,
            'operator_ip' => $operatorIp,
            'request_id' => $requestId,
            'http_method' => $httpMethod,
            'http_path' => $httpPath,
            'result' => $result,
            'summary' => $summary,
            'before_json' => $beforeJson,
            'after_json' => $afterJson,
            'diff_json' => $diffJson,
            'meta_json' => $metaJson,
            'crtime' => $crtime,
        ];

        $id = $this->db->table($this->table)->insertGetId($record);
        $record['id'] = $id;
        return $this->normalizeRow($record);
    }

    /**
     * Find one audit record scoped to an exact normalized node.
     *
     * @param mixed $id
     * @param mixed $nodeKey
     * @return array|null
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function findById($id, $nodeKey = 'default')
    {
        $node = self::normalizeNode($nodeKey);
        $idInt = self::parsePositiveInt($id, 'id', PHP_INT_MAX);
        $rows = $this->db->table($this->table)
            ->where('id', $idInt)
            ->where('node_key', $node)
            ->select();
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowNode = isset($row['node_key']) ? (string) $row['node_key'] : '';
            if (hash_equals($node, $rowNode)) {
                return $this->normalizeRow($row);
            }
        }
        return null;
    }

    /**
     * Search audit records with bounded pagination and exact-case filters.
     *
     * @param array $filters Includes page, pageSize and supported audit fields.
     * @param mixed $nodeKey
     * @return array{items:array,total:int,page:int,pageSize:int}
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function search(array $filters = [], $nodeKey = 'default')
    {
        $node = self::normalizeNode($nodeKey);
        $page = (array_key_exists('page', $filters) && $filters['page'] !== null && $filters['page'] !== '')
            ? self::parsePositiveInt($filters['page'], 'page', self::MAX_PAGE)
            : 1;
        $pageSize = (array_key_exists('pageSize', $filters) && $filters['pageSize'] !== null
            && $filters['pageSize'] !== '')
            ? self::parsePositiveInt($filters['pageSize'], 'pageSize', self::MAX_PAGE_SIZE)
            : 20;

        $exactFilters = $this->extractFilters($filters);
        $countQb = $this->buildFilteredQuery($node, $exactFilters);
        $total = (int) $countQb->count();

        $offset = ($page - 1) * $pageSize;
        $rows = $this->buildFilteredQuery($node, $exactFilters)
            ->order('id', 'desc')
            ->limit($offset, $pageSize)
            ->select();

        $items = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!$this->matchesExactCase($row, $node, $exactFilters)) {
                continue;
            }
            $items[] = $this->normalizeRow($row);
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * Export audit rows within the requested limit and node scope.
     *
     * @param array $filters
     * @param mixed $nodeKey
     * @param mixed $maxRows
     * @return array<int,array>
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function exportRows(array $filters = [], $nodeKey = 'default', $maxRows = 5000)
    {
        $node = self::normalizeNode($nodeKey);
        $limit = self::parsePositiveInt($maxRows, 'maxRows', self::MAX_EXPORT_ROWS);
        $exactFilters = $this->extractFilters($filters);
        $rows = $this->buildFilteredQuery($node, $exactFilters)
            ->order('id', 'desc')
            ->limit(0, $limit)
            ->select();
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!$this->matchesExactCase($row, $node, $exactFilters)) {
                continue;
            }
            $out[] = $this->normalizeRow($row);
        }
        return $out;
    }

    /**
     * Delete audit rows before the validated cutoff in the exact node scope.
     *
     * @param mixed $cutoffDatetime
     * @param mixed $nodeKey
     * @return int Deleted row count.
     * @throws \InvalidArgumentException When input validation fails.
     */
    public function purgeBefore($cutoffDatetime, $nodeKey = 'default')
    {
        $node = self::normalizeNode($nodeKey);
        $cutoff = self::parseDatetimeStrict($cutoffDatetime, 'cutoffDatetime', false);

        // Keyset traversal advances past case-insensitive collation neighbours without deleting them.
        $lastId = 0;
        $deleted = 0;
        while (true) {
            $rows = $this->db->table($this->table)
                ->field(['id', 'node_key'])
                ->where('node_key', $node)
                ->where('crtime', '<', $cutoff)
                ->where('id', '>', $lastId)
                ->order('id', 'asc')
                ->limit(0, 500)
                ->select();
            if (empty($rows)) {
                break;
            }
            $ids = [];
            foreach ($rows as $row) {
                $lastId = max($lastId, (int) $row['id']);
                if (isset($row['node_key']) && hash_equals($node, (string) $row['node_key'])) {
                    $ids[] = (int) $row['id'];
                }
            }
            if (!empty($ids)) {
                $deleted += (int) $this->db->table($this->table)->whereIn('id', $ids)->delete();
            }
        }
        return $deleted;
    }

    /**
     * @param array $filters
     * @return array
     */
    private function extractFilters(array $filters)
    {
        $out = [];
        foreach (['category', 'action', 'operator_key', 'target_type', 'target_id', 'result', 'request_id'] as $k) {
            if (array_key_exists($k, $filters) && $filters[$k] !== null && $filters[$k] !== '') {
                $out[$k] = self::requireOptionalString($filters[$k], $k);
            }
        }
        if (isset($filters['keyword']) && $filters['keyword'] !== '') {
            $out['keyword'] = self::requireIdentifierString($filters['keyword'], 'keyword', 120, '');
        }
        if (isset($out['result']) && !in_array($out['result'], ['success', 'denied', 'failed'], true)) {
            throw new \InvalidArgumentException('筛选参数 result 仅支持 success | denied | failed');
        }
        if (array_key_exists('from', $filters) && $filters['from'] !== null && $filters['from'] !== '') {
            $out['from'] = self::parseDatetimeStrict($filters['from'], 'from', false);
        }
        if (array_key_exists('to', $filters) && $filters['to'] !== null && $filters['to'] !== '') {
            $out['to'] = self::parseDatetimeStrict($filters['to'], 'to', true);
        }
        if (isset($out['from']) && isset($out['to']) && strcmp($out['from'], $out['to']) > 0) {
            throw new \InvalidArgumentException('时间范围无效：from 不能晚于 to');
        }
        return $out;
    }

    /**
     * @param string $node
     * @param array $filters
     * @return \Plinth\DeckCore\Core\Database\QueryBuilderInterface
     */
    private function buildFilteredQuery($node, array $filters)
    {
        $qb = $this->db->table($this->table)->where('node_key', $node);
        foreach (['category', 'action', 'operator_key', 'target_type', 'target_id', 'result', 'request_id'] as $col) {
            if (isset($filters[$col]) && $filters[$col] !== '') {
                $qb->where($col, $filters[$col]);
            }
        }
        if (isset($filters['keyword']) && $filters['keyword'] !== '') {
            // Explicit ESCAPE avoids backend-specific backslash defaults and treats wildcard input literally.
            $like = '%' . strtr($filters['keyword'], ['!' => '!!', '%' => '!%', '_' => '!_', '\\' => '!\\']) . '%';
            $parts = [];
            $bindings = [];
            foreach (['summary', 'target_id', 'target_type', 'operator_key', 'http_path', 'action'] as $field) {
                $parts[] = $field . " LIKE ? ESCAPE '!'";
                $bindings[] = $like;
            }
            $qb->whereRaw('(' . implode(' OR ', $parts) . ')', $bindings);
        }
        if (isset($filters['from']) && $filters['from'] !== '') {
            $qb->where('crtime', '>=', $filters['from']);
        }
        if (isset($filters['to']) && $filters['to'] !== '') {
            $qb->where('crtime', '<=', $filters['to']);
        }
        return $qb;
    }

    /**
     * @param array $row
     * @param string $node
     * @param array $filters
     * @return bool
     */
    private function matchesExactCase(array $row, $node, array $filters)
    {
        $rowNode = isset($row['node_key']) ? (string) $row['node_key'] : '';
        if (!hash_equals($node, $rowNode)) {
            return false;
        }
        if (isset($filters['operator_key']) && $filters['operator_key'] !== '') {
            $rowOp = isset($row['operator_key']) ? (string) $row['operator_key'] : '';
            if (!hash_equals($filters['operator_key'], $rowOp)) {
                return false;
            }
        }
        if (isset($filters['target_id']) && $filters['target_id'] !== '') {
            $rowTid = isset($row['target_id']) ? (string) $row['target_id'] : '';
            if (!hash_equals($filters['target_id'], $rowTid)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array $row
     * @return array
     */
    private function normalizeRow(array $row)
    {
        return [
            'id' => isset($row['id']) ? (int) $row['id'] : 0,
            'node_key' => isset($row['node_key']) ? (string) $row['node_key'] : 'default',
            'category' => isset($row['category']) ? (string) $row['category'] : 'system',
            'action' => isset($row['action']) ? (string) $row['action'] : '',
            'target_type' => isset($row['target_type']) ? (string) $row['target_type'] : '',
            'target_id' => isset($row['target_id']) ? (string) $row['target_id'] : '',
            'operator_key' => isset($row['operator_key']) ? (string) $row['operator_key'] : '',
            'operator_ip' => isset($row['operator_ip']) ? (string) $row['operator_ip'] : '',
            'request_id' => isset($row['request_id']) ? (string) $row['request_id'] : '',
            'http_method' => isset($row['http_method']) ? (string) $row['http_method'] : '',
            'http_path' => isset($row['http_path']) ? (string) $row['http_path'] : '',
            'result' => isset($row['result']) ? (string) $row['result'] : 'success',
            'summary' => isset($row['summary']) ? (string) $row['summary'] : '',
            'before' => self::decodeNullableJson(isset($row['before_json']) ? $row['before_json'] : null),
            'after' => self::decodeNullableJson(isset($row['after_json']) ? $row['after_json'] : null),
            'diff' => self::decodeNullableJson(isset($row['diff_json']) ? $row['diff_json'] : null),
            'meta' => self::decodeNullableJson(isset($row['meta_json']) ? $row['meta_json'] : null),
            'crtime' => isset($row['crtime']) ? (string) $row['crtime'] : '',
        ];
    }

    /**
     * @param mixed $value
     * @param string $fieldName
     * @return string|null
     */
    private static function encodeNullableJson($value, $fieldName)
    {
        if ($value === null) {
            return null;
        }
        try {
            return InputGuard::encodeJsonStrict($value, $fieldName);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('审计' . $e->getMessage());
        }
    }

    /**
     * @param string $raw
     * @return array|null
     */
    private static function decodeNullableJson($raw)
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        return $decoded;
    }

    /**
     * @param string $nodeKey
     * @return string
     */
    private static function normalizeNode($nodeKey)
    {
        return InputGuard::normalizeNodeKey($nodeKey);
    }

    /**
     * @param mixed $value
     * @param string $fieldName
     * @return string
     */
    private static function requireOptionalString($value, $fieldName)
    {
        return InputGuard::requireOptionalString($value, $fieldName);
    }

    /**
     * @param mixed $value
     * @param string $fieldName
     * @param int $maxChars
     * @param string $default
     * @return string
     */
    private static function requireIdentifierString($value, $fieldName, $maxChars, $default)
    {
        $str = self::requireOptionalString($value, $fieldName);
        if ($str === '') {
            return $default;
        }
        if (preg_match('//u', $str) !== 1) {
            throw new \InvalidArgumentException('参数 ' . $fieldName . ' 包含非法 UTF-8 字符');
        }
        if (AuditRedactor::utf8Length($str) > $maxChars) {
            throw new \InvalidArgumentException('参数 ' . $fieldName . ' 长度超过上限 ' . $maxChars . ' 字符');
        }
        return $str;
    }

    /**
     * @param mixed $value
     * @param string $fieldName
     * @param int $maxChars
     * @return string
     */
    private static function truncateDisplayText($value, $fieldName, $maxChars)
    {
        $str = self::requireOptionalString($value, $fieldName);
        if ($str === '') {
            return '';
        }
        $safe = AuditRedactor::sanitizeUtf8String($str, 0);
        if (AuditRedactor::utf8Length($safe) > $maxChars) {
            return AuditRedactor::utf8Substr($safe, $maxChars);
        }
        return $safe;
    }

    /**
     * @param mixed $value
     * @param string $fieldName
     * @param bool $isUpperDateBound
     * @return string
     */
    private static function parseDatetimeStrict($value, $fieldName, $isUpperDateBound)
    {
        $raw = self::requireOptionalString($value, $fieldName);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $raw .= $isUpperDateBound ? ' 23:59:59' : ' 00:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw) !== 1) {
            throw new \InvalidArgumentException('时间参数 ' . $fieldName . ' 格式无效，应为 YYYY-MM-DD 或 YYYY-MM-DD HH:MM:SS');
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw);
        $errors = \DateTimeImmutable::getLastErrors();
        $hasErrors = is_array($errors) && (((int) $errors['warning_count']) > 0 || ((int) $errors['error_count']) > 0);
        if (!$dt instanceof \DateTimeImmutable || $hasErrors || $dt->format('Y-m-d H:i:s') !== $raw) {
            throw new \InvalidArgumentException('时间参数 ' . $fieldName . ' 不是合法的日历日期时间: ' . $raw);
        }
        return $raw;
    }

    /**
     * @param mixed $value
     * @param string $fieldName
     * @param int $maxValue
     * @return int
     */
    private static function parsePositiveInt($value, $fieldName, $maxValue)
    {
        return InputGuard::parsePositiveInt($value, $fieldName, $maxValue);
    }
}
