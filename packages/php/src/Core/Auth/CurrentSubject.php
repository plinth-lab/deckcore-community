<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * Normalizes the current authenticated identity for permission and data-scope consumers.
 *
 * Framework-agnostic: reads from AuthManager::status() by default, and supports
 * request-scoped overrides for stateless runtimes (PSR-7, Swoole, Workerman, tests).
 */
class CurrentSubject
{
    /** @var array|null */
    private static $override = null;

    /**
     * Override the resolved subject for the current request/test scope.
     * Pass null to clear the override.
     *
     * @param array|null $subject Normalized subject array or raw userInfo array.
     * @return void
     */
    public static function setOverride(?array $subject)
    {
        if ($subject === null) {
            self::$override = null;
            return;
        }
        if (array_key_exists('subjectKey', $subject) && array_key_exists('roleKeys', $subject)) {
            self::$override = $subject;
            return;
        }
        self::$override = self::fromUserInfo($subject);
    }

    /** Clear any request-scoped subject override. */
    public static function clearOverride()
    {
        self::$override = null;
    }

    /** Read and normalize the current subject from override or the configured auth adapter. */
    public static function get()
    {
        if (self::$override !== null) {
            return self::$override;
        }
        $status = AuthManager::status();
        $userInfo = isset($status['user']) && is_array($status['user']) ? $status['user'] : [];
        return self::fromUserInfo($userInfo);
    }

    /** Convert host user fields into the stable permission and data-scope subject shape. */
    public static function fromUserInfo(array $userInfo)
    {
        $userName = isset($userInfo['user_name']) ? (string)$userInfo['user_name'] : '';
        if ($userName === '' && isset($userInfo['username'])) {
            $userName = (string)$userInfo['username'];
        }
        if ($userName === '' && isset($userInfo['userName'])) {
            $userName = (string)$userInfo['userName'];
        }

        $roles = self::stringList(isset($userInfo['roles']) ? $userInfo['roles'] : []);
        $groups = self::groupKeys($userInfo);

        return [
            'subjectKey' => $userName,
            'aucUsername' => $userName,
            'userName' => $userName,
            'roleKeys' => $roles,
            'roleIds' => $roles,
            'groupKeys' => $groups,
            'groupIds' => $groups,
            'permissionPaths' => self::stringList(isset($userInfo['permissionPaths']) ? $userInfo['permissionPaths'] : []),
            'raw' => $userInfo,
        ];
    }

    private static function groupKeys(array $userInfo)
    {
        $keys = [];
        if (isset($userInfo['group_id'])) {
            $keys[] = $userInfo['group_id'];
        }
        if (isset($userInfo['group_name'])) {
            $keys[] = $userInfo['group_name'];
        }
        if (isset($userInfo['group_ids']) && is_array($userInfo['group_ids'])) {
            $keys = array_merge($keys, $userInfo['group_ids']);
        }
        if (isset($userInfo['group_names']) && is_array($userInfo['group_names'])) {
            $keys = array_merge($keys, $userInfo['group_names']);
        }

        return self::stringList($keys);
    }

    private static function stringList($values)
    {
        if (!is_array($values)) {
            return [];
        }

        $list = [];
        foreach ($values as $value) {
            if (is_array($value)) {
                $value = self::arrayIdentity($value);
            }
            if ($value === '' || $value === null) {
                continue;
            }
            $list[] = (string)$value;
        }

        return array_values(array_unique($list));
    }

    private static function arrayIdentity(array $value)
    {
        foreach (['role_key', 'role_name', 'group_key', 'group_name', 'name', 'id'] as $key) {
            if (isset($value[$key]) && $value[$key] !== '') {
                return $value[$key];
            }
        }

        return '';
    }
}
