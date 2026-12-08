<?php

namespace Plinth\DeckCore\Core\Query;

use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Runtime\HostRuntime;

/** Registers the active query connection and performs driver-specific best-effort cancellation. */
class QueryCancellationRuntime
{
    private static $registry;

    /**
     * Run a query with an owner-scoped, temporary cancellation registration.
     *
     * @param object $db Active database connection; connection-id lookup is read-only.
     * @param string $connection Configured connection used by the cancel endpoint.
     * @param string $requestId Client request marker, or empty to skip registration.
     * @param callable $query Query callback; its return value passes through unchanged.
     * @return mixed Callback result, with the registry always cleaned up afterwards.
     * @throws DeckCoreApiException Explicit database interruption becomes QUERY_CANCELLED/499.
     * @throws \Throwable Other query errors retain their original type and mapping.
     */
    public static function run($db, $connection, $requestId, callable $query)
    {
        $requestId = trim((string)$requestId);
        if ($requestId === '') {
            return $query();
        }
        self::requestToken($requestId);
        $driver = self::driver($db, $connection);
        $connectionIdSql = self::connectionIdSql($driver);
        if ($connectionIdSql === '') {
            return $query();
        }
        try {
            $rows = $db->query($connectionIdSql);
        } catch (\Throwable $exception) {
            return $query();
        }
        $connectionId = self::firstValue($rows);
        if ($connectionId <= 0) {
            return $query();
        }
        $ownerKey = self::ownerKey();
        if ($ownerKey === '') {
            return $query();
        }
        self::registry()->register($requestId, $ownerKey, (string)$connection, $connectionId);
        try {
            return $query();
        } catch (\Throwable $exception) {
            if (self::isDatabaseInterruption($exception)) {
                throw new DeckCoreApiException('QUERY_CANCELLED', '查询已取消', 499, [], false);
            }
            throw $exception;
        } finally {
            self::registry()->remove($requestId);
        }
    }

    /**
     * KILL QUERY surfaces as a PDO failure on the active request. Classify only
     * explicit driver interruption messages, never SQL syntax errors, generic
     * callback failures or statement timeouts.
     */
    private static function isDatabaseInterruption(\Throwable $exception)
    {
        if (!$exception instanceof \PDOException && stripos(get_class($exception), 'PDOException') === false) {
            return false;
        }
        $message = $exception->getMessage();
        return preg_match('/killed manually:\s*KILL QUERY \d+/i', $message) === 1
            || preg_match('/SQLSTATE\[70100\].*query execution was interrupted/i', $message) === 1
            || preg_match('/SQLSTATE\[57014\].*canceling statement due to user request/i', $message) === 1;
    }

    public static function cancel($requestId)
    {
        $ownerKey = self::ownerKey();
        if ($ownerKey === '') {
            return ['cancelled' => false];
        }
        $entry = self::registry()->find((string)$requestId, $ownerKey);
        if (!$entry) {
            return ['cancelled' => false];
        }
        $connectionId = isset($entry['connectionId']) ? (int)$entry['connectionId'] : 0;
        $connection = isset($entry['connection']) ? (string)$entry['connection'] : '';
        if ($connectionId <= 0 || $connection === '') {
            self::registry()->remove((string)$requestId);
            return ['cancelled' => false];
        }
        try {
            $cancelDb = HostRuntime::freshDb($connection);
            if (!is_object($cancelDb) || !is_callable([$cancelDb, 'query'])) {
                return ['cancelled' => false];
            }
            $requestToken = self::requestToken((string)$requestId);
            $driver = self::driver($cancelDb, $connection);
            if (!self::cancelConnection($cancelDb, $driver, $connectionId, $requestToken)) {
                return ['cancelled' => false];
            }
            return ['cancelled' => true, 'connectionId' => $connectionId];
        } catch (\Throwable $exception) {
            return ['cancelled' => false];
        } finally {
            self::registry()->remove((string)$requestId);
        }
    }

    public static function setRegistry(QueryCancellationRegistry $registry)
    {
        self::$registry = $registry;
    }

    public static function registry()
    {
        if (!self::$registry) {
            $base = HostRuntime::runtimePath(sys_get_temp_dir());
            self::$registry = new QueryCancellationRegistry(rtrim($base, '/\\') . '/flowdesk/query_cancel');
        }
        return self::$registry;
    }

    public static function ownerKey()
    {
        $sessionId = session_id();
        if ($sessionId !== '') {
            return 'session:' . $sessionId;
        }
        $subject = CurrentSubject::get();
        if (is_array($subject)) {
            foreach (['subjectKey', 'aucUsername', 'userName', 'userId'] as $field) {
                if (isset($subject[$field]) && trim((string)$subject[$field]) !== '') {
                    return 'subject:' . hash('sha256', trim((string)$subject[$field]));
                }
            }
        }
        return '';
    }

