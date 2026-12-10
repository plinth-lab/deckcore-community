<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Response\ChunkedNdjsonEncoder;
use Plinth\DeckCore\Core\Security\DataMaskingGovernance;
use Plinth\DeckCore\Core\Tenant\TenantContext;

/**
 * Runs one complete report query and selects JSON or NDJSON transport afterwards.
 *
 * Optional query caching and field governance are configured through fluent
 * setters so existing host constructors remain source compatible.
 */
class ReportEndpointRunner
{
    /** @var callable|null */
    private static $defaultChunkedResponseFactory = null;

    private $schema;
    private $validator;
    private $chunkSize;
    private $exportLimit;
    private $dataRowLimit;
    /** @var callable|null */
    private $chunkedResponseFactory;
    /** @var ReportQueryCache|null */
    private $queryCache;
    /** @var DataMaskingGovernance|null */
    private $maskingGovernance;
    /** @var callable|null */
    private $roleResolver;
    /** @var callable|null */
    private $cacheScopeResolver;

    public function __construct(
        array $schema,
        ?callable $validator = null,
        $chunkSize = 0,
        $exportLimit = 0,
        $dataRowLimit = 0,
        ?callable $chunkedResponseFactory = null
    ) {
        $this->schema = $schema;
        $this->validator = $validator;
        $this->chunkSize = max(0, (int)$chunkSize);
        $this->exportLimit = max(0, (int)$exportLimit);
        $this->dataRowLimit = max(0, (int)$dataRowLimit);
        $this->chunkedResponseFactory = $chunkedResponseFactory;
        $this->queryCache = null;
        $this->maskingGovernance = null;
        $this->roleResolver = null;
        $this->cacheScopeResolver = null;
    }

    /**
     * Configure a host-level factory for chunked NDJSON responses (e.g. TP5 ChunkedJsonResponse).
     * Pass null to revert to framework-agnostic ResponseSpec::stream().
     *
     * @param callable|null $factory
     * @return void
     */
    public static function setDefaultChunkedResponseFactory(?callable $factory)
    {
        self::$defaultChunkedResponseFactory = $factory;
    }

    /**
     * Enable or disable the short-lived read-only report result cache.
     *
     * @param ReportQueryCache|null $cache
     * @return $this
     */
    public function withQueryCache(?ReportQueryCache $cache)
    {
        $this->queryCache = $cache;
        return $this;
    }

    /**
     * Configure a trusted server-side resolver for the result-cache identity scope.
     *
     * The resolver receives params and schema. Its result is always included in
     * the cache key, while the authenticated subject is also included whenever
     * available so one user can never read another user's cached report result.
     * Pass null to restore the automatic CurrentSubject/TenantContext scope.
     *
     * @param callable|null $resolver
     * @return $this
     */
    public function withCacheScopeResolver(?callable $resolver)
    {
        $this->cacheScopeResolver = $resolver;
        return $this;
    }

    /**
     * Configure column filtering and row masking for every returned result.
     *
     * The resolver receives params and schema and may return one role key or a
     * list of role keys. When omitted, roles are read only from CurrentSubject;
     * the runner fails closed with no roles when the subject has none. A null
     * governance instance clears both settings.
     *
     * @param DataMaskingGovernance|null $governance
     * @param callable|null $roleResolver
     * @return $this
     */
    public function withMaskingGovernance(?DataMaskingGovernance $governance, ?callable $roleResolver = null)
    {
        $this->maskingGovernance = $governance;
        $this->roleResolver = $governance === null ? null : $roleResolver;
        return $this;
    }

