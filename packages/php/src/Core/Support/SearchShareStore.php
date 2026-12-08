<?php

namespace Plinth\DeckCore\Core\Support;

/**
 * Stores short-lived search shares with bounded payload/count quotas.
 *
 * A locked, size-bounded index replaces directory-wide scans. Share tokens remain
 * readable across authenticated accounts while owner keys are used only for quota.
 */
class SearchShareStore
{
    private $directory;
    private $ttlSeconds;
    private $maxPayloadBytes;
    private $maxPerOwner;
    private $maxGlobal;
    private $clock;
    private $tokenFactory;

    public function __construct(
        $directory,
        $ttlSeconds = 3600,
        $maxPayloadBytes = 65536,
        $maxPerOwner = 50,
        $maxGlobal = 1000,
        ?callable $clock = null,
        ?callable $tokenFactory = null
    ) {
        $this->directory = rtrim((string)$directory, '/\\');
        $this->ttlSeconds = max(1, (int)$ttlSeconds);
        $this->maxPayloadBytes = max(128, (int)$maxPayloadBytes);
        $this->maxPerOwner = max(1, (int)$maxPerOwner);
        $this->maxGlobal = max($this->maxPerOwner, (int)$maxGlobal);
        $this->clock = $clock ?: function () { return time(); };
        $this->tokenFactory = $tokenFactory ?: function () { return $this->newToken(); };
        $this->ensureDirectory();
    }

    /** Save one normalized share and atomically allocate owner/global quota. */
    public function save($ownerKey, array $payload)
    {
        $ownerKey = trim((string)$ownerKey);
        if ($ownerKey === '') {
            throw new \InvalidArgumentException('DeckCore search-share owner is required.');
        }
        $now = (int)call_user_func($this->clock);
        $expiresAt = $now + $this->ttlSeconds;
        $data = array_merge($payload, ['createdAt' => $now, 'expiresAt' => $expiresAt]);
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strlen($encoded) > $this->maxPayloadBytes) {
            throw new \InvalidArgumentException('DeckCore search-share payload is too large.');
        }

        return $this->withIndexLock(function () use ($ownerKey, $now, $expiresAt, $encoded) {
            $index = $this->readIndex();
            $entries = $this->pruneExpiredEntries($index['entries'], $now);
            $ownerCount = 0;
            foreach ($entries as $entry) {
                if (is_array($entry) && isset($entry['ownerKey']) && (string)$entry['ownerKey'] === $ownerKey) {
                    $ownerCount++;
                }
            }
            if ($ownerCount >= $this->maxPerOwner) {
                throw new \RuntimeException('DeckCore search-share owner quota exceeded.');
            }
            if (count($entries) >= $this->maxGlobal) {
                throw new \RuntimeException('DeckCore search-share global quota exceeded.');
            }

            $token = $this->availableToken($entries);
            $file = $this->shareFile($token);
            if (file_put_contents($file, $encoded, LOCK_EX) === false) {
                throw new \RuntimeException('DeckCore search-share write failed.');
            }
            @chmod($file, 0600);
            $entries[$token] = ['ownerKey' => $ownerKey, 'expiresAt' => $expiresAt];
            try {
                $this->writeIndex(['entries' => $entries]);
            } catch (\Throwable $exception) {
                @unlink($file);
                throw $exception;
            }
            return ['token' => $token, 'expiresAt' => $expiresAt];
        });
    }

    /** Load one token without enumerating unrelated shares. */
    public function load($token)
    {
        $token = (string)$token;
        if ($token === '' || strlen($token) > 64 || preg_match('/^[A-Za-z0-9_-]+$/', $token) !== 1) {
            return [];
        }
        $file = $this->shareFile($token);
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($file), true);
        $now = (int)call_user_func($this->clock);
        if (!is_array($data) || empty($data['expiresAt']) || (int)$data['expiresAt'] < $now) {
            @unlink($file);
            return [];
        }
        return $data;
    }

    private function withIndexLock(callable $callback)
    {
        $handle = @fopen($this->directory . '/.index.lock', 'c+');
        if (!$handle) {
            throw new \RuntimeException('DeckCore search-share lock is unavailable.');
        }
        @chmod($this->directory . '/.index.lock', 0600);
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new \RuntimeException('DeckCore search-share lock is unavailable.');
        }
        try {
            return call_user_func($callback);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function pruneExpiredEntries(array $entries, $now)
    {
        foreach ($entries as $token => $entry) {
            if (!is_array($entry) || empty($entry['expiresAt']) || (int)$entry['expiresAt'] < (int)$now) {
                @unlink($this->shareFile($token));
                unset($entries[$token]);
            }
        }
        return $entries;
    }

    private function readIndex()
    {
        $index = json_decode((string)@file_get_contents($this->indexFile()), true);
        return is_array($index) && isset($index['entries']) && is_array($index['entries'])
            ? $index
            : ['entries' => []];
    }

    private function writeIndex(array $index)
    {
        $encoded = json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || file_put_contents($this->indexFile(), $encoded, LOCK_EX) === false) {
            throw new \RuntimeException('DeckCore search-share index write failed.');
        }
        @chmod($this->indexFile(), 0600);
    }

    private function availableToken(array $entries)
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $token = (string)call_user_func($this->tokenFactory);
            if ($token !== '' && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $token) === 1
                && !isset($entries[$token]) && !is_file($this->shareFile($token))) {
                return $token;
            }
        }
        throw new \RuntimeException('DeckCore search-share token allocation failed.');
    }

    private function newToken()
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (\Throwable $exception) {
            return md5(uniqid('', true) . mt_rand());
        }
    }

    private function ensureDirectory()
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('DeckCore search-share directory is unavailable.');
        }
        @chmod($this->directory, 0700);
    }

    private function shareFile($token)
    {
        return $this->directory . '/' . (string)$token . '.json';
    }

    private function indexFile()
    {
        return $this->directory . '/.index.json';
    }
}
