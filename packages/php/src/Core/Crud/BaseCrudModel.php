<?php

/**
 * Reusable DeckCore CRUD base model powered by SearchConditionBuilder and
 * SearchSqlBindingCompiler.
 *
 * Provides dialect-safe SQL search (flat query params, structured __fd_filters,
 * multi-column keyword search, and custom extraWhere scopes), SQL pagination,
 * allowlisted persistence, optimistic revision guarding, and overrideable
 * transaction/audit hooks. Compatible with PHP 7.2 ~ 8.5.
 */

declare(strict_types=1);

namespace Plinth\DeckCore\Core\Crud;

use Plinth\DeckCore\Core\Database\ConnectionInterface;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;
use Plinth\DeckCore\Core\Search\SearchConditionBuilder;
use Plinth\DeckCore\Core\Sql\SearchSqlBindingCompiler;
use Plinth\DeckCore\Core\Sql\SqlQuoter;

abstract class BaseCrudModel
{
    /** @var ConnectionInterface */
    protected $db;

    /** @var string Table name (supports table or db.table) */
    protected $table = '';

    /** @var string Primary key column name */
    protected $primaryKey = 'id';

    /** @var string Safe server-owned ORDER BY clause */
    protected $defaultOrder = 'id DESC';

    /** @var array<int,string> Columns searched when keyword filter is provided */
    protected $keywordColumns = [];

    /** @var array<int,string> Allowlisted writable columns */
    protected $fillable = [];

    /** @var array<int,string> Additional read-only columns allowed in __fd_filters */
    protected $searchColumns = [];

    /** @var string Human label used in default error messages */
    protected $label = '记录';

    /** @var string Default creation message */
    protected $createMessage = '已创建';

    /** @var string Default update message */
    protected $updateMessage = '已更新';

    /** @var string Default deletion message */
    protected $deleteMessage = '已删除';

    /** @var bool Whether to populate created_at on insert */
    protected $createdAt = false;

    /** @var string Timestamp column populated by prepareColumns() */
    protected $updatedAtColumn = 'updated_at';

    /** @var int Default page size when caller omits pageSize/limit */
    protected $defaultPageSize = 20;

    /** @var int Maximum allowed page size */
    protected $maxPageSize = 200;

    /** @var bool Preserve legacy 200 behavior on missing-ID updates when enabled */
    protected $allowMissingUpdates = false;

    /** @var int|null Expected revision for optimistic concurrency guard */
    protected $revisionGuard = null;

    /** @var string Conflict message when revision guard fails */
    protected $revisionConflictMessage = '记录已被并发修改，请刷新后重试';

    /** @var bool Internal flag for server-owned unpaged scans prior to post-SQL filtering */
    private $bypassPagination = false;

    /**
     * Bind this CRUD model to a DeckCore database connection.
     *
     * @param ConnectionInterface $db
     */
    public function __construct(ConnectionInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Compile declared filters, execute paginated SQL query, and format rows.
     *
     * @param array<int|string,mixed> $filters Filter schema array from PageSchema
     * @param RequestContext $req
     * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,size:int}
     */
    public function listRows(array $filters, RequestContext $req)
    {
        $params = $req->all();
        $definitions = $this->buildFilterDefinitions($filters, $params);
        $compiler = SearchSqlBindingCompiler::forDialect($this->db->driver());
        $compiled = $compiler->compile(SearchConditionBuilder::fromSchema($definitions)->build($params));

        $where = $compiled['sql'] !== '' ? [$compiled['sql']] : [];
        $bindings = $compiled['bindings'];

        $this->appendKeywordWhere($where, $bindings, $compiler, $params);

        $extra = $this->extraWhere($params);
        if (!empty($extra['sql'])) {
            foreach ((array)$extra['sql'] as $clause) {
                $clause = trim((string)$clause);
                if ($clause !== '') {
                    $where[] = $clause;
                }
            }
        }
        if (!empty($extra['bindings'])) {
            $bindings = array_merge($bindings, (array)$extra['bindings']);
        }

        $tableSql = $this->identifier($this->table);
        $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

        list($page, $size, $offset) = $this->resolvePagination($params);
        $sql = 'SELECT * FROM ' . $tableSql . $whereSql . ' ORDER BY ' . $this->defaultOrder;
        $queryBindings = $bindings;
        if ($size > 0) {
            $countRows = $this->db->query('SELECT COUNT(*) AS total FROM ' . $tableSql . $whereSql, $bindings);
            $total = isset($countRows[0]['total']) ? (int)$countRows[0]['total'] : 0;
            // Interpolate validated integer bounds directly so PDO MySQL emulated prepares never quote LIMIT/OFFSET.
            $sql .= ' LIMIT ' . (int)$size . ' OFFSET ' . (int)$offset;
            $rows = $this->db->query($sql, $queryBindings);
        } else {
            $rows = $this->db->query($sql, $queryBindings);
            $total = count($rows);
        }
        $this->beforeMapRows($rows, $params);

        $mapped = [];
        foreach ($rows as $row) {
            $mapped[] = $this->mapRow($row);
        }

        return [
            'rows' => $mapped,
            'total' => $total,
            'page' => $page,
            'size' => $size > 0 ? $size : max(1, count($mapped)),
        ];
    }

