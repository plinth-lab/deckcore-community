<?php

namespace Plinth\DeckCore\Core;

use Plinth\DeckCore\Core\Config\FeatureGate;
use Plinth\DeckCore\Core\Config\DeckCoreConfig;
use Plinth\DeckCore\Core\DataScope\DataScopeResolver;
use Plinth\DeckCore\Core\Page\PageSchema;
use Plinth\DeckCore\Core\Permission\FieldPermissionResolver;
use Plinth\DeckCore\Core\Preference\TablePreferenceService;

/**
 * DeckCore 入口。
 *
 * 业务页面统一从 `DeckCore::page()` 开始声明。
 */
class DeckCore
{
    private static $instance;

    private $config;
    private $featureGate;
    private $tablePreferenceService;
    private $fieldPermissionResolver;
    private $dataScopeResolver;

    /** 返回当前进程的 DeckCore 配置入口。 */
    public static function get()
    {
        if (!self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function __construct()
    {
        $this->reset();
    }

    /** 替换框架配置并清空依赖该配置的延迟服务实例。 */
    public function configure(array $config)
    {
        $this->config = new DeckCoreConfig($config);
        $this->featureGate = new FeatureGate($this->config);
        $this->clearServices();

        return $this;
    }

    /** 恢复默认配置，主要用于测试隔离和宿主重新初始化。 */
    public function reset()
    {
        $this->config = new DeckCoreConfig();
        $this->featureGate = new FeatureGate($this->config);
        $this->clearServices();

        return $this;
    }

    public function config()
    {
        return $this->config;
    }

    public function featureGate()
    {
        return $this->featureGate;
    }

    public function tablePreferences()
    {
        if ($this->tablePreferenceService) {
            return $this->tablePreferenceService;
        }

        $store = $this->config->get('features.tablePreferences.store');
        if (!$this->featureGate->isEnabled('backendTablePreferences') || !$store) {
            throw new \RuntimeException('DeckCore backend table preferences are not configured.');
        }

        $this->tablePreferenceService = new TablePreferenceService($store);
        return $this->tablePreferenceService;
    }

    public function fieldPermissions()
    {
        if ($this->fieldPermissionResolver) {
            return $this->fieldPermissionResolver;
        }

        $repository = $this->config->get('features.fieldPermissions.repository');
        if (!$this->featureGate->isEnabled('fieldPermissions') || !$repository) {
            throw new \RuntimeException('DeckCore field permission repository is not configured.');
        }

        $defaults = $this->config->get('features.fieldPermissions.defaults', []);
        $this->fieldPermissionResolver = new FieldPermissionResolver($repository, is_array($defaults) ? $defaults : []);
        return $this->fieldPermissionResolver;
    }

    public function dataScope()
    {
        if ($this->dataScopeResolver) {
            return $this->dataScopeResolver;
        }

        $repository = $this->config->get('features.dataScope.repository');
        if (!$this->featureGate->isEnabled('dataScope') || !$repository) {
            throw new \RuntimeException('DeckCore data scope repository is not configured.');
        }

        $subjectMapper = $this->config->get('features.dataScope.subjectMapper');
        $valueMapper = $this->config->get('features.dataScope.valueMapper');
        $motherToAppsResolver = $this->config->get('features.dataScope.motherToAppsResolver');
        $failClosedFields = $this->config->get('features.dataScope.failClosedFields', []);
        $hierarchy = $this->config->get('features.dataScope.hierarchy', []);
        $this->dataScopeResolver = new DataScopeResolver(
            $repository,
            $subjectMapper instanceof \Plinth\DeckCore\Core\DataScope\DataScopeSubjectMapperInterface ? $subjectMapper : null,
            $valueMapper instanceof \Plinth\DeckCore\Core\DataScope\DataScopeValueMapperInterface ? $valueMapper : null,
            (string)$this->config->get('features.dataScope.sharedFeatureKey', ''),
            is_callable($motherToAppsResolver) ? $motherToAppsResolver : null,
            is_array($failClosedFields) ? $failClosedFields : [],
            is_array($hierarchy) ? $hierarchy : []
        );
        return $this->dataScopeResolver;
    }

    /** 创建业务页面 schema；Controller 应从此方法开始声明页面。 */
    public static function page($key, $title)
    {
        return PageSchema::make($key, $title);
    }

    /** 将 PageSchema 编译为数组，同时兼容已经准备好的原始 schema。 */
    public static function fromSchema($schema)
    {
        if ($schema instanceof PageSchema) {
            return $schema->toArray();
        }

        return $schema;
    }

    private function clearServices()
    {
        $this->tablePreferenceService = null;
        $this->fieldPermissionResolver = null;
        $this->dataScopeResolver = null;
    }
}

\class_alias(__NAMESPACE__ . '\\DeckCore', 'Plinth\\DeckCore\\php\\src\\Core\\DeckCore');
