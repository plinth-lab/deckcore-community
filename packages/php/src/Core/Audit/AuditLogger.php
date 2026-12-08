<?php

namespace Plinth\DeckCore\Core\Audit;

use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Http\RequestContext;

/**
 * High-level global audit logger with automatic redaction, diffing, and subject/request capture.
 */
class AuditLogger
{
    /** @var AuditRepositoryInterface */
    private $repo;
    /** @var AuditRedactor */
    private $redactor;
    /** @var AuditDiffBuilder */
    private $diffBuilder;
    /** @var string */
    private $defaultNodeKey;
    /** @var bool */
    private $failSilently;

    public function __construct(
        AuditRepositoryInterface $repo,
        ?AuditRedactor $redactor = null,
        ?AuditDiffBuilder $diffBuilder = null,
        $defaultNodeKey = 'default',
        $failSilently = false
    ) {
        $this->repo = $repo;
        $this->redactor = $redactor !== null ? $redactor : new AuditRedactor();
        $this->diffBuilder = $diffBuilder !== null ? $diffBuilder : new AuditDiffBuilder($this->redactor);
        $this->defaultNodeKey = trim((string)$defaultNodeKey) !== '' ? trim((string)$defaultNodeKey) : 'default';
        $this->failSilently = (bool)$failSilently;
    }

    /**
     * Record a structured audit event with automatic sensitive-field redaction and diff generation.
     *
     * @param array $event Keys: category, action, target_type, target_id, operator_key, operator_ip,
     *                     request_id, http_method, http_path, result, summary, before, after, meta, node_key
     * @param RequestContext|null $request Optional HTTP request for automatic method/path/IP/trace capture
     * @return array|null Persisted audit record (or null when failSilently=true and persistence fails)
     */
    public function record(array $event, ?RequestContext $request = null)
    {
        $rawBefore = isset($event['before']) && is_array($event['before']) ? $event['before'] : null;
        $rawAfter = isset($event['after']) && is_array($event['after']) ? $event['after'] : null;
        $diff = null;
        if ($rawBefore !== null || $rawAfter !== null) {
            $diff = $this->diffBuilder->diff($rawBefore, $rawAfter);
        }
        $before = $rawBefore !== null ? $this->redactor->redact($rawBefore, true) : null;
        $after = $rawAfter !== null ? $this->redactor->redact($rawAfter, true) : null;
        $meta = array_key_exists('meta', $event) && $event['meta'] !== null
            ? $this->redactor->redact($event['meta'], true)
            : null;

        $operatorKey = isset($event['operator_key']) && is_scalar($event['operator_key']) && trim((string)$event['operator_key']) !== ''
            ? trim((string)$event['operator_key'])
            : $this->resolveCurrentOperator();

        $httpMethod = isset($event['http_method']) && is_scalar($event['http_method']) ? (string)$event['http_method'] : '';
        $httpPath = isset($event['http_path']) && is_scalar($event['http_path']) ? (string)$event['http_path'] : '';
        $operatorIp = isset($event['operator_ip']) && is_scalar($event['operator_ip']) ? (string)$event['operator_ip'] : '';
        $requestId = isset($event['request_id']) && is_scalar($event['request_id']) ? (string)$event['request_id'] : '';

        if ($request !== null) {
            if ($httpMethod === '') {
                $httpMethod = $request->method();
            }
            if ($httpPath === '') {
                $httpPath = $request->path();
            }
            if ($requestId === '') {
                $hdrReqId = $request->header('x-request-id', '');
                if (is_string($hdrReqId) && trim($hdrReqId) !== '') {
                    $requestId = trim($hdrReqId);
                }
            }
        }

        $payload = [
            'node_key' => isset($event['node_key']) && is_scalar($event['node_key']) && trim((string)$event['node_key']) !== ''
                ? trim((string)$event['node_key'])
                : $this->defaultNodeKey,
            'category' => isset($event['category']) ? $event['category'] : 'system',
            'action' => isset($event['action']) ? $event['action'] : '',
            'target_type' => isset($event['target_type']) ? $event['target_type'] : '',
            'target_id' => isset($event['target_id']) ? $event['target_id'] : '',
            'operator_key' => $operatorKey,
            'operator_ip' => $operatorIp,
            'request_id' => $requestId,
            'http_method' => $httpMethod,
            'http_path' => $httpPath,
            'result' => isset($event['result']) ? $event['result'] : 'success',
            'summary' => isset($event['summary']) ? $event['summary'] : '',
            'before' => $before,
            'after' => $after,
            'diff' => $diff,
            'meta' => $meta,
        ];

        try {
            return $this->repo->append($payload);
        } catch (\Throwable $e) {
            if ($this->failSilently) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Record an audit event with the success result.
     *
     * @param string $category
     * @param string $action
     * @param array $extra Additional event fields.
     * @param RequestContext|null $request
     * @return array|null Persisted record, or null when configured to suppress persistence errors.
     * @throws \Throwable When persistence fails and failSilently is disabled.
     */
    public function recordSuccess($category, $action, array $extra = [], ?RequestContext $request = null)
    {
        $extra['category'] = $category;
        $extra['action'] = $action;
        $extra['result'] = 'success';
        return $this->record($extra, $request);
    }

    /**
     * Record an audit event with the denied result.
     *
     * @param string $category
     * @param string $action
     * @param array $extra Additional event fields.
     * @param RequestContext|null $request
     * @return array|null Persisted record, or null when configured to suppress persistence errors.
     * @throws \Throwable When persistence fails and failSilently is disabled.
     */
    public function recordDenied($category, $action, array $extra = [], ?RequestContext $request = null)
    {
        $extra['category'] = $category;
        $extra['action'] = $action;
        $extra['result'] = 'denied';
        return $this->record($extra, $request);
    }

    /**
     * Record an audit event with the failed result.
     *
     * @param string $category
     * @param string $action
     * @param array $extra Additional event fields.
     * @param RequestContext|null $request
     * @return array|null Persisted record, or null when configured to suppress persistence errors.
     * @throws \Throwable When persistence fails and failSilently is disabled.
     */
    public function recordFailure($category, $action, array $extra = [], ?RequestContext $request = null)
    {
        $extra['category'] = $category;
        $extra['action'] = $action;
        $extra['result'] = 'failed';
        return $this->record($extra, $request);
    }

    private function resolveCurrentOperator()
    {
        $subject = CurrentSubject::get();
        foreach (['subjectKey', 'aucUsername', 'userName', 'userId'] as $field) {
            if (isset($subject[$field]) && is_scalar($subject[$field]) && trim((string)$subject[$field]) !== '') {
                return trim((string)$subject[$field]);
            }
        }
        return '';
    }
}