    /**
     * Return the server-configured primary key column name.
     *
     * @return string
     */
    public function primaryKey()
    {
        return $this->primaryKey;
    }

    /**
     * Load a single persisted record by primary key (internal raw read for mutations).
     *
     * @param mixed $id
     * @return array<string,mixed>|null
     */
    public function findById($id)
    {
        $rows = $this->db->query(
            'SELECT * FROM ' . $this->identifier($this->table)
            . ' WHERE ' . $this->identifier($this->primaryKey) . ' = ?',
            [$id]
        );
        return !empty($rows) ? $rows[0] : null;
    }

    /**
     * Load a single record through extraWhere() scope guards and mapRow() projection
     * so public detail endpoints never bypass isolation or secret redaction.
     *
     * @param mixed $id
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    public function findPublicById($id, array $params = [])
    {
        $where = [$this->identifier($this->primaryKey) . ' = ?'];
        $bindings = [$id];
        $extra = $this->extraWhere($params);
        if (!empty($extra['sql'])) {
            foreach ((array)$extra['sql'] as $clause) {
                $clause = trim((string)$clause);
                if ($clause !== '') {
                    $where[] = $clause;
                }
            }
        }
        if (!empty($extra['bindings'])) {
            $bindings = array_merge($bindings, (array)$extra['bindings']);
        }
        $rows = $this->db->query(
            'SELECT * FROM ' . $this->identifier($this->table) . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1',
            $bindings
        );
        if (empty($rows)) {
            return null;
        }
        $this->beforeMapRows($rows, $params);
        $mapped = $this->mapRow($rows[0]);
        return is_array($mapped) ? $mapped : null;
    }

    /**
     * Execute an internal server-owned unpaginated query for subclasses that filter
     * rows after SQL execution (e.g. JSON-array scope checks) before paginating.
     *
     * @param array<int|string,mixed> $filters
     * @param RequestContext $req
     * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,size:int}
     */
    protected function listUnpagedRows(array $filters, RequestContext $req)
    {
        $unpagedParams = $req->all();
        unset($unpagedParams['page'], $unpagedParams['pageSize'], $unpagedParams['limit']);
        $previous = $this->bypassPagination;
        $this->bypassPagination = true;
        try {
            return self::listRows($filters, new RequestContext($req->method(), $req->path(), $unpagedParams));
        } finally {
            $this->bypassPagination = $previous;
        }
    }

    /**
     * Validate, persist, and run side effects inside a transaction/audit scope.
     *
     * @param RequestContext $req
     * @param string $actor
     * @return ResponseSpec
     */
    public function saveRecord(RequestContext $req, $actor = 'admin')
    {
        return $this->runInTransaction($this->table . '.save', $req, $actor, function () use ($req, $actor) {
            $input = $req->all();
            $id = (int)($input[$this->primaryKey] ?? 0);
            $this->revisionGuard = null;

            $data = $this->validateAndPrepare($input, $id, $actor);
            if ($data instanceof ResponseSpec) {
                return $data;
            }
            $guard = $this->beforeSave($id, $data, $input, $actor);
            if ($guard instanceof ResponseSpec) {
                return $guard;
            }

            $isCreate = $id <= 0;
            $saved = $this->performInsertOrUpdate($id, $data);
            if ($saved instanceof ResponseSpec) {
                return $saved;
            }
            $this->afterSave($saved, $data, $input, $isCreate, $actor);
            return $this->savedResponse($saved, $data, $isCreate);
        });
    }

