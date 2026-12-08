<?php

namespace Plinth\DeckCore\Core\Navigation;

/**
 * Normalizes and resolves the generic admin menu tree used by DeckCore.
 *
 * Menu providers may add authorization-specific filtering through the optional
 * callback. The tree itself remains independent from AUC, controllers and
 * application modules so the runtime only coordinates providers and payloads.
 */
class AdminMenuTree
{
    /**
     * Normalize provider/configured menu entries and discard invalid leaves.
     *
     * @param array $menus Raw menu entries.
     * @param callable|null $authorize Optional leaf callback receiving the normalized item.
     * @return array
     */
    public function normalize(array $menus, ?callable $authorize = null)
    {
        $normalized = [];
        foreach ($menus as $index => $menu) {
            if (!is_array($menu)) {
                continue;
            }
            $item = $this->normalizeItem($menu, 'flowdesk-config-' . $index, $authorize);
            if ($item !== null) {
                $normalized[] = $item;
            }
        }
        return $normalized;
    }

    /**
     * Merge an external menu tree ahead of registered resource menus.
     * Registered leaves already covered by an external path are removed.
     *
     * @param array $providedMenus Authoritative/provider menu tree.
     * @param array $registeredMenus DeckCore registered resource menus.
     * @return array
     */
    public function merge(array $providedMenus, array $registeredMenus)
    {
        $coveredPaths = $this->collectLeafPaths($providedMenus);
        $merged = $providedMenus;
        foreach ($registeredMenus as $group) {
            if (!is_array($group)) {
                continue;
            }
            $kept = $this->dropCoveredLeaves($group, $coveredPaths);
            if ($kept !== null) {
                $merged[] = $kept;
            }
        }
        return $merged;
    }

    /**
     * Resolve a stable active tab id from an explicit id or current path.
     *
     * @param array $menus Normalized menu tree.
     * @param string $activeTabId Requested tab id.
     * @param string $activePath Current request path.
     * @return string
     */
    public function resolveActiveTabId(array $menus, $activeTabId, $activePath)
    {
        $activeTabId = (string)$activeTabId;
        $activePath = (string)$activePath;
        if ($activeTabId !== '' && $this->findById($menus, $activeTabId) !== null) {
            return $activeTabId;
        }

        if ($activePath !== '') {
            $menu = $this->findByPath($menus, $activePath);
            if ($menu !== null && !empty($menu['id'])) {
                return (string)$menu['id'];
            }
        }

        return $activeTabId;
    }

    /** Normalize absolute URLs, query strings and slash variants to a path key. */
    public function normalizePath($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            return '';
        }

        $parts = parse_url($url);
        return '/' . trim(isset($parts['path']) ? (string)$parts['path'] : $url, '/');
    }

    private function normalizeItem(array $menu, $fallbackId, ?callable $authorize = null)
    {
        $name = isset($menu['name']) ? (string)$menu['name'] : '';
        $id = isset($menu['id']) && $menu['id'] !== ''
            ? (string)$menu['id']
            : $fallbackId . '-' . substr(md5($name), 0, 8);

        $item = [
            'id' => $id,
            'name' => $name,
            'icon' => isset($menu['icon']) ? (string)$menu['icon'] : '',
            'path' => isset($menu['path']) ? (string)$menu['path'] : '',
        ];
        // Resource actions address a stable id, while the authorized AUC id owns tabs.
        // Preserve the alias through bootstrap normalization and the same leaf authorization.
        if (!empty($menu['resourceMenuId'])) {
            $item['resourceMenuId'] = (string)$menu['resourceMenuId'];
        }
        if (!empty($menu['permissionExempt'])) {
            $item['permissionExempt'] = true;
        }

        if (!empty($menu['schemaApi'])) {
            $item['schemaApi'] = (string)$menu['schemaApi'];
            $item['contentType'] = 'schema';
        }
        if (!empty($menu['listApi'])) {
            $item['listApi'] = (string)$menu['listApi'];
        }
        if (isset($menu['contentType']) && (string)$menu['contentType'] === 'custom') {
            $customPageKey = isset($menu['customPageKey']) ? trim((string)$menu['customPageKey']) : '';
            if ($customPageKey !== '') {
                $item['contentType'] = 'custom';
                $item['customPageKey'] = $customPageKey;
                unset($item['schemaApi'], $item['listApi']);
            }
        }

        $children = [];
        if (!empty($menu['children']) && is_array($menu['children'])) {
            foreach ($menu['children'] as $childIndex => $child) {
                if (!is_array($child)) {
                    continue;
                }
                $childItem = $this->normalizeItem($child, $id . '-' . $childIndex, $authorize);
                if ($childItem !== null) {
                    $children[] = $childItem;
                }
            }
        }
        if ($children) {
            $item['children'] = $children;
        } else {
            // DeckCore 只接管 schema/custom 菜单；无注册行为的旧叶子页回退为 iframe，避免默认按空 schema 渲染。
            if (!empty($item['path']) && empty($item['schemaApi']) && empty($item['customPageKey'])) {
                $item['contentType'] = 'iframe';
                $item['iframeUrl'] = $this->normalizePath($item['path']);
            }
            if ($authorize !== null && empty($item['permissionExempt']) && !call_user_func($authorize, $item)) {
                return null;
            }
        }

        return $item;
    }

    private function collectLeafPaths(array $nodes)
    {
        $paths = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (!empty($node['path'])) {
                $paths[$this->normalizePath($node['path'])] = true;
            }
            if (!empty($node['children']) && is_array($node['children'])) {
                foreach ($this->collectLeafPaths($node['children']) as $path) {
                    $paths[$path] = true;
                }
            }
        }
        return array_keys($paths);
    }

    private function dropCoveredLeaves(array $node, array $coveredPaths)
    {
        if (empty($node['children']) || !is_array($node['children'])) {
            if (!empty($node['path']) && in_array($this->normalizePath($node['path']), $coveredPaths, true)) {
                return null;
            }
            return $node;
        }

        $children = [];
        foreach ($node['children'] as $child) {
            if (!is_array($child)) {
                continue;
            }
            $kept = $this->dropCoveredLeaves($child, $coveredPaths);
            if ($kept !== null) {
                $children[] = $kept;
            }
        }
        if ($children === []) {
            return null;
        }
        $node['children'] = $children;
        return $node;
    }

    private function findById(array $menus, $id)
    {
        foreach ($menus as $menu) {
            if (!is_array($menu)) {
                continue;
            }
            if (isset($menu['id']) && (string)$menu['id'] === (string)$id) {
                return $menu;
            }
            if (!empty($menu['children']) && is_array($menu['children'])) {
                $found = $this->findById($menu['children'], $id);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    private function findByPath(array $menus, $path)
    {
        $pathKey = $this->normalizePath($path);
        foreach ($menus as $menu) {
            if (!is_array($menu)) {
                continue;
            }
            if (!empty($menu['path']) && $this->normalizePath($menu['path']) === $pathKey) {
                return $menu;
            }
            if (!empty($menu['children']) && is_array($menu['children'])) {
                $found = $this->findByPath($menu['children'], $path);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }
}
