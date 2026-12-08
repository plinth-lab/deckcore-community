<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Auth\SessionStoreInterface;

use Plinth\DeckCore\Core\Access\AccessDecisionService;
use Plinth\DeckCore\Core\Audit\AuditRepositoryInterface;
use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;

/**
 * Framework-agnostic HTTP handler for DeckCore global audit log search, inspection, and CSV/NDJSON export.
 *
 * Fail-closed by default: requires 'audit:view' (or 'audit:export' for export) capability
 * via AccessDecisionService or an explicit $authorizer callable; NDJSON requires 'audit:read'.
 */
class AuditHandler
{
    /** @var SessionStoreInterface|null */
    private $writeSession;
    /** @var array */
    private $writeGuardOptions;
    /** @var int */
    private $minRetentionDays;
    /** @var int|null */
    private $legalHoldUntil;
    /** @var callable|null */
    private $legalHoldProvider;
    /** @var AuditRepositoryInterface */
    private $repo;
    /** @var AccessDecisionService|null */
    private $decision;
    /** @var callable|null */
    private $authorizer;
    /** @var ApiEndpointExecutor */
    private $executor;
    /** @var string */
    private $defaultNodeKey;

    /**
     * @param AuditRepositoryInterface $repo
     * @param AccessDecisionService|null $decision
     * @param callable|null $authorizer Optional fn(string $operator, string $capability, RequestContext $request): bool
     * @param ApiEndpointExecutor|null $executor
     * @param string $defaultNodeKey Default node_key when request omits node_key
     * @param SessionStoreInterface|null $writeSession Shared authentication session.
     * @param array $writeGuardOptions Origin allowlist and CSRF enforcement options.
     * @param array $options minRetentionDays (default 30), legalHoldUntil (ISO date or timestamp),
     *     legalHoldProvider callable(RequestContext): int|string|null reading persisted, externally reviewed holds.
     * @return void
     * @throws \InvalidArgumentException When retention configuration is invalid.
     */
    public function __construct(
        AuditRepositoryInterface $repo,
        ?AccessDecisionService $decision = null,
        ?callable $authorizer = null,
        ?ApiEndpointExecutor $executor = null,
        $defaultNodeKey = 'default',
        ?SessionStoreInterface $writeSession = null,
        array $writeGuardOptions = [],
        array $options = []
    ) {
        $this->writeSession = $writeSession;
        $this->writeGuardOptions = $writeGuardOptions;
        $days = $options['minRetentionDays'] ?? 30;
        if (!is_int($days) || $days < 0) {
            throw new \InvalidArgumentException('minRetentionDays must be a non-negative integer');
        }
        $provider = $options['legalHoldProvider'] ?? null;
        if ($provider !== null && !is_callable($provider)) {
            throw new \InvalidArgumentException('legalHoldProvider must be callable');
        }
        $this->minRetentionDays = $days;
        $this->legalHoldUntil = self::parseLegalHold($options['legalHoldUntil'] ?? null);
        $this->legalHoldProvider = $provider;
        $this->repo = $repo;
        $this->decision = $decision;
        $this->authorizer = $authorizer;
        $this->executor = $executor !== null ? $executor : new ApiEndpointExecutor();
        $dn = trim((string) $defaultNodeKey);
        $this->defaultNodeKey = $dn !== '' ? $dn : 'default';
    }