    /**
     * Executes reportRows exactly once, lets the Controller decorate its dynamic
     * columns, and only then selects JSON or NDJSON transport.
     *
     * @param mixed $model Report Model exposing reportRows().
     * @param array $params Normalized request values.
     * @param callable|null $resultDecorator Receives and returns the complete result array.
     * @return mixed Complete result array or chunked response object.
     */
    public function data($model, array $params, ?callable $resultDecorator = null)
    {
        $params = $this->prepare($params);
        $params['__fd_all_rows'] = 1;
        unset($params['__fd_report_row_limit']);
        if ($this->dataRowLimit > 0) {
            $params['__fd_report_row_limit'] = $this->dataRowLimit;
        }

        $roleKeys = $this->resolveRoleKeys($params);
        $result = $this->fetchRows($model, $params, $roleKeys);
        if ($resultDecorator) {
            $result = call_user_func($resultDecorator, $result);
            if (!is_array($result)) {
                throw new \LogicException('DeckCore report result decorator must return an array.');
            }
        }
        // Query text is model-internal diagnostic context, not client metadata.
        // Remove only the top-level plan; a declared business column may be named sql.
        unset($result['sql']);
        $result = $this->applyGovernance($result, $params, $roleKeys);
        $result = $this->applyDataRowLimit($result);

        if ($this->chunkSize > 0 && !empty($params['__fd_chunked'])) {
            $factory = $this->chunkedResponseFactory !== null
                ? $this->chunkedResponseFactory
                : self::$defaultChunkedResponseFactory;
            if ($factory !== null) {
                return call_user_func($factory, $result, $this->chunkSize);
            }
            return ChunkedNdjsonEncoder::toResponseSpec($result, $this->chunkSize);
        }
        return $result;
    }

    /** Applies the same validation/filter contract and only adds a bound when explicitly configured. */
    public function exportParams(array $params)
    {
        $params = $this->prepare($params);
        ReportRequestPolicy::validateExportConditions($params, $this->schema);
        $params['__fd_report_export'] = 1;
        $params['__fd_all_rows'] = 1;
        unset($params['page'], $params['pageSize'], $params['__fd_export_limit']);
        if ($this->exportLimit > 0) {
            $params['page'] = 1;
            $params['pageSize'] = $this->exportLimit;
            $params['__fd_export_limit'] = $this->exportLimit;
        }
        return $params;
    }

    /**
     * Execute the report model through the shared DeckCore model contract.
     *
     * @param mixed $model Report Model exposing reportRows().
     * @param array $params Prepared report request values.
     * @return array
     */
    public function rows($model, array $params)
    {
        $roleKeys = $this->resolveRoleKeys($params);
        $result = $this->fetchRows($model, $params, $roleKeys);
        $result = $this->applyGovernance($result, $params, $roleKeys);
        if (!empty($params['__fd_report_export'])) {
            $this->enforceExportRowLimit($result);
        }
        return $result;
    }

    /**
     * Resolve and cache the raw model result once per report/params/role scope.
     *
     * @param mixed $model Report Model exposing reportRows().
     * @param array $params Prepared report request values.
     * @param array $roleKeys Resolved role keys used only for cache isolation.
     * @return array
     */
    private function fetchRows($model, array $params, array $roleKeys)
    {
        if (!is_object($model) || !is_callable([$model, 'reportRows'])) {
            throw new \LogicException('DeckCore report model must provide reportRows().');
        }

        $resolver = function () use ($model, $params) {
            $result = $model->reportRows($params);
            if (!is_array($result)) {
                throw new \LogicException('DeckCore reportRows() must return an array.');
            }
            return $result;
        };

        if ($this->queryCache === null) {
            return call_user_func($resolver);
        }
        $cacheScope = $this->resolveCacheScope($params);
        if ($cacheScope === null) {
            return call_user_func($resolver);
        }

        $result = $this->queryCache->remember(
            'report:' . $this->reportIdentifier(),
            $this->cacheParams($params),
            [
                'roles' => $roleKeys,
                'scope' => $cacheScope,
            ],
            $resolver,
            $params
        );
        if (!is_array($result)) {
            throw new \LogicException('DeckCore report query cache must return an array.');
        }
        return $result;
    }

