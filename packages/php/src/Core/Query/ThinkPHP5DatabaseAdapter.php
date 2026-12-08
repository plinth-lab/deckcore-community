<?php

namespace Plinth\DeckCore\Core\Query;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * ThinkPHP5 数据库访问适配器。
 *
 * 统一封装分页、查询、写入和元数据读取，避免业务 Model 依赖某个连接实现的细节。
 */
class ThinkPHP5DatabaseAdapter
{
    /**
     * TP5 数据库连接或兼容测试连接。
     *
     * @var mixed
     */
    private $db;

    /**
     * 数据库方言名，用于元数据等连接差异。
     *
     * @var string
     */
    private $dialect;

    /**
     * 初始化数据库适配器。
     *
     * @param mixed $db TP5 数据库连接。
     * @param array $options 适配器选项，支持 dialect。
     */
    public function __construct($db, array $options = [])
    {
        $this->db = $db;
        $this->dialect = isset($options['dialect']) ? strtolower((string)$options['dialect']) : 'mysql';
    }

    /**
     * 创建表查询对象。
     *
     * @param string $table 表名。
     * @return mixed
     */
    public function table($table)
    {
        return $this->db->table($table);
    }

    /**
     * 分页查询；count 和 select 使用独立查询对象。
     *
     * @param string $table 表名。
     * @param callable|null $configure 查询配置回调。
     * @param int $page 页码。
     * @param int $pageSize 每页数量。
     * @return array rows、pagination 和 total。
     */
    public function paginate($table, $configure, $page, $pageSize)
    {
        $page = max(1, (int)$page);
        $pageSize = max(1, (int)$pageSize);

        $countQuery = $this->table($table);
        if (is_callable($configure)) {
            $configure($countQuery);
        }
        $total = (int)$countQuery->count();

        $selectQuery = $this->table($table);
        if (is_callable($configure)) {
            $configure($selectQuery);
        }
        $rows = $selectQuery->page($page, $pageSize)->select();

        return [
            'rows' => DataValue::rowsToArray($rows),
            'total' => $total,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'total' => $total,
            ],
        ];
    }

    /**
     * 对已构建好的 TP5 查询对象执行分页。
     *
     * 适用于业务 Model 需要先 alias/join/field/where 后再交给框架分页的场景。
     *
     * @param mixed $query TP5 查询构造器。
     * @param int $page 页码。
     * @param int $pageSize 每页数量。
     * @return array rows、pagination 和 total。
     */
    public function paginateQuery($query, $page, $pageSize)
    {
        $page = max(1, (int)$page);
        $pageSize = max(1, (int)$pageSize);

        $countQuery = clone $query;
        foreach (['field', 'order', 'limit', 'page'] as $option) {
            if (method_exists($countQuery, 'removeOption')) {
                $countQuery->removeOption($option);
            }
        }
        $this->refreshClonedQueryBuilder($countQuery);
        $total = (int)$countQuery->count();

        $selectQuery = clone $query;
        $this->refreshClonedQueryBuilder($selectQuery);
        $rows = $selectQuery->page($page, $pageSize)->select();

        return [
            'rows' => DataValue::rowsToArray($rows),
            'total' => $total,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'total' => $total,
            ],
        ];
    }

    /**
     * Paginate without COUNT(*); one extra row determines whether a next page exists.
     * Offset is based on the requested page size, never the larger probe size.
     *
     * @param object $query ThinkPHP 查询对象；方法会克隆后再追加 limit。
     * @param int $page 从 1 开始的页码。
     * @param int $pageSize 每页返回行数。
     * @return array rows 与不含 total 的 pagination/hasMore。
     */
    public function paginateQueryWithoutTotal($query, $page, $pageSize)
    {
        $page = max(1, (int)$page);
        $pageSize = max(1, (int)$pageSize);
        $offset = ($page - 1) * $pageSize;

        $selectQuery = clone $query;
        $this->refreshClonedQueryBuilder($selectQuery);
        $rows = DataValue::rowsToArray($selectQuery->limit($offset, $pageSize + 1)->select());
        $hasMore = count($rows) > $pageSize;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $pageSize);
        }

        return [
            'rows' => $rows,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'hasMore' => $hasMore,
            ],
        ];
    }

    /**
     * 分页并返回调用方配置的伪总数；不执行 COUNT，也不多取探测行。
     *
     * @param object $query ThinkPHP 查询对象。
     * @param int $page 从 1 开始的页码。
     * @param int $pageSize 每页数量。
     * @param int $total 页面展示用的固定总数。
     * @return array rows、pagination 和 total。
     */
    public function paginateQueryWithFixedTotal($query, $page, $pageSize, $total)
    {
        $page = max(1, (int)$page);
        $pageSize = max(1, (int)$pageSize);
        $total = max(0, (int)$total);
        $selectQuery = clone $query;
        $this->refreshClonedQueryBuilder($selectQuery);
        $rows = $selectQuery->page($page, $pageSize)->select();
        return [
            'rows' => DataValue::rowsToArray($rows),
            'total' => $total,
            'pagination' => ['page' => $page, 'pageSize' => $pageSize, 'total' => $total],
        ];
    }

    private function refreshClonedQueryBuilder($query)
    {
        if (!is_object($query)) {
            return;
        }
        try {
            $method = new \ReflectionMethod($query, 'setBuilder');
            if (PHP_VERSION_ID < 80100) {
                $method->setAccessible(true);
            }
            $method->invoke($query);
        } catch (\ReflectionException $exception) {
            try {
                $reflection = new \ReflectionObject($query);
                while ($reflection && !$reflection->hasProperty('builder')) {
                    $reflection = $reflection->getParentClass();
                }
                if (!$reflection || !$reflection->hasProperty('builder')) {
                    return;
                }
                $property = $reflection->getProperty('builder');
                if (PHP_VERSION_ID < 80100) {
                    $property->setAccessible(true);
                }
                $builder = $property->getValue($query);
                if (!is_object($builder)) {
                    return;
                }
                $builderReflection = new \ReflectionObject($builder);
                while ($builderReflection && !$builderReflection->hasProperty('query')) {
                    $builderReflection = $builderReflection->getParentClass();
                }
                if (!$builderReflection || !$builderReflection->hasProperty('query')) {
                    return;
                }
                $queryProperty = $builderReflection->getProperty('query');
                if (PHP_VERSION_ID < 80100) {
                    $queryProperty->setAccessible(true);
                }
                $queryProperty->setValue($builder, $query);
            } catch (\Exception $innerException) {
                return;
            }
        } catch (\Exception $exception) {
        }
    }

    /**
     * 按唯一键查找一行。
     *
     * @param string $table 表名。
     * @param array $keyPayload key => value。
     * @return mixed
     */
    public function findByKeys($table, array $keyPayload)
    {
        $query = $this->table($table);
        foreach ($keyPayload as $field => $value) {
            $query->where($field, $value);
        }
        return $query->find();
    }

    /**
     * 按唯一键锁定读取一行；连接不支持行锁声明时退化为普通读取。
     *
     * @param string $table 表名。
     * @param array $keyPayload key => value。
     * @return mixed
     */
    public function findByKeysForUpdate($table, array $keyPayload)
    {
        $query = $this->table($table);
        foreach ($keyPayload as $field => $value) {
            $query->where($field, $value);
        }
        if (!method_exists($query, 'lock')) {
            throw new \RuntimeException('DeckCore data-scoped persistence requires row locking support.');
        }
        $query->lock(true);
        return $query->find();
    }

    /**
     * 当前连接是否提供完整事务边界。
     *
     * @return bool
     */
    public function supportsTransactions()
    {
        $canStart = method_exists($this->db, 'startTrans') || method_exists($this->db, 'beginTransaction');
        $canRollback = method_exists($this->db, 'rollback') || method_exists($this->db, 'rollBack');
        return $canStart && method_exists($this->db, 'commit') && $canRollback;
    }

    /**
     * 直接插入一行；唯一键冲突由调用方决定是否重试为授权更新。
     *
     * @param string $table 表名。
     * @param array $payload 插入数据。
     * @return mixed
     */
    public function insert($table, array $payload)
    {
        $inserted = $this->table($table)->insert($payload);
        if ($inserted === false) {
            throw new \RuntimeException('DeckCore database insert failed: ' . (string)$table);
        }
        return $inserted;
    }

    /**
     * 判断异常是否为可安全重试成授权更新的唯一键冲突。
     *
     * @param \Throwable $exception 数据库写入异常。
     * @return bool
     */
    public function isUniqueConstraintViolation($exception)
    {
        for ($current = $exception; $current instanceof \Throwable; $current = $current->getPrevious()) {
            $code = (string)$current->getCode();
            if (in_array($code, ['1062', '1555', '2067', '23505'], true)) {
                return true;
            }

            if (property_exists($current, 'errorInfo') && is_array($current->errorInfo)) {
                $sqlState = isset($current->errorInfo[0]) ? (string)$current->errorInfo[0] : '';
                $driverCode = isset($current->errorInfo[1]) ? (string)$current->errorInfo[1] : '';
                if ($sqlState === '23505' || in_array($driverCode, ['1062', '1555', '2067'], true)) {
                    return true;
                }
            }

            if (method_exists($current, 'getData')) {
                $data = $current->getData();
                $pdoInfo = isset($data['PDO Error Info']) && is_array($data['PDO Error Info'])
                    ? $data['PDO Error Info']
                    : [];
                $sqlState = isset($pdoInfo['SQLSTATE']) ? (string)$pdoInfo['SQLSTATE'] : '';
                $driverCode = isset($pdoInfo['Driver Error Code']) ? (string)$pdoInfo['Driver Error Code'] : '';
                if ($sqlState === '23505' || in_array($driverCode, ['1062', '1555', '2067'], true)) {
                    return true;
                }
            }

            $message = strtolower($current->getMessage());
            if (strpos($message, 'duplicate entry') !== false
                || strpos($message, 'unique constraint failed') !== false
                || strpos($message, 'duplicate key value violates unique constraint') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * 开启数据库事务；缺少能力或连接明确返回 false 时 fail closed。
     *
     * @return void
     */
    public function startTransaction()
    {
        if (method_exists($this->db, 'startTrans')) {
            $started = $this->db->startTrans();
        } elseif (method_exists($this->db, 'beginTransaction')) {
            $started = $this->db->beginTransaction();
        } else {
            throw new \RuntimeException('DeckCore database transaction start is unavailable.');
        }
        if ($started === false) {
            throw new \RuntimeException('DeckCore database transaction failed to start.');
        }
    }

    /**
     * 提交数据库事务；连接不支持事务方法时保持空操作。
     *
     * @return void
     */
    public function commit()
    {
        if (method_exists($this->db, 'commit')) {
            $committed = $this->db->commit();
            if ($committed === false) {
                throw new \RuntimeException('DeckCore database transaction failed to commit.');
            }
        }
    }

    /**
     * 回滚数据库事务；连接不支持事务方法时保持空操作。
     *
     * @return void
     */
    public function rollback()
    {
        if (method_exists($this->db, 'rollback')) {
            $this->db->rollback();
        } elseif (method_exists($this->db, 'rollBack')) {
            $this->db->rollBack();
        }
    }

    /**
     * 按唯一键执行插入或更新。
     *
     * @param string $table 表名。
     * @param string|array $keyFields 唯一键字段。
     * @param array $payload 保存数据。
     * @param callable|null $fillInsert 插入 payload 回调。
     * @param callable|null $fillUpdate 更新 payload 回调，参数为 payload、existing。
     * @return array
     */
    public function upsert($table, $keyFields, array $payload, $fillInsert = null, $fillUpdate = null)
    {
        $keyFields = (array)$keyFields;
        $keyPayload = [];
        foreach ($keyFields as $keyField) {
            $keyPayload[$keyField] = isset($payload[$keyField]) ? $payload[$keyField] : '';
        }

        $existing = $this->findByKeys($table, $keyPayload);
        if ($existing) {
            $existingRow = is_array($existing) ? $existing : [];
            $updatePayload = is_callable($fillUpdate) ? $fillUpdate($payload, $existingRow) : $payload;
            $query = $this->table($table);
            foreach ($keyPayload as $field => $value) {
                $query->where($field, $value);
            }
            $affected = $query->update($updatePayload);
            if ($affected === false) {
                throw new \RuntimeException('DeckCore database update failed: ' . (string)$table);
            }
        } else {
            $insertPayload = is_callable($fillInsert) ? $fillInsert($payload) : $payload;
            try {
                $inserted = $this->table($table)->insert($insertPayload);
                if ($inserted === false) {
                    throw new \RuntimeException('DeckCore database insert failed: ' . (string)$table);
                }
            } catch (\Throwable $exception) {
                if (!$this->isUniqueConstraintViolation($exception)) {
                    throw $exception;
                }
                $existing = $this->findByKeys($table, $keyPayload);
                if (!$existing) {
                    throw $exception;
                }
                $existingRow = is_array($existing) ? $existing : [];
                $updatePayload = is_callable($fillUpdate) ? $fillUpdate($payload, $existingRow) : $payload;
                $query = $this->table($table);
                foreach ($keyPayload as $field => $value) {
                    $query->where($field, $value);
                }
                $affected = $query->update($updatePayload);
                if ($affected === false) {
                    throw new \RuntimeException('DeckCore database concurrent upsert update failed: ' . (string)$table, 0, $exception);
                }
            }
        }

        return [
            'saved' => true,
            'key' => isset($payload[$keyFields[0]]) ? $payload[$keyFields[0]] : null,
        ];
    }

    /**
     * 读取表字段列表。
     *
     * @param string $tableName 表名。
     * @return array
     */
    public function columns($tableName)
    {
        $tableName = DataValue::safeIdentifier($tableName);
        if ($tableName === '') {
            return [];
        }
        if (!method_exists($this->db, 'query')) {
            throw new \RuntimeException('DeckCore database adapter cannot read table columns.');
        }

        $columns = [];
        foreach ($this->db->query($this->columnsSql($tableName)) as $row) {
            $field = $this->columnNameFromRow($row);
            if ($field !== '') {
                $columns[] = $field;
            }
        }
        return $columns;
    }

    /**
     * 根据数据库方言构建字段元数据 SQL。
     *
     * @param string $tableName 表名。
     * @return string
     */
    private function columnsSql($tableName)
    {
        if (in_array($this->dialect, ['pgsql', 'postgres', 'postgresql'], true)) {
            return "select column_name from information_schema.columns where table_name = '" . str_replace("'", "''", $tableName) . "' order by ordinal_position";
        }
        return 'SHOW COLUMNS FROM `' . str_replace('`', '', $tableName) . '`';
    }

    /**
     * 兼容不同数据库驱动返回的字段名 key。
     *
     * @param array $row 元数据行。
     * @return string
     */
    private function columnNameFromRow(array $row)
    {
        foreach (['Field', 'field', 'column_name', 'COLUMN_NAME', 'name'] as $key) {
            if (isset($row[$key]) && $row[$key] !== '') {
                return (string)$row[$key];
            }
        }
        return '';
    }
}