    /**
     * Register audit log endpoints onto HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $prefix
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $prefix = '/api/flowdesk/audit')
    {
        $base = rtrim((string) $prefix, '/');
        $self = $this;

        $dispatcher->add('GET', $base . '/logs', function (RequestContext $req) use ($self) {
            return $self->listLogs($req);
        });
        $dispatcher->add('POST', $base . '/logs/purge', function (RequestContext $req) use ($self) {
            return $self->purgeLogs($req);
        });
        $dispatcher->add('GET', $base . '/logs/detail', function (RequestContext $req) use ($self) {
            return $self->detail($req);
        });
        $dispatcher->add('GET', $base . '/logs/export', function (RequestContext $req) use ($self) {
            return $self->exportCsv($req);
        });
        $dispatcher->add('GET', $base . '/export', function (RequestContext $req) use ($self) {
            return $self->exportNdjson($req);
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function listLogs(RequestContext $request)
    {
        return $this->runAuthorized($request, 'audit:view', function () use ($request) {
            $nodeKey = $this->nodeKey($request);
            $filters = $this->extractQueryFilters($request);
            return $this->repo->search($filters, $nodeKey);
        });
    }

    /**
     * Purge retained logs with a separately authorized capability and an exact calendar cutoff.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function purgeLogs(RequestContext $request)
    {
        return $this->runAuthorized($request, 'audit:purge', function () use ($request) {
            $before = self::requireScalarString($request->input('before', ''), 'before');
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $before);
            $errors = \DateTimeImmutable::getLastErrors();
            if (!$date || (is_array($errors) && ($errors['warning_count'] || $errors['error_count']))
                || $date->format('Y-m-d H:i:s') !== $before
            ) {
                throw new \InvalidArgumentException('before 必须为合法的 Y-m-d H:i:s 日期时间');
            }
            $now = time();
            // purgeBefore has no lower bound: every cutoff can delete rows within the held history.
            // Release the hold explicitly before bulk pruning; moving the cutoff cannot bypass it.
            // Resolve durable approval state for every purge, rather than caching a released hold in a handler.
            $dynamicHold = $this->legalHoldProvider !== null
                ? self::parseLegalHold(call_user_func($this->legalHoldProvider, $request)) : null;
            if ($this->legalHoldUntil !== null || $dynamicHold !== null) {
                throw new DeckCoreApiException(
                    'AUDIT_LEGAL_HOLD_ACTIVE', 'Audit legal hold protects this period.', 422
                );
            }
            if ($date->getTimestamp() > $now - $this->minRetentionDays * 86400) {
                throw new DeckCoreApiException(
                    'AUDIT_RETENTION_PROTECTED', 'Audit minimum retention protects this period.', 422
                );
            }
            $node = $this->nodeKey($request);
            return [
                'deleted' => $this->repo->purgeBefore($before, $node),
                'before' => $before,
                'node_key' => $node,
            ];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function detail(RequestContext $request)
    {
        return $this->runAuthorized($request, 'audit:view', function () use ($request) {
            $nodeKey = $this->nodeKey($request);
            $id = self::requireScalarString($request->input('id', ''), 'id');
            $item = $this->repo->findById($id, $nodeKey);
            if ($item === null) {
                throw new DeckCoreApiException('NOT_FOUND', '审计日志记录不存在', 404);
            }
            return ['item' => $item];
        });
    }

    /**
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function exportCsv(RequestContext $request)
    {
        return $this->runAuthorized($request, 'audit:export', function () use ($request) {
            $nodeKey = $this->nodeKey($request);
            $filters = $this->extractQueryFilters($request);
            $maxRows = $this->exportLimit($request);
            $rows = $this->repo->exportRows($filters, $nodeKey, $maxRows);

            // UTF-8 BOM + strict RFC 4180 CSV (double-quote doubling, no backslash escaping)
            $lines = [];
            $lines[] = self::encodeCsvRow([
                'id',
                'crtime',
                'node_key',
                'category',
                'action',
                'result',
                'operator_key',
                'operator_ip',
                'target_type',
                'target_id',
                'http_method',
                'http_path',
                'request_id',
                'summary',
            ]);

            foreach ($rows as $row) {
                $lines[] = self::encodeCsvRow([
                    self::sanitizeCsvCell(isset($row['id']) ? $row['id'] : ''),
                    self::sanitizeCsvCell(isset($row['crtime']) ? $row['crtime'] : ''),
                    self::sanitizeCsvCell(isset($row['node_key']) ? $row['node_key'] : ''),
                    self::sanitizeCsvCell(isset($row['category']) ? $row['category'] : ''),
                    self::sanitizeCsvCell(isset($row['action']) ? $row['action'] : ''),
                    self::sanitizeCsvCell(isset($row['result']) ? $row['result'] : ''),
                    self::sanitizeCsvCell(isset($row['operator_key']) ? $row['operator_key'] : ''),
                    self::sanitizeCsvCell(isset($row['operator_ip']) ? $row['operator_ip'] : ''),
                    self::sanitizeCsvCell(isset($row['target_type']) ? $row['target_type'] : ''),
                    self::sanitizeCsvCell(isset($row['target_id']) ? $row['target_id'] : ''),
                    self::sanitizeCsvCell(isset($row['http_method']) ? $row['http_method'] : ''),
                    self::sanitizeCsvCell(isset($row['http_path']) ? $row['http_path'] : ''),
                    self::sanitizeCsvCell(isset($row['request_id']) ? $row['request_id'] : ''),
                    self::sanitizeCsvCell(isset($row['summary']) ? $row['summary'] : ''),
                ]);
            }
            $csv = "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";

            $filename = 'flowdesk_audit_' . date('Ymd_His') . '.csv';
            return ResponseSpec::raw($csv, 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        });
    }

    /**
     * Export node-scoped audit records as UTF-8 NDJSON for SIEM/WORM ingestion.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function exportNdjson(RequestContext $request)
    {
        return $this->runAuthorized($request, 'audit:read', function () use ($request) {
            $rows = $this->repo->exportRows(
                $this->extractQueryFilters($request), $this->nodeKey($request), $this->exportLimit($request)
            );
            $lines = [];
            foreach ($rows as $row) {
                $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                // Never return a successful but incomplete archive when an entry cannot be encoded.
                if ($line === false) {
                    throw new \RuntimeException('Audit entry cannot be encoded as NDJSON');
                }
                $lines[] = $line;
            }
            return ResponseSpec::raw($lines ? implode("\n", $lines) . "\n" : '', 200, [
                'Content-Type' => 'application/x-ndjson; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="flowdesk_audit_' . date('Ymd_His') . '.ndjson"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        });
    }

    /** Validate the bounded export size shared by CSV and NDJSON. */
    private function exportLimit(RequestContext $request)
    {
        $maxRows = 5000;
        $rawLimit = $request->input('limit', null);
        if ($rawLimit !== null && $rawLimit !== '') {
            $limStr = self::optionalScalarString($rawLimit, 'limit');
            if (preg_match('/^[1-9][0-9]*$/', $limStr) !== 1 || strlen($limStr) > 5 || (int) $limStr > 5000) {
                throw new \InvalidArgumentException('参数 limit 必须为 1 ~ 5000 的正整数');
            }
            $maxRows = (int) $limStr;
        }
        return $maxRows;
    }

