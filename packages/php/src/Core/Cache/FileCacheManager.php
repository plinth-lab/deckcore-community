<?php

namespace Plinth\DeckCore\Core\Cache;

/**
 * 文件缓存管理器
 *
 * 使用文件系统存储缓存，适合小规模应用
 */
class FileCacheManager implements CacheManagerInterface
{
    private $cacheDir;
    private $currentTags = [];

    public function __construct(?string $cacheDir = null)
    {
        $this->cacheDir = $cacheDir ?: sys_get_temp_dir() . '/flowdesk_cache';
        $this->ensureDirectory($this->cacheDir, 0700);
    }

    public function get(string $key)
    {
        $file = $this->getFilePath($key);

        if (!file_exists($file)) {
            return null;
        }

        $data = $this->readSerializedArray($file);
        if (!is_array($data) || !array_key_exists('expires_at', $data) || !array_key_exists('value', $data)) {
            $this->delete($key);
            return null;
        }

        // 检查是否过期
        if ($data['expires_at'] < time()) {
            $this->delete($key);
            return null;
        }

        return $data['value'];
    }

    public function set(string $key, $value, int $ttl): bool
    {
        $file = $this->getFilePath($key);
        $dir = dirname($file);

        $this->ensureDirectory($dir, 0700);

        $data = [
            'value' => $value,
            'expires_at' => time() + $ttl,
            'tags' => $this->currentTags,
        ];

        $result = $this->atomicWrite($file, serialize($data));

        // 如果有标签，记录标签映射
        if (!empty($this->currentTags)) {
            $this->addToTagIndex($key, $this->currentTags);
        }

        return $result;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function delete(string $key): bool
    {
        $file = $this->getFilePath($key);

        if (file_exists($file)) {
            return unlink($file);
        }

        return true;
    }

    public function remember(string $key, int $ttl, callable $callback)
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        $value = $callback();
        $this->set($key, $value, $ttl);

        return $value;
    }

    public function tags(array $tags): CacheManagerInterface
    {
        $clone = clone $this;
        $clone->currentTags = $tags;
        return $clone;
    }

    public function flush(): bool
    {
        if (empty($this->currentTags)) {
            // 清空所有缓存
            return $this->deleteDirectory($this->cacheDir . '/data');
        }

        // 清空指定标签的缓存
        foreach ($this->currentTags as $tag) {
            $keys = $this->getKeysForTag($tag);
            foreach ($keys as $key) {
                $this->delete($key);
            }
            $this->clearTagIndex($tag);
        }

        return true;
    }

    /**
     * 获取缓存文件路径
     */
    private function getFilePath(string $key): string
    {
        $hash = md5($key);
        $dir = substr($hash, 0, 2);
        return $this->cacheDir . '/data/' . $dir . '/' . $hash;
    }

    /**
     * 将键添加到标签索引
     */
    private function addToTagIndex(string $key, array $tags)
    {
        $tagDirectory = $this->cacheDir . '/tags';
        $this->ensureDirectory($tagDirectory, 0700);
        foreach ($tags as $tag) {
            $indexFile = $tagDirectory . '/' . md5($tag);
            $this->withIndexLock($indexFile, function () use ($indexFile, $key) {
                $keys = $this->readSerializedArray($indexFile);
                $keys = is_array($keys) ? $keys : [];
                if (!in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
                if (!$this->atomicWrite($indexFile, serialize($keys))) {
                    throw new \RuntimeException('DeckCore cache tag index cannot be written.');
                }
            });
        }
    }

    /**
     * 获取标签下的所有键
     */
    private function getKeysForTag(string $tag): array
    {
        $indexFile = $this->cacheDir . '/tags/' . md5($tag);

        if (!file_exists($indexFile)) {
            return [];
        }

        $keys = null;
        $this->withIndexLock($indexFile, function () use ($indexFile, &$keys) {
            $keys = $this->readSerializedArray($indexFile);
        });
        return is_array($keys) ? $keys : [];
    }

    /** 并发进程可同时创建同一目录；另一进程已创建时视为成功。 */
    private function ensureDirectory(string $directory, $mode = 0700)
    {
        if (is_dir($directory)) {
            @chmod($directory, $mode);
            return;
        }
        if (!@mkdir($directory, $mode, true) && !is_dir($directory)) {
            throw new \RuntimeException('DeckCore cache directory cannot be created: ' . $directory);
        }
        @chmod($directory, $mode);
    }

    /**
     * 清空标签索引
     */
    private function clearTagIndex(string $tag)
    {
        $indexFile = $this->cacheDir . '/tags/' . md5($tag);

        if (file_exists($indexFile)) {
            $this->withIndexLock($indexFile, function () use ($indexFile) {
                if (file_exists($indexFile)) {
                    unlink($indexFile);
                }
            });
        }
    }

    /**
     * 递归删除目录
     */
    private function deleteDirectory(string $dir): bool
    {
        if (!is_dir($dir)) {
            return true;
        }

        $files = array_diff(scandir($dir), ['.', '..']);

        foreach ($files as $file) {
            $path = $dir . '/' . $file;

            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                unlink($path);
            }
        }

        return rmdir($dir);
    }

    /**
     * 清理过期缓存（可定期调用）
     */
    public function gc(): int
    {
        $count = 0;
        $dataDir = $this->cacheDir . '/data';

        if (!is_dir($dataDir)) {
            return 0;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dataDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $data = $this->readSerializedArray($file->getPathname());
                if (!is_array($data) || !isset($data['expires_at']) || $data['expires_at'] < time()) {
                    unlink($file->getPathname());
                    $count++;
                }
            }
        }

        return $count;
    }

    private function readSerializedArray($file)
    {
        if (!is_file($file)) {
            return null;
        }
        $handle = @fopen($file, 'rb');
        if (!$handle) {
            return null;
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                return null;
            }
            $content = stream_get_contents($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        set_error_handler(function () {
            return true;
        });
        try {
            $value = unserialize($content);
        } finally {
            restore_error_handler();
        }
        return is_array($value) ? $value : null;
    }

    private function atomicWrite($file, $content)
    {
        $temporary = $file . '.tmp.' . str_replace('.', '', uniqid('', true));
        if (file_put_contents($temporary, $content, LOCK_EX) === false) {
            return false;
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $file)) {
            @unlink($temporary);
            return false;
        }
        return true;
    }

    private function withIndexLock($indexFile, callable $handler)
    {
        $lockFile = $indexFile . '.lock';
        $handle = fopen($lockFile, 'c');
        if (!$handle) {
            throw new \RuntimeException('DeckCore cache tag lock cannot be opened.');
        }
        @chmod($lockFile, 0600);
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('DeckCore cache tag lock cannot be acquired.');
            }
            call_user_func($handler);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }
}
