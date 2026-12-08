<?php

namespace Plinth\DeckCore\Core\Resource;

use Plinth\DeckCore\Core\Runtime\HostRuntime;

/**
 * 编译正式功能资源的中文业务目录。
 *
 * 模块标识直接使用稳定的中文业务名，不再维护英文 key 到展示名的第二套
 * 映射。字段配置、权限配置和菜单审计共用本目录，避免各自维护功能清单。
 */
class FeatureCatalog
{
    const MODULES = [
        '业务管理',
        '报表中心',
        '海外客服',
        '系统配置',
    ];

    /** @var string[]|null */
    private static $configuredModules = null;

    private $features = [];

    /**
     * @param ResourceDefinition[] $definitions 已注册资源。
     */
    public function __construct(array $definitions)
    {
        foreach ($definitions as $definition) {
            if (!$definition instanceof ResourceDefinition) {
                throw new \InvalidArgumentException('DeckCore feature catalog requires ResourceDefinition instances.');
            }

            $info = $definition->featureInfo();
            if (!$info['declared']) {
                // Demo、测试和未迁移资源没有正式功能身份，不进入字段或权限目录。
                continue;
            }
            if (!self::isModuleName($info['module'])) {
                throw new \InvalidArgumentException(
                    'DeckCore feature module must be one of: ' . implode('、', self::moduleNames())
                );
            }
            if ($info['inUse'] === null) {
                throw new \LogicException(
                    'DeckCore feature in-use state is not declared: ' . $definition->resourceId()
                );
            }

            $key = $definition->featureKey();
            if ($key === '') {
                throw new \InvalidArgumentException('DeckCore feature key must not be empty.');
            }
            if (isset($this->features[$key])) {
                throw new \InvalidArgumentException('Duplicate DeckCore feature key: ' . $key);
            }

            $this->features[$key] = [
                'key' => $key,
                'name' => $definition->resourceTitle(),
                'module' => $info['module'],
                'inUse' => $info['inUse'],
                'permissionFields' => $info['permissionFields'],
                'path' => $definition->pagePath(),
            ];
        }
    }

    /**
     * 允许宿主配置功能模块清单。
     *
     * @param string[] $modules
     * @return void
     */
    public static function configureModules(array $modules)
    {
        $normalized = [];
        foreach ($modules as $module) {
            $name = trim((string)$module);
            if ($name !== '' && !in_array($name, $normalized, true)) {
                $normalized[] = $name;
            }
        }
        self::$configuredModules = !empty($normalized) ? $normalized : null;
    }

    /**
     * 重置自定义功能模块清单。
     *
     * @return void
     */
    public static function resetModules()
    {
        self::$configuredModules = null;
    }

    /**
     * 返回允许使用的稳定中文模块名。
     *
     * @return string[]
     */
    public static function moduleNames()
    {
        if (self::$configuredModules !== null) {
            return self::$configuredModules;
        }
        $configured = HostRuntime::config('flowdesk.resource.featureModules', []);
        if (is_array($configured) && !empty($configured)) {
            $normalized = [];
            foreach ($configured as $module) {
                $name = trim((string)$module);
                if ($name !== '' && !in_array($name, $normalized, true)) {
                    $normalized[] = $name;
                }
            }
            if (!empty($normalized)) {
                return $normalized;
            }
        }
        return self::MODULES;
    }

    /**
     * @param string $module 模块标识。
     * @return bool
     */
    public static function isModuleName($module)
    {
        return in_array((string)$module, self::moduleNames(), true);
    }

    /**
     * 返回全部已声明功能，包含停用功能，供审计使用。
     *
     * @return array
     */
    public function features()
    {
        return array_values($this->features);
    }

    /**
     * 返回当前实际启用的功能，供菜单、字段配置和权限初始化使用。
     *
     * @return array
     */
    public function availableFeatures()
    {
        return array_values(array_filter($this->features, function (array $feature) {
            return $feature['inUse'];
        }));
    }

    /**
     * 返回四个中文模块及其中功能。
     *
     * 即使某个模块当前没有启用功能也保留空分组，避免前端因功能增减而改变
     * 模块列表。模块 key 与显示名完全相同，不提供英文别名。
     *
     * @param bool $includeUnused 是否包含已声明但停用的功能。
     * @return array
     */
    public function modules($includeUnused = false)
    {
        $modules = [];
        foreach (self::moduleNames() as $module) {
            $modules[$module] = [
                'key' => $module,
                'name' => $module,
                'features' => [],
            ];
        }

        foreach ($this->features as $feature) {
            if (!$includeUnused && !$feature['inUse']) {
                continue;
            }
            $modules[$feature['module']]['features'][] = $feature;
        }

        return array_values($modules);
    }

    /**
     * 按功能 key 查找已声明功能，包含停用功能。
     *
     * @param string $featureKey Controller 自动推导的 `module/controller`。
     * @return array|null
     */
    public function find($featureKey)
    {
        $featureKey = trim((string)$featureKey);
        return isset($this->features[$featureKey]) ? $this->features[$featureKey] : null;
    }

    /**
     * 只返回当前启用功能，供字段范围和权限配置校验。
     *
     * @param string $featureKey Controller 自动推导的 `module/controller`。
     * @return array|null
     */
    public function findAvailable($featureKey)
    {
        $feature = $this->find($featureKey);
        return $feature !== null && $feature['inUse'] ? $feature : null;
    }

    /**
     * @param string $featureKey Controller 自动推导的 `module/controller`。
     * @return bool
     */
    public function hasFeature($featureKey)
    {
        return $this->find($featureKey) !== null;
    }

    /**
     * @param string $featureKey Controller 自动推导的 `module/controller`。
     * @return bool
     */
    public function hasAvailableFeature($featureKey)
    {
        return $this->findAvailable($featureKey) !== null;
    }
}