    /**
     * Apply hidden-column filtering and masked row values before transport.
     *
     * @param array $result Raw model result.
     * @param array $params Prepared request values.
     * @param array $roleKeys Resolved role keys.
     * @return array
     */
    private function applyGovernance(array $result, array $params, array $roleKeys)
    {
        if ($this->maskingGovernance === null) {
            return $result;
        }

        $columns = isset($result['columns']) && is_array($result['columns'])
            ? $result['columns']
            : [];
        $filteredColumns = $this->maskingGovernance->filterColumns($columns, $roleKeys);
        if (isset($result['columns']) && is_array($result['columns'])) {
            $result['columns'] = $filteredColumns;
        }
        $context = [
            'params' => $params,
            'report_key' => $this->reportIdentifier(),
            'export' => !empty($params['__fd_report_export']),
        ];
        if (isset($result['rows']) && is_array($result['rows'])) {
            $result['rows'] = $this->maskingGovernance->applyToRows(
                $result['rows'],
                $filteredColumns,
                $roleKeys,
                $context
            );
        }
        foreach (['sum', 'totals', 'summary'] as $summaryKey) {
            if (isset($result[$summaryKey]) && is_array($result[$summaryKey])) {
                $result[$summaryKey] = $this->applyGovernanceToSummary(
                    $result[$summaryKey],
                    $filteredColumns,
                    $roleKeys,
                    $context
                );
            }
        }
        return $result;
    }

    /**
     * Apply the same hidden/masked policy to single or list-shaped summary rows.
     *
     * @param array $summary
     * @param array $columns
     * @param array $roleKeys
     * @param array $context
     * @return array
     */
    private function applyGovernanceToSummary(array $summary, array $columns, array $roleKeys, array $context)
    {
        if (empty($summary)) {
            return $summary;
        }
        if ($this->isListArray($summary)) {
            $governed = [];
            foreach ($summary as $item) {
                if (!is_array($item)) {
                    $governed[] = $item;
                    continue;
                }
                $rows = $this->maskingGovernance->applyToRows([$item], $columns, $roleKeys, $context);
                $governed[] = $rows[0];
            }
            return $governed;
        }
        $rows = $this->maskingGovernance->applyToRows([$summary], $columns, $roleKeys, $context);
        return $rows[0];
    }

    /** @param array $value @return bool */
    private function isListArray(array $value)
    {
        $expected = 0;
        foreach ($value as $key => $item) {
            if ($key !== $expected) {
                return false;
            }
            $expected++;
        }
        return true;
    }

    /** Slice ordinary data as a final transport cap after decoration and governance. */
    private function applyDataRowLimit(array $result)
    {
        if ($this->dataRowLimit <= 0 || !isset($result['rows']) || !is_array($result['rows'])) {
            return $result;
        }
        if (count($result['rows']) > $this->dataRowLimit) {
            $result['rows'] = array_slice($result['rows'], 0, $this->dataRowLimit);
        }
        return $result;
    }

    /** Reject exports from the shared runner whenever the actual result is oversized. */
    private function enforceExportRowLimit(array $result)
    {
        if ($this->exportLimit <= 0 || !isset($result['rows']) || !is_array($result['rows'])) {
            return;
        }
        if (count($result['rows']) > $this->exportLimit) {
            throw new ReportExportLimitExceeded($this->exportLimit);
        }
    }

    /**
     * Remove cache-control flags from the data key so refresh can overwrite the
     * normal entry instead of creating a second one under a transient key.
     *
     * @param array $params
     * @return array
     */
    private function cacheParams(array $params)
    {
        unset($params['refresh'], $params['bypass_cache']);
        if (isset($params['options']) && is_array($params['options'])) {
            unset($params['options']['refresh'], $params['options']['bypass_cache']);
        }
        return $params;
    }

