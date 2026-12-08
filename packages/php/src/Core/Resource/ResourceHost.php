<?php

namespace Plinth\DeckCore\Core\Resource;

use Plinth\DeckCore\Core\Routing\LegacyEntryRedirector;

/**
 * Composes resource definitions for a ThinkPHP host and exposes one compiled contract.
 *
 * The host may provide several independent definition groups, for example formal
 * FlowAdmin/FlowReport resources and temporary demo/module resources. Formal owners
 * can replace temporary definitions by page path or legacy permission path without
 * making the application layer reimplement menu, route, or redirect compilation.
 */
class ResourceHost
{
    private $registry;

    /**
     * Build a host from ordered provider groups.
     *
     * A plain group is retained as-is. A structured group may provide
     * `definitions` and `replacedBy`; only that source group is filtered by its
     * owners. This keeps formal resources intact while allowing temporary Demo
     * and module resources to disappear when a migrated page takes ownership.
     *
     * @param array $groups ResourceDefinition[] or provider descriptors.
     * @return ResourceHost
     */
    public static function compose(array $groups)
    {
        $definitions = [];
        foreach ($groups as $group) {
            $owners = [];
            if (self::isDescriptor($group)) {
                $owners = self::flattenGroups(isset($group['replacedBy']) ? $group['replacedBy'] : []);
                $group = isset($group['definitions']) ? $group['definitions'] : [];
            }
            $group = self::assertDefinitions($group);
            if ($owners) {
                $group = self::withoutReplacedDefinitions($group, $owners);
            }
            $definitions = array_merge($definitions, $group);
        }

        return new static(new ResourceRegistry($definitions));
    }

    public function __construct(ResourceRegistry $registry)
    {
        $this->registry = $registry;
    }

    /** @return ResourceRegistry */
    public function registry()
    {
        return $this->registry;
    }

    /** @return ResourceDefinition[] */
    public function definitions()
    {
        return $this->registry->definitions();
    }

    /** @return array */
    public function menus()
    {
        return $this->registry->menus();
    }

    /** @return array */
    public function routes()
    {
        return $this->registry->routes();
    }

    /** @return array */
    public function legacyEntryMap()
    {
        return $this->registry->legacyEntryMap();
    }

    /**
     * @param array $groups
     * @return ResourceDefinition[]
     */
    private static function flattenGroups(array $groups)
    {
        $definitions = [];
        foreach ($groups as $group) {
            $definitions = array_merge($definitions, self::assertDefinitions($group));
        }
        return $definitions;
    }

    /**
     * @param mixed $group
     * @return bool
     */
    private static function isDescriptor($group)
    {
        return is_array($group)
            && (array_key_exists('definitions', $group) || array_key_exists('replacedBy', $group));
    }

    /**
     * Validate a definition group before it reaches ResourceRegistry.
     *
     * Keeping this check here produces a host-level error close to the faulty
     * provider instead of an opaque array_merge/type error during compilation.
     *
     * @param mixed $definitions
     * @return ResourceDefinition[]
     */
    private static function assertDefinitions($definitions)
    {
        if (!is_array($definitions)) {
            throw new \InvalidArgumentException('DeckCore resource provider must return an array.');
        }
        foreach ($definitions as $definition) {
            if (!$definition instanceof ResourceDefinition) {
                throw new \InvalidArgumentException('DeckCore resource providers must return ResourceDefinition instances.');
            }
        }
        return array_values($definitions);
    }

    /**
     * Remove temporary definitions whose page or legacy entry is owned by a formal resource.
     *
     * @param ResourceDefinition[] $candidates
     * @param ResourceDefinition[] $owners
     * @return ResourceDefinition[]
     */
    private static function withoutReplacedDefinitions(array $candidates, array $owners)
    {
        $ownedPages = [];
        $ownedEntries = [];
        foreach ($owners as $owner) {
            $menu = $owner->menu();
            $pagePath = LegacyEntryRedirector::normalizePath(isset($menu['path']) ? $menu['path'] : '');
            if ($pagePath !== '') {
                $ownedPages[$pagePath] = true;
            }
            foreach (isset($menu['permissionPaths']) && is_array($menu['permissionPaths'])
                ? $menu['permissionPaths'] : [] as $permissionPath) {
                $entryPath = LegacyEntryRedirector::normalizePath($permissionPath);
                if ($entryPath !== '') {
                    $ownedEntries[$entryPath] = true;
                }
            }
        }

        return array_values(array_filter($candidates, function (ResourceDefinition $candidate) use ($ownedPages, $ownedEntries) {
            $menu = $candidate->menu();
            $pagePath = LegacyEntryRedirector::normalizePath(isset($menu['path']) ? $menu['path'] : '');
            if ($pagePath !== '' && isset($ownedPages[$pagePath])) {
                return false;
            }
            foreach (isset($menu['permissionPaths']) && is_array($menu['permissionPaths'])
                ? $menu['permissionPaths'] : [] as $permissionPath) {
                $entryPath = LegacyEntryRedirector::normalizePath($permissionPath);
                if ($entryPath !== '' && isset($ownedEntries[$entryPath])) {
                    return false;
                }
            }
            return true;
        }));
    }
}