    /** Normalize configured and dynamically persisted holds; invalid data prevents destructive purges. */
    private static function parseLegalHold($hold)
    {
        if (is_string($hold)) {
            $iso = '/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?$/D';
            if (preg_match($iso, $hold) !== 1) {
                throw new \InvalidArgumentException('legalHoldUntil must be an ISO date or Unix timestamp');
            }
            $date = new \DateTimeImmutable($hold);
            $errors = \DateTimeImmutable::getLastErrors();
            if (is_array($errors) && ($errors['warning_count'] || $errors['error_count'])) {
                throw new \InvalidArgumentException('legalHoldUntil must be a valid calendar date');
            }
            $hold = $date->getTimestamp();
        }
        if ($hold !== null && (!is_int($hold) || $hold < 0)) {
            throw new \InvalidArgumentException('legalHoldUntil must be an ISO date or Unix timestamp');
        }
        return $hold;
    }

    /**
     * Encode a single row using strict RFC 4180 double-quote escaping (portable across PHP 7.2 ~ 8.5).
     *
     * @param array $fields
     * @return string
     */
    public static function encodeCsvRow(array $fields)
    {
        $encoded = [];
        foreach ($fields as $field) {
            $str = is_scalar($field) ? (string) $field : '';
            if (strpos($str, '"') !== false || strpos($str, ',') !== false || strpos($str, "\n") !== false
                || strpos($str, "\r") !== false) {
                $encoded[] = '"' . str_replace('"', '""', $str) . '"';
            } else {
                $encoded[] = $str;
            }
        }
        return implode(',', $encoded);
    }