    /**
     * Return a stable schema-derived identifier without requiring a specific
     * host schema shape. A schema hash is the collision-safe fallback.
     *
     * @return string
     */
    private function reportIdentifier()
    {
        foreach (['key', 'report_key', 'reportKey'] as $key) {
            if (isset($this->schema[$key]) && is_scalar($this->schema[$key])) {
                $value = trim((string)$this->schema[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        $encoded = json_encode($this->schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = serialize($this->schema);
        }
        return 'schema:' . hash('sha256', $encoded);
    }

    /** @param array $params @return array */
    private function resolveRoleKeys(array $params)
    {
        $resolved = null;
        if ($this->roleResolver !== null) {
            $resolved = call_user_func($this->roleResolver, $params, $this->schema);
        } else {
            $subject = CurrentSubject::get();
            $raw = isset($subject['raw']) && is_array($subject['raw']) ? $subject['raw'] : [];
            foreach (['roleKeys', 'roles', 'roleIds'] as $key) {
                if (array_key_exists($key, $subject)) {
                    $resolved = $subject[$key];
                    break;
                }
            }
            if ($resolved === null && array_key_exists('roles', $raw)) {
                $resolved = $raw['roles'];
            }
        }
        return $this->normalizeRoleKeys($resolved);
    }

    /**
     * Build the cache identity scope from the authenticated subject and, when
     * configured, the trusted host resolver. Returning null disables caching
     * rather than risking a shared entry when no safe identity is available.
     *
     * @param array $params
     * @return array|null
     */
    private function resolveCacheScope(array $params)
    {
        $subject = CurrentSubject::get();
        $subjectScope = $this->subjectCacheScope($subject);
        $resolverScope = null;
        if ($this->cacheScopeResolver !== null) {
            $resolverScope = call_user_func($this->cacheScopeResolver, $params, $this->schema);
        }

        if ($resolverScope === null && $subjectScope['id'] === '') {
            return null;
        }

        $scope = ['subject' => $subjectScope];
        if ($this->cacheScopeResolver !== null) {
            $scope['resolver'] = $resolverScope;
        }
        return $scope;
    }

    /** @param mixed $subject @return array */
    private function subjectCacheScope($subject)
    {
        $subject = is_array($subject) ? $subject : [];
        $raw = isset($subject['raw']) && is_array($subject['raw']) ? $subject['raw'] : [];

        $id = $this->firstSubjectText($subject, [
            'subjectKey',
            'id',
            'user_id',
            'userId',
            'uid',
        ]);
        if ($id === '') {
            $id = $this->firstSubjectText($raw, [
                'subjectKey',
                'id',
                'user_id',
                'userId',
                'uid',
                'user_name',
                'username',
                'userName',
            ]);
        }

        $tenantId = $this->firstSubjectText($subject, ['tenant_id', 'tenantId']);
        if ($tenantId === '') {
            $tenantId = $this->firstSubjectText($raw, ['tenant_id', 'tenantId']);
        }
        if ($tenantId === '') {
            $tenantId = TenantContext::tenantId();
        }

        $roles = null;
        foreach (['roleKeys', 'roles', 'roleIds'] as $key) {
            if (array_key_exists($key, $subject)) {
                $roles = $subject[$key];
                break;
            }
        }
        if ($roles === null && array_key_exists('roles', $raw)) {
            $roles = $raw['roles'];
        }

        return [
            'id' => $id,
            'tenant_id' => $tenantId,
            'roles' => $this->normalizeRoleKeys($roles),
        ];
    }

    /** @param array $values @param array $keys @return string */
    private function firstSubjectText(array $values, array $keys)
    {
        foreach ($keys as $key) {
            if (isset($values[$key]) && is_scalar($values[$key])) {
                $value = trim((string)$values[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return '';
    }

    /** @param mixed $roles @return array */
    private function normalizeRoleKeys($roles)
    {
        $items = is_array($roles) ? $roles : [$roles];
        $normalized = [];
        foreach ($items as $role) {
            if (!is_scalar($role)) {
                continue;
            }
            $role = trim((string)$role);
            if ($role !== '') {
                $normalized[$role] = true;
            }
        }
        $normalized = array_keys($normalized);
        sort($normalized, SORT_STRING);
        return $normalized;
    }

    private function prepare(array $params)
    {
        $params['__fd_filter_schema'] = isset($this->schema['filters']) && is_array($this->schema['filters'])
            ? $this->schema['filters']
            : [];
        if ($this->validator) {
            call_user_func($this->validator, $params, $this->schema);
        }
        return $params;
    }
}
