<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 基于本地 JSON 文件（带 flock 互斥锁）的轻量提案存储，支持零 DDL 迁移开箱启用。
 */
class FileExtensionFieldProposalStore implements ExtensionFieldProposalStoreInterface
{
    /** @var string */
    private $filePath;

    /**
     * @param string $filePath 存储文件路径
     */
    public function __construct($filePath)
    {
        $this->filePath = (string) $filePath;
    }

    public function put(array $proposal)
    {
        $id = isset($proposal['id']) ? (string) $proposal['id'] : '';
        if ($id === '') {
            throw new \InvalidArgumentException('proposal id is required');
        }
        $this->withLock(function (array $items) use ($id, $proposal) {
            $items[$id] = $proposal;
            return $items;
        });
        return $proposal;
    }

    public function get($id)
    {
        $items = $this->readAll();
        $key = (string) $id;
        return isset($items[$key]) && is_array($items[$key]) ? $items[$key] : null;
    }

    public function listByStatus($status = '')
    {
        $status = trim((string) $status);
        $items = array_values($this->readAll());
        if ($status !== '') {
            $items = array_values(array_filter($items, function ($item) use ($status) {
                return is_array($item) && isset($item['status']) && (string) $item['status'] === $status;
            }));
        }
        usort($items, function ($a, $b) {
            $ta = isset($a['created_at']) ? (string) $a['created_at'] : '';
            $tb = isset($b['created_at']) ? (string) $b['created_at'] : '';
            return strcmp($tb, $ta);
        });
        return $items;
    }

    /**
     * @return array<string, array>
     */
    private function readAll()
    {
        if (!is_file($this->filePath)) {
            return [];
        }
        $raw = @file_get_contents($this->filePath);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param callable $mutator fn(array $items): array
     * @return void
     */
    private function withLock(callable $mutator)
    {
        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fp = fopen($this->filePath, 'c+');
        if (!$fp) {
            throw new \RuntimeException('Failed to open proposal store: ' . $this->filePath);
        }
        try {
            flock($fp, LOCK_EX);
            rewind($fp);
            $raw = stream_get_contents($fp);
            $items = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];
            if (!is_array($items)) {
                $items = [];
            }
            $next = $mutator($items);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
