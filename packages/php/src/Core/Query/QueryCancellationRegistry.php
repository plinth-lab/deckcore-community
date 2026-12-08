<?php

namespace Plinth\DeckCore\Core\Query;

/** Short-lived registry mapping request IDs to owner-scoped database connection IDs. */
class QueryCancellationRegistry
{
    private $directory;
    private $ttl;

    public function __construct($directory, $ttl = 600)
    {
        $this->directory = rtrim((string)$directory, '/\\');
        $this->ttl = max(10, (int)$ttl);
    }

    /** Register an active connection under an opaque request ID and authenticated owner. */
    public function register($requestId, $owner, $connection, $connectionId)
    {
        $this->assertRequestId($requestId);
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('查询取消登记目录不可写');
        }
        $payload = [
            'requestId' => (string)$requestId,
            'owner' => hash('sha256', (string)$owner),
            'connection' => (string)$connection,
            'connectionId' => (int)$connectionId,
            'expiresAt' => time() + $this->ttl,
        ];
        if (@file_put_contents($this->file($requestId), json_encode($payload), LOCK_EX) === false) {
            throw new \RuntimeException('查询取消登记失败');
        }
    }

    /** Return an unexpired entry only when the owner matches exactly. */
    public function find($requestId, $owner)
    {
        if (!$this->validRequestId($requestId)) {
            return null;
        }
        $file = $this->file($requestId);
        if (!is_file($file)) {
            return null;
        }
        $entry = json_decode((string)@file_get_contents($file), true);
        if (!is_array($entry) || empty($entry['expiresAt']) || (int)$entry['expiresAt'] < time()) {
            @unlink($file);
            return null;
        }
        if (!hash_equals((string)$entry['owner'], hash('sha256', (string)$owner))) {
            return null;
        }
        return $entry;
    }

    /** Remove the request entry after completion or cancellation. */
    public function remove($requestId)
    {
        if ($this->validRequestId($requestId)) {
            @unlink($this->file($requestId));
        }
    }

    private function file($requestId)
    {
        return $this->directory . '/' . hash('sha256', (string)$requestId) . '.json';
    }

    private function assertRequestId($requestId)
    {
        if (!$this->validRequestId($requestId)) {
            throw new \InvalidArgumentException('无效的查询请求标识');
        }
    }

    private function validRequestId($requestId)
    {
        return preg_match('/^[A-Za-z0-9._:-]{8,128}$/', (string)$requestId) === 1;
    }
}