    /**
     * Delete a record after integrity checks inside a transaction/audit scope.
     *
     * @param RequestContext $req
     * @param string $actor
     * @return ResponseSpec
     */
    public function deleteRecord(RequestContext $req, $actor = 'admin')
    {
        return $this->runInTransaction($this->table . '.delete', $req, $actor, function () use ($req, $actor) {
            $id = (int)($req->all()[$this->primaryKey] ?? 0);
            if ($id <= 0) {
                return $this->errorResponse('缺少' . $this->label . ' ID');
            }
            $existing = $this->findById($id);
            $guard = $this->beforeDelete($existing ?: [], $actor);
            if ($guard instanceof ResponseSpec) {
                return $guard;
            }
            $this->db->execute(
                'DELETE FROM ' . $this->identifier($this->table)
                . ' WHERE ' . $this->identifier($this->primaryKey) . ' = ?',
                [$id]
            );
            return $this->okResponse($this->deleteMessage, ['id' => $id]);
        });
    }

    /**
     * Execute an allowlisted INSERT or UPDATE with optional optimistic revision lock.
     *
     * @param int $id
     * @param array<string,mixed> $data
     * @return int|ResponseSpec
     */
    protected function performInsertOrUpdate($id, array $data)
    {
        $data = array_intersect_key($data, array_flip($this->fillable));
        if (!$data) {
            throw new \LogicException('A CRUD write requires fillable data');
        }
        $columns = array_map([$this, 'identifier'], array_keys($data));
        $values = array_values($data);
        $table = $this->identifier($this->table);

        if ($id > 0) {
            if ($this->findById($id) === null) {
                return $this->allowMissingUpdates
                    ? $this->savedResponse($id, $data, false)
                    : $this->errorResponse($this->label . '不存在', 404);
            }
            $where = $this->identifier($this->primaryKey) . ' = ?';
            $values[] = $id;
            if ($this->revisionGuard !== null) {
                $where .= ' AND revision = ?';
                $values[] = $this->revisionGuard;
            }
            $assignments = array_map(function ($column) {
                return $column . ' = ?';
            }, $columns);
            $affected = $this->db->execute(
                'UPDATE ' . $table . ' SET ' . implode(', ', $assignments) . ' WHERE ' . $where,
                $values
            );
            if ($this->revisionGuard !== null && $affected <= 0) {
                return $this->errorResponse($this->revisionConflictMessage, 409);
            }
            return $id;
        }

        $this->db->execute(
            'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($values), '?')) . ')',
            $values
        );
        return (int)$this->db->lastInsertId();
    }

    /**
     * Override to wrap mutations in custom audit or protocol transaction scopes.
     *
     * @param string $action
     * @param RequestContext $req
     * @param string $actor
     * @param callable $callback
     * @return ResponseSpec
     */
    protected function runInTransaction($action, RequestContext $req, $actor, callable $callback)
    {
        return $this->db->transaction($callback);
    }

    /**
     * Override to append domain-owned SQL WHERE conditions (e.g. data scope).
     *
     * @param array<string,mixed> $params
     * @return array{sql:array<int,string>,bindings:array<int,mixed>}
     */
    protected function extraWhere(array $params)
    {
        return ['sql' => [], 'bindings' => []];
    }

    /**
     * Optional batch preloader called once per page before mapRow().
     *
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,mixed> $params
     * @return void
     */
    protected function beforeMapRows(array $rows, array $params)
    {
    }

    /**
     * Format one persisted row for list responses.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    protected function mapRow(array $row)
    {
        return $row;
    }

    /**
     * Validate and prepare writable column values, or return an error ResponseSpec.
     *
     * @param array<string,mixed> $input
     * @param int $id
     * @param string $actor
     * @return array<string,mixed>|ResponseSpec
     */
    protected function validateAndPrepare(array $input, $id, $actor)
    {
        return array_intersect_key($input, array_flip($this->fillable));
    }

    /**
     * Pre-save validation hook with prepared data.
     *
     * @param int $id
     * @param array<string,mixed> $data
     * @param array<string,mixed> $input
     * @param string $actor
     * @return ResponseSpec|null
     */
    protected function beforeSave($id, array $data, array $input, $actor)
    {
        return null;
    }

    /**
     * Post-save hook executed inside the same transaction.
     *
     * @param int $id
     * @param array<string,mixed> $data
     * @param array<string,mixed> $input
     * @param bool $isCreate
     * @param string $actor
     * @return void
     */
    protected function afterSave($id, array $data, array $input, $isCreate, $actor)
    {
    }

    /**
     * Pre-delete integrity guard hook.
     *
     * @param array<string,mixed> $existing
     * @param string $actor
     * @return ResponseSpec|null
     */
    protected function beforeDelete(array $existing, $actor)
    {
        return null;
    }

    /**
     * Build the standard mutation success response.
     *
     * @param int $id
     * @param array<string,mixed> $data
     * @param bool $isCreate
     * @return ResponseSpec
     */
    protected function savedResponse($id, array $data, $isCreate)
    {
        return $this->okResponse($isCreate ? $this->createMessage : $this->updateMessage, ['id' => $id]);
    }

    /**
     * Populate standard updated_at / created_at columns.
     *
     * @param int $id
     * @param array<string,mixed> $context
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    protected function prepareColumns($id, array $context, array $data)
    {
        if ($this->updatedAtColumn !== '') {
            $data[$this->updatedAtColumn] = $context['now'];
        }
        if ($this->createdAt && $id <= 0) {
            $data['created_at'] = $context['now'];
        }
        return $data;
    }

    /**
     * Quote a server-owned SQL identifier (table, db.table, or column).
     *
     * @param string $name
     * @return string
     */
    protected function identifier($name)
    {
        return (new SqlQuoter($this->db->driver()))->identifier($name);
    }

    /**
     * Standard DeckCore success JSON response.
     *
     * @param string $msg
     * @param array<string,mixed> $content
     * @param int $status
     * @return ResponseSpec
     */
    public function okResponse($msg, array $content = [], $status = 200)
    {
        return ResponseSpec::json([
            'ret' => 1,
            'msg' => (string)$msg,
            'content' => array_merge(['message' => (string)$msg, 'actionResponse' => ['reload' => true], 'reload' => true], $content),
        ], $status);
    }

    /**
     * Standard DeckCore error JSON response.
     *
     * @param string $msg
     * @param int $status
     * @param array<string,mixed> $extra
     * @return ResponseSpec
     */
    public function errorResponse($msg, $status = 422, array $extra = [])
    {
        return ResponseSpec::json(array_merge([
            'ret' => 0,
            'msg' => (string)$msg,
            'content' => null,
        ], $extra), $status);
    }

    /**
     * Standard DeckCore paginated list JSON response.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param int $total
     * @param int $page
     * @param int $size
     * @param array<string,mixed> $extra
     * @return ResponseSpec
     */
    public function listResponse(array $rows, $total, $page, $size, array $extra = [])
    {
        return ResponseSpec::json([
            'ret' => 1,
            'msg' => 'ok',
            'content' => array_merge([
                'rows' => array_values($rows),
                'total' => (int)$total,
                'page' => (int)$page,
                'pageSize' => (int)$size,
            ], $extra),
        ]);
    }

    /**
     * Build allowlisted SearchConditionBuilder definitions from PageSchema filters.
     *
     * @param array<int|string,mixed> $filters
     * @param array<string,mixed> $params
     * @return array<string,array<string,mixed>>
     */
    protected function buildFilterDefinitions(array $filters, array $params)
    {
        $definitions = [];
        foreach ($filters as $key => $filter) {
            if (!is_array($filter)) {
                continue;
            }
            $filterKey = is_string($key) ? $key : (string)($filter['key'] ?? '');
            if ($filterKey === '' || $filterKey === 'keyword') {
                continue;
            }
            $definitions[$filterKey] = $filter;
        }
        if (!empty($params['__fd_filters'])) {
            // Structured searches can target only server-declared columns, never arbitrary client columns.
            $allowed = array_merge([$this->primaryKey], $this->fillable, $this->searchColumns, $this->keywordColumns);
            foreach ($allowed as $field) {
                if ($field !== '' && !isset($definitions[$field])) {
                    $definitions[$field] = ['key' => $field, 'field' => $field, 'operator' => '='];
                }
            }
        }
        return $definitions;
    }

    /**
     * Append multi-column keyword search predicates for flat and structured filters.
     *
     * @param array<int,string> $where
     * @param array<int,mixed> $bindings
     * @param SearchSqlBindingCompiler $compiler
     * @param array<string,mixed> $params
     * @return void
     */
    protected function appendKeywordWhere(
        array &$where,
        array &$bindings,
        SearchSqlBindingCompiler $compiler,
        array $params
    ) {
        if (empty($this->keywordColumns)) {
            return;
        }
        $structured = $params['__fd_filters'] ?? [];
        $structured = is_string($structured) ? json_decode($structured, true) : $structured;
        $structured = is_array($structured) ? $structured : [];

        $structuredKeyword = false;
        foreach ($structured as $filter) {
            if (is_array($filter) && ($filter['key'] ?? '') === 'keyword') {
                $structuredKeyword = true;
            }
        }

        $keyword = trim((string)($params['keyword'] ?? ''));
        if (!$structuredKeyword && $keyword !== '') {
            $parts = [];
            foreach ($this->keywordColumns as $column) {
                $part = $compiler->compile([[
                    'field' => $column,
                    'operator' => 'like',
                    'value' => '%' . $keyword . '%',
                ]]);
                $parts[] = $part['sql'];
                $bindings = array_merge($bindings, $part['bindings']);
            }
            if (!empty($parts)) {
                $where[] = '(' . implode(' OR ', $parts) . ')';
            }
        }

        foreach ($structured as $filter) {
            if (!is_array($filter) || ($filter['key'] ?? '') !== 'keyword') {
                continue;
            }
            $parts = [];
            $negative = false;
            foreach ($this->keywordColumns as $column) {
                $conditions = SearchConditionBuilder::fromSchema([
                    'keyword' => ['key' => 'keyword', 'field' => $column, 'type' => 'text'],
                ])->build(['__fd_filters' => [$filter]]);
                $part = $compiler->compile($conditions);
                if ($part['sql'] !== '') {
                    $parts[] = $part['sql'];
                    $bindings = array_merge($bindings, $part['bindings']);
                    $operator = (string)($conditions[0]['operator'] ?? '');
                    $negative = strpos($operator, 'not') === 0 || $operator === '<>';
                }
            }
            if (!empty($parts)) {
                $where[] = '(' . implode($negative ? ' AND ' : ' OR ', $parts) . ')';
            }
        }
    }

    /**
     * Check whether __fd_filters explicitly supplies a structured keyword rule.
     *
     * @param array<string,mixed> $params
     * @return bool
     */
    protected function hasStructuredKeyword(array $params)
    {
        $structured = $params['__fd_filters'] ?? [];
        $structured = is_string($structured) ? json_decode($structured, true) : $structured;
        if (!is_array($structured)) {
            return false;
        }
        foreach ($structured as $filter) {
            if (is_array($filter) && ($filter['key'] ?? '') === 'keyword') {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve safe pagination values from request parameters.
     *
     * Paginated models ($defaultPageSize > 0) always enforce 1..$maxPageSize so client
     * values like pageSize=0 or -1 can never trigger an unbounded full-table read.
     *
     * @param array<string,mixed> $params
     * @return array{0:int,1:int,2:int}
     */
    protected function resolvePagination(array $params)
    {
        if ($this->bypassPagination) {
            return [1, 0, 0];
        }
        $page = max(1, (int)($params['page'] ?? 1));
        $hasClientSize = array_key_exists('pageSize', $params) || array_key_exists('limit', $params);
        $clientSize = $hasClientSize ? (int)($params['pageSize'] ?? $params['limit']) : 0;

        if ($this->defaultPageSize > 0) {
            $size = $clientSize > 0 ? $clientSize : $this->defaultPageSize;
            $size = min($this->maxPageSize, max(1, $size));
            return [$page, $size, ($page - 1) * $size];
        }

        if ($clientSize > 0) {
            $size = min($this->maxPageSize, max(1, $clientSize));
            return [$page, $size, ($page - 1) * $size];
        }

        return [1, 0, 0];
    }
}