    /**
     * Neutralize spreadsheet formula injection (=, +, -, @, tab, CR) on CSV export.
     *
     * @param mixed $value
     * @return string
     */
    public static function sanitizeCsvCell($value)
    {
        $str = is_scalar($value) ? (string) $value : '';
        if ($str === '') {
            return '';
        }
        $first = $str[0];
        if ($first === '=' || $first === '+' || $first === '-' || $first === '@' || $first === "\t"
            || $first === "\r") {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * @param RequestContext $request
     * @param string $capability
     * @param callable $action
     * @return ResponseSpec
     */
    private function runAuthorized(RequestContext $request, $capability, callable $action)
    {
        return $this->executor->run(function () use ($request, $capability, $action) {
            WriteOriginGuard::assertWriteAllowed($request, $this->writeSession, $this->writeGuardOptions);
            $this->assertAuthorized($request, $capability);
            return call_user_func($action);
        }, [
            'logPrefix' => 'DeckCore Audit API',
            'requestUri' => $request->path(),
        ]);
    }

    /**
     * @param RequestContext $request
     * @param string $capability
     * @return void
     */
    private function assertAuthorized(RequestContext $request, $capability)
    {
        $operator = $this->operatorKey();
        if ($this->authorizer !== null) {
            if (call_user_func($this->authorizer, $operator, (string) $capability, $request) === true) {
                return;
            }
            throw new DeckCoreApiException('FORBIDDEN', '当前账号没有审计日志访问权限', 403);
        }
        if ($operator !== '' && $this->decision !== null && $this->decision->can($operator, (string) $capability,
            $this->nodeKey($request))) {
            return;
        }
        throw new DeckCoreApiException('FORBIDDEN', '当前账号没有审计日志访问权限', 403);
    }

    /**
     * @param RequestContext $request
     * @return array
     */
    private function extractQueryFilters(RequestContext $request)
    {
        $filters = [];
        foreach ([
            'category', 'action', 'operator_key', 'target_type', 'target_id', 'result', 'request_id',
            'from', 'to', 'page', 'pageSize', 'keyword',
        ] as $field) {
            $val = $request->input($field, null);
            if ($val !== null && $val !== '') {
                $filters[$field] = self::optionalScalarString($val, $field);
            }
        }
        return $filters;
    }

    /**
     * @return string
     */
    private function operatorKey()
    {
        $subject = CurrentSubject::get();
        foreach (['subjectKey', 'aucUsername', 'userName', 'userId'] as $field) {
            if (isset($subject[$field]) && is_scalar($subject[$field]) && !is_bool($subject[$field])) {
                $val = trim((string) $subject[$field]);
                if ($val !== '') {
                    return $val;
                }
            }
        }
        return '';
    }

    /**
     * @param RequestContext $request
     * @return string
     */
    private function nodeKey(RequestContext $request)
    {
        $node = self::optionalScalarString($request->input('node_key', $this->defaultNodeKey), 'node_key');
        return $node !== '' ? $node : $this->defaultNodeKey;
    }

    /**
     * @param mixed $value
     * @param string $field
     * @return string
     */
    private static function requireScalarString($value, $field)
    {
        $normalized = self::optionalScalarString($value, $field);
        if ($normalized === '') {
            throw new \InvalidArgumentException('缺少 ' . $field . ' 参数');
        }
        return $normalized;
    }

    /**
     * @param mixed $value
     * @param string $field
     * @return string
     */
    private static function optionalScalarString($value, $field)
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException('参数 ' . $field . ' 必须为字符串');
        }
        return trim((string) $value);
    }
}
