<?php

namespace Plinth\DeckCore\Core;

use Plinth\DeckCore\Core\Auth\AuthContext;
use Plinth\DeckCore\Core\Auth\AuthManager;
use Plinth\DeckCore\Core\Navigation\AdminMenuTree;
use Plinth\DeckCore\Core\Runtime\HostRuntime;

/** Compiles registered resources into the admin bootstrap menus, tabs and asset metadata. */
class AdminRuntime
{
    private $menuTree;

    public function __construct(?AdminMenuTree $menuTree = null)
    {
        $this->menuTree = $menuTree ?: new AdminMenuTree();
    }

    /** Compile the initial admin payload and resolve the active menu/tab consistently. */
    public function bootstrap($activeTabId = '', $activePath = '')
    {
        $menus = $this->menus();
        return [
            'menus' => $menus,
            'schemas' => [],
            'permissions' => [],
            'user' => $this->userContext(),
            'auth' => [
                'statusApi' => '/api/flowdesk/auth/status',
                'loginUrl' => '/flowdesk/auth/login?mode=popup',
                'pollIntervalMs' => 2000,
            ],
            'customPages' => $this->customPages(),
            'title' => (string)DeckCore::get()->config()->get('admin.title', 'DeckCore'),
            'homeCustomPageKey' => (string)DeckCore::get()->config()->get('admin.homeCustomPageKey', ''),
            'activeTabId' => $this->menuTree->resolveActiveTabId($menus, (string)$activeTabId, (string)$activePath),
        ];
    }

    /**
     * Return the menu tree supplied by the authoritative navigation provider.
     *
     * Provider failures fail closed instead of exposing local fallback menus.
     */
    public function menus()
    {
        $provider = DeckCore::get()->config()->get('admin.menusProvider');
        if (is_callable($provider)) {
            try {
                $provided = $provider();
            } catch (\Throwable $exception) {
                return [];
            }
            return is_array($provided) ? $this->normalizeMenus($provided) : [];
        }

        $registered = DeckCore::get()->config()->get('admin.menus', []);
        return $this->normalizeMenus(is_array($registered) ? $registered : []);
    }

    private function customPages()
    {
        $entries = DeckCore::get()->config()->get('admin.customPages', []);
        if (!is_array($entries)) {
            return [];
        }
        $result = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $key = isset($entry['key']) ? trim((string)$entry['key']) : '';
            $module = isset($entry['module']) ? trim((string)$entry['module']) : '';
            if ($key === '' || $module === '') {
                continue;
            }
            $result[] = ['key' => $key, 'module' => $module];
        }
        return $result;
    }

    private function normalizeMenus(array $menus)
    {
        return $this->menuTree->normalize($menus, function (array $item) {
            $authorizationPath = !empty($item['schemaApi']) ? $item['schemaApi'] : $item['path'];
            return !AuthManager::configured() || AuthManager::authorize($authorizationPath, 'GET');
        });
    }

    /**
     * Merge an external menu tree ahead of the registered resource menus,
     * dropping registered leaves already covered by the external tree's path.
     *
     * @return array Combined menu tree.
     */
    public function mergeProvidedMenus(array $providedMenus, array $registeredMenus)
    {
        return $this->menuTree->merge($providedMenus, $registeredMenus);
    }

    private function userContext()
    {
        $status = AuthContext::enrich(AuthManager::status());
        $info = isset($status['user']) && is_array($status['user']) ? $status['user'] : [];
        $username = isset($info['nickname']) ? (string)$info['nickname'] : '';
        if ($username === '' && isset($info['username'])) {
            $username = (string)$info['username'];
        }
        $aucUsername = isset($info['user_name']) && (string)$info['user_name'] !== ''
            ? (string)$info['user_name']
            : (isset($info['username']) ? (string)$info['username'] : '');
        $roleTags = $aucUsername !== '' ? HostRuntime::resolveRoleTags($aucUsername) : [];
        $roles = isset($info['roles']) && is_array($info['roles']) ? array_values($info['roles']) : [];
        $isAdmin = in_array('admin', $roleTags, true)
            || in_array('1', array_map('strval', $roles), true)
            || in_array('admin', array_map('strtolower', array_map('strval', $roles)), true);
        $isTech = $isAdmin || in_array('tech', $roleTags, true);

        return [
            'username' => $username === '' ? '用户' : $username,
            'aucUsername' => $aucUsername,
            'roles' => $roles,
            'roleTags' => $roleTags,
            'isAdmin' => $isAdmin,
            'isTech' => $isTech,
            'subjectCacheKey' => isset($status['subjectCacheKey']) ? (string)$status['subjectCacheKey'] : '',
            'sessionRevision' => isset($status['sessionRevision']) ? (string)$status['sessionRevision'] : '',
            'changePasswordUrl' => isset($status['changePasswordUrl']) ? (string)$status['changePasswordUrl'] : '',
            'logoutUrl' => isset($status['logoutUrl']) ? (string)$status['logoutUrl'] : '/flowdesk/auth/logout',
        ];
    }
}
