<?php

namespace Plinth\DeckCore\Notification;

use Plinth\DeckCore\Core\Runtime\HostRuntime;

/**
 * Unified single-table in-app notification store for DeckCore:
 * - Primary: MySQL table `flowdesk_notification` (auto-DDL, indexed by recipient + is_read + id)
 * - Fallback: atomic JSON file at runtime/flowdesk_notifications/store.json
 */
class NotificationStore
{
    /** @var string 'mysql'|'json' */
    private $driver = 'json';
    /** @var mixed */
    private $db = null;
    /** @var bool */
    private static $ddlChecked = false;

    public function __construct()
    {
        $pref = strtolower(trim((string)HostRuntime::config('data_export.storage.notification', '')));
        if ($pref !== 'json' && HostRuntime::hasDbResolver()) {
            try {
                $db = HostRuntime::db();
                if ($db !== null) {
                    $this->ensureTable($db);
                    $this->db = $db;
                    $this->driver = 'mysql';
                }
            } catch (\Throwable $e) {
                $this->db = null;
                $this->driver = 'json';
            }
        }
    }

    public function driver()
    {
        return $this->driver;
    }

    /** Convenience one-liner for any controller or async task to emit an in-app notification. */
    public static function send($recipient, $category, $title, $content, $linkType = '', $linkTarget = '', $sender = 'system')
    {
        $recipient = trim((string)$recipient);
        if ($recipient === '') {
            return null;
        }
        try {
            $store = new self();
            $pushed = $store->push([
                'recipient' => $recipient,
                'category' => (string)$category,
                'title' => (string)$title,
                'content' => (string)$content,
                'link_type' => (string)$linkType,
                'link_target' => (string)$linkTarget,
                'sender' => (string)$sender,
                'is_read' => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            if (self::getFeishuSync($recipient) && class_exists('\\Plinth\\DeckCore\\DataExport\\FeishuAlertNotifier')) {
                \Plinth\DeckCore\DataExport\FeishuAlertNotifier::notifyInAppMessage(
                    $recipient,
                    (string)$title,
                    (string)$content,
                    (string)$linkType,
                    (string)$linkTarget
                );
            }
            return $pushed;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function getFeishuSync($username)
    {
        $u = trim((string)$username);
        if ($u === '') {
            return false;
        }
        $prefs = self::loadPrefs();
        return !empty($prefs[$u]['feishu_sync']);
    }

    public static function setFeishuSync($username, $enabled)
    {
        $u = trim((string)$username);
        if ($u === '') {
            return false;
        }
        $path = self::prefsPath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            return false;
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                return false;
            }
            rewind($fp);
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            $prefs = is_array($decoded) ? $decoded : [];
            $prefs[$u] = [
                'feishu_sync' => (bool)$enabled,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $encoded = json_encode($prefs, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            if ($encoded === false) {
                return false;
            }
            rewind($fp);
            if (!ftruncate($fp, 0) || fwrite($fp, $encoded) === false) {
                return false;
            }
            fflush($fp);
            return true;
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    private static function prefsPath()
    {
        $root = HostRuntime::rootPath();
        return $root . '/runtime/flowdesk_notifications/prefs.json';
    }

    private static function loadPrefs()
    {
        $path = self::prefsPath();
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    private function ensureTable($db)
    {
        if (self::$ddlChecked) {
            return;
        }
        $sentinel = dirname(self::prefsPath()) . '/.ddl_ok';
        if (is_file($sentinel)) {
            self::$ddlChecked = true;
            return;
        }
        $db->execute("CREATE TABLE IF NOT EXISTS `flowdesk_notification` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `recipient` VARCHAR(64) NOT NULL,
            `category` VARCHAR(32) NOT NULL DEFAULT 'system',
            `title` VARCHAR(255) NOT NULL DEFAULT '',
            `content` TEXT,
            `link_type` VARCHAR(32) NOT NULL DEFAULT '',
            `link_target` VARCHAR(255) NOT NULL DEFAULT '',
            `is_read` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            `sender` VARCHAR(64) NOT NULL DEFAULT 'system',
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_recipient_read_id` (`recipient`, `is_read`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $dir = dirname($sentinel);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($sentinel, (string)time());
        self::$ddlChecked = true;
    }

    public function push(array $item)
    {
        if ($this->driver === 'mysql') {
            $id = (int)$this->db->table('flowdesk_notification')->insertGetId([
                'recipient' => $item['recipient'],
                'category' => $item['category'],
                'title' => $item['title'],
                'content' => $item['content'],
                'link_type' => $item['link_type'],
                'link_target' => $item['link_target'],
                'is_read' => 0,
                'sender' => $item['sender'],
                'created_at' => $item['created_at'],
            ]);
            $item['id'] = $id;
            return $item;
        }

        return $this->mutateJson(function (array &$store) use ($item) {
            $id = (int)$store['seq'];
            $store['seq'] = $id + 1;
            $item['id'] = $id;
            $store['items'][] = $item;
            // Keep JSON store bounded to last 500 notifications
            if (count($store['items']) > 500) {
                $store['items'] = array_slice($store['items'], -500);
            }
            return $item;
        });
    }

    public function listForUser($recipient, $unreadOnly = false, $limit = 30)
    {
        $recipient = trim((string)$recipient);
        $limit = max(1, min(100, (int)$limit));
        if ($this->driver === 'mysql') {
            $query = $this->db->table('flowdesk_notification')
                ->where('recipient', $recipient);
            if ($unreadOnly) {
                $query->where('is_read', 0);
            }
            $rows = $query->order('id desc')->limit($limit)->select();
            $unread = (int)$this->db->table('flowdesk_notification')
                ->where('recipient', $recipient)
                ->where('is_read', 0)
                ->count();
            return [
                'items' => array_map([$this, 'normalizeItem'], is_array($rows) ? $rows : []),
                'unread_count' => $unread,
                'storage_driver' => 'mysql',
            ];
        }

        $store = $this->loadJson();
        $all = array_values(array_filter($store['items'], function ($x) use ($recipient) {
            return isset($x['recipient']) && (string)$x['recipient'] === $recipient;
        }));
        usort($all, function ($a, $b) {
            return (int)$b['id'] - (int)$a['id'];
        });
        $unread = 0;
        foreach ($all as $row) {
            if (empty($row['is_read'])) {
                $unread++;
            }
        }
        if ($unreadOnly) {
            $all = array_values(array_filter($all, function ($x) {
                return empty($x['is_read']);
            }));
        }
        return [
            'items' => array_map([$this, 'normalizeItem'], array_slice($all, 0, $limit)),
            'unread_count' => $unread,
            'storage_driver' => 'json',
        ];
    }

    public function markRead($recipient, $id = 0, $all = false)
    {
        $recipient = trim((string)$recipient);
        $id = (int)$id;
        if ($recipient === '' || (!$all && $id <= 0)) {
            return;
        }
        if ($this->driver === 'mysql') {
            $query = $this->db->table('flowdesk_notification')
                ->where('recipient', $recipient)
                ->where('is_read', 0);
            if (!$all) {
                $query->where('id', $id);
            }
            $query->update(['is_read' => 1]);
            return;
        }
        $this->mutateJson(function (array &$store) use ($recipient, $id, $all) {
            foreach ($store['items'] as &$item) {
                if ((string)$item['recipient'] !== $recipient) {
                    continue;
                }
                if ($all || (int)$item['id'] === $id) {
                    $item['is_read'] = 1;
                }
            }
            unset($item);
        });
    }

    private function mutateJson(callable $mutator)
    {
        $file = $this->jsonFile();
        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            throw new \RuntimeException('无法打开通知存储文件: ' . $file);
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                throw new \RuntimeException('无法获取通知存储文件锁');
            }
            rewind($fp);
            $raw = stream_get_contents($fp);
            $data = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
                $data = ['seq' => 1, 'items' => []];
            }
            if (!isset($data['seq']) || (int)$data['seq'] < 1) {
                $data['seq'] = 1;
            }
            $result = $mutator($data);
            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            if ($encoded === false) {
                throw new \RuntimeException('序列化通知存储失败');
            }
            rewind($fp);
            if (!ftruncate($fp, 0) || fwrite($fp, $encoded) === false) {
                throw new \RuntimeException('写入通知存储失败');
            }
            fflush($fp);
            return $result;
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    private function normalizeItem(array $row)
    {
        return [
            'id' => (int)(isset($row['id']) ? $row['id'] : 0),
            'recipient' => isset($row['recipient']) ? (string)$row['recipient'] : '',
            'category' => isset($row['category']) ? (string)$row['category'] : 'system',
            'title' => isset($row['title']) ? (string)$row['title'] : '',
            'content' => isset($row['content']) ? (string)$row['content'] : '',
            'link_type' => isset($row['link_type']) ? (string)$row['link_type'] : '',
            'link_target' => isset($row['link_target']) ? (string)$row['link_target'] : '',
            'is_read' => !empty($row['is_read']),
            'sender' => isset($row['sender']) ? (string)$row['sender'] : 'system',
            'created_at' => isset($row['created_at']) ? (string)$row['created_at'] : '',
        ];
    }

    private function jsonFile()
    {
        $root = HostRuntime::rootPath();
        $dir = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'flowdesk_notifications';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . DIRECTORY_SEPARATOR . 'store.json';
    }

    private function loadJson()
    {
        $file = $this->jsonFile();
        if (!is_file($file)) {
            return ['seq' => 1, 'items' => []];
        }
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !isset($decoded['items']) || !is_array($decoded['items'])) {
            return ['seq' => 1, 'items' => []];
        }
        $decoded['seq'] = isset($decoded['seq']) ? (int)$decoded['seq'] : 100;
        return $decoded;
    }

    private function saveJson(array $data)
    {
        $file = $this->jsonFile();
        $tmp = $file . '.tmp.' . getmypid();
        @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
        @rename($tmp, $file);
    }
}
