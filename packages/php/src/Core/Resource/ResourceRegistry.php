<?php

namespace Plinth\DeckCore\Core\Resource;

use Plinth\DeckCore\Core\Routing\LegacyEntryRedirector;

/** Validates unique resource declarations and exposes their compiled menus and routes. */
class ResourceRegistry
{
    private $definitions;

    public function __construct(array $definitions)
    {
        $this->definitions = [];
        $pagePaths = [];
        foreach ($definitions as $definition) {
            if (!$definition instanceof ResourceDefinition) {
                throw new \InvalidArgumentException('DeckCore resources must be ResourceDefinition instances');
            }
            $menu = $definition->menu();
            $id = isset($menu['id']) ? (string)$menu['id'] : '';
            if ($id === '' || isset($this->definitions[$id])) {
                throw new \InvalidArgumentException('DeckCore resource id must be unique: ' . $id);
            }
            $pagePath = isset($menu['path']) ? (string)$menu['path'] : '';
            if ($pagePath === '' || isset($pagePaths[$pagePath])) {
                throw new \InvalidArgumentException('DeckCore resource page path must be unique: ' . $pagePath);
            }
            $pagePaths[$pagePath] = true;
            $this->definitions[$id] = $definition;
        }
    }

    public function definitions()
    {
        return array_values($this->definitions);
    }

    public function menus()
    {
        $groups = [];
        $sectionIndexes = [];
        foreach ($this->definitions as $definition) {
            $menu = $definition->menu();
            $groupId = isset($menu['group_id']) ? (string)$menu['group_id'] : 'flowdesk';
            if (!isset($groups[$groupId])) {
                $groups[$groupId] = [
                    'id' => $groupId,
                    'name' => isset($menu['group_name']) ? (string)$menu['group_name'] : 'DeckCore',
                    'icon' => isset($menu['group_icon']) ? (string)$menu['group_icon'] : '',
                    'path' => '',
                    'children' => [],
                ];
                $sectionIndexes[$groupId] = [];
            }
            $sectionId = isset($menu['section_id']) ? (string)$menu['section_id'] : '';
            $sectionName = isset($menu['section_name']) ? (string)$menu['section_name'] : '';
            $sectionIcon = isset($menu['section_icon']) ? (string)$menu['section_icon'] : '';
            unset($menu['group_id'], $menu['group_name'], $menu['group_icon']);
            unset($menu['section_id'], $menu['section_name'], $menu['section_icon']);
            if ($sectionId === '') {
                $groups[$groupId]['children'][] = $menu;
                continue;
            }

            if (!isset($sectionIndexes[$groupId][$sectionId])) {
                $sectionIndexes[$groupId][$sectionId] = count($groups[$groupId]['children']);
                $groups[$groupId]['children'][] = [
                    'id' => $sectionId,
                    'name' => $sectionName,
                    'icon' => $sectionIcon,
                    'path' => '',
                    'children' => [],
                ];
            }

            $sectionIndex = $sectionIndexes[$groupId][$sectionId];
            $section = &$groups[$groupId]['children'][$sectionIndex];
            if ($section['name'] !== $sectionName || $section['icon'] !== $sectionIcon) {
                throw new \LogicException('DeckCore resource section metadata conflicts: ' . $sectionId);
            }
            $section['children'][] = $menu;
            unset($section);
        }
        return array_values($groups);
    }

    public function routes()
    {
        $routes = [];
        foreach ($this->definitions as $definition) {
            foreach ($definition->routes() as $route) {
                $key = $route['method'] . ' ' . $route['path'];
                if (isset($routes[$key])) {
                    throw new \LogicException('Duplicate DeckCore resource route: ' . $key);
                }
                $routes[$key] = $route;
            }
        }
        return array_values($routes);
    }

    /**
     * Compile old AUC page permissions into DeckCore page-entry redirects.
     *
     * `permissionPath()` remains the single business declaration: it controls
     * menu visibility and lets a host reuse its existing GET menu URL after a
     * resource is migrated. Submit permissions are not part of this map.
     *
     * @return array Old absolute path keyed to its DeckCore page path.
     */
    public function legacyEntryMap()
    {
        $candidatesByEntry = [];
        foreach ($this->definitions as $definition) {
            $menu = $definition->menu();
            $target = isset($menu['path']) ? LegacyEntryRedirector::normalizePath($menu['path']) : '';
            $permissions = isset($menu['permissionPaths']) && is_array($menu['permissionPaths'])
                ? $menu['permissionPaths']
                : [];
            foreach ($permissions as $permission) {
                $entry = LegacyEntryRedirector::normalizePath($permission);
                if ($entry === '' || $target === '' || $entry === $target) {
                    continue;
                }
                $candidatesByEntry[$entry][$target] = $target;
            }
        }

        $entries = [];
        foreach ($candidatesByEntry as $entry => $targets) {
            $uniqueTargets = array_values($targets);
            if (count($uniqueTargets) === 1) {
                $entries[$entry] = $uniqueTargets[0];
                continue;
            }
            $owners = array_values(array_filter($uniqueTargets, function ($target) use ($entry) {
                return $this->entryMatchesTargetController($entry, $target);
            }));
            if (count($owners) === 1) {
                $entries[$entry] = $owners[0];
                continue;
            }
            throw new \LogicException('Duplicate DeckCore legacy page entry: ' . $entry);
        }

        return $entries;
    }

    /** 多个资源共享同一权限路径时，以控制器段匹配的原生资源作为旧入口跳转归属。 */
    private function entryMatchesTargetController($entryPath, $targetPath)
    {
        $entryParts = explode('/', trim((string)$entryPath, '/'));
        $targetParts = explode('/', trim((string)$targetPath, '/'));
        if (isset($targetParts[0]) && $targetParts[0] === 'flowdesk') {
            array_shift($targetParts);
        }
        return isset($entryParts[1], $targetParts[1])
            && $entryParts[1] !== ''
            && strtolower($entryParts[1]) === strtolower($targetParts[1]);
    }
}