    public static function requestToken($requestId)
    {
        $requestId = trim((string)$requestId);
        if (preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $requestId) !== 1) {
            throw new \InvalidArgumentException('无效的查询请求标识');
        }
        return '__fd_request_' . hash('sha256', $requestId);
    }

    /**
     * 在原查询前附加取消匹配标识，不改变排序、分页、CTE 或绑定参数的层级。
     *
     * @param string $sql 框架生成的只读查询。
     * @param string $requestId 已校验格式的客户端查询标识；只把哈希写入 SQL。
     * @return string 保持原查询语义且带请求标识的 SQL。
     * @throws \InvalidArgumentException 请求标识格式无效时拒绝执行。
     */
    public static function tagSql($sql, $requestId)
    {
        $token = self::requestToken($requestId);
        $sql = rtrim(trim((string)$sql), "; \t\n\r\0\x0B");
        return '/* ' . $token . " */\n" . $sql;
    }

    private static function firstValue($rows)
    {
        if (!is_array($rows) || empty($rows[0]) || !is_array($rows[0])) {
            return 0;
        }
        foreach ($rows[0] as $value) {
            return (int)$value;
        }
        return 0;
    }

    private static function firstBoolean($rows)
    {
        if (!is_array($rows) || empty($rows[0]) || !is_array($rows[0])) {
            return false;
        }
        foreach ($rows[0] as $value) {
            return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
        }
        return false;
    }

    /** 读取连接方言；识别失败时不猜测 SQL，查询生命周期安全降级。 */
    private static function driver($db, $connection)
    {
        $type = '';
        if (is_object($db) && method_exists($db, 'getConfig')) {
            try {
                $dbConfig = $db->getConfig();
                if (is_array($dbConfig) && isset($dbConfig['type'])) {
                    $type = (string)$dbConfig['type'];
                }
            } catch (\Throwable $exception) {
            }
        }
        if ($type === '' && is_object($db) && method_exists($db, 'driver')) {
            try {
                $type = (string)$db->driver();
            } catch (\Throwable $exception) {
            }
        }
        if ($type === '') {
            $connectionConfig = HostRuntime::config((string)$connection);
            if (is_array($connectionConfig) && isset($connectionConfig['type'])) {
                $type = (string)$connectionConfig['type'];
            }
        }
        if ($type === '' && function_exists('config')) {
            $connectionConfig = config((string)$connection);
            if (is_array($connectionConfig) && isset($connectionConfig['type'])) {
                $type = (string)$connectionConfig['type'];
            }
        }
        if ($type === '') {
            $type = (string)$connection;
        }
        $type = strtolower($type);
        if (strpos($type, 'pgsql') !== false || strpos($type, 'postgres') !== false) {
            return 'pgsql';
        }
        if (strpos($type, 'mysql') !== false || strpos($type, 'starrocks') !== false) {
            return 'mysql';
        }
        return '';
    }

    private static function connectionIdSql($driver)
    {
        if ($driver === 'pgsql') {
            return 'select pg_backend_pid() as __fd_connection_id';
        }
        if ($driver === 'mysql') {
            return 'select connection_id() as __fd_connection_id';
        }
        return '';
    }

    /** 校验当前活动 SQL 的不可伪造 token 后，只取消该连接正在执行的查询。 */
    private static function cancelConnection($db, $driver, $connectionId, $requestToken)
    {
        if ($driver === 'pgsql') {
            $processes = $db->query(
                'select pid as "Id", query as "Info" from pg_stat_activity where pid = ' . (int)$connectionId
            );
        } elseif ($driver === 'mysql') {
            $processes = $db->query('SHOW FULL PROCESSLIST');
        } else {
            return false;
        }
        if (!self::processMatches($processes, $connectionId, $requestToken)) {
            return false;
        }
        if ($driver === 'pgsql') {
            return self::firstBoolean($db->query(
                'select pg_cancel_backend(' . (int)$connectionId . ') as __fd_cancelled'
            ));
        }
        $db->execute('KILL QUERY ' . (int)$connectionId);
        return true;
    }

    private static function processMatches($rows, $connectionId, $requestToken)
    {
        if (!is_array($rows)) {
            return false;
        }
        $pattern = '/(?<![A-Za-z0-9_])' . preg_quote((string)$requestToken, '/') . '(?![A-Za-z0-9_])/';
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = isset($row['Id']) ? $row['Id'] : (isset($row['id'])
                ? $row['id'] : (isset($row['pid']) ? $row['pid'] : null));
            $info = isset($row['Info']) ? $row['Info'] : (isset($row['info'])
                ? $row['info'] : (isset($row['query']) ? $row['query'] : ''));
            if ((int)$id === (int)$connectionId && preg_match($pattern, (string)$info) === 1) {
                return true;
            }
        }
        return false;
    }
}
