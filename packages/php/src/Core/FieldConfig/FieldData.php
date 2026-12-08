<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 框架公共字段数据入口。
 *
 * 宿主在启动装配阶段调用 FieldData::configure() 注册工厂和 HTTP 范围解析；
 * 业务代码统一调用 FieldData::get()，不感知数据库连接和路由解析细节。
 * HTTP 上下文不传参数；CLI/异步任务必须显式传 feature_key 和 module。
 */
class FieldData
{
    /** @var callable|null 宿主注册的工厂创建器。 */
    private static $factoryResolver;

    /** @var callable|null 宿主注册的 HTTP 范围解析器。 */
    private static $scopeResolver;

    /**
     * 注册宿主装配能力。
     *
     * @param callable $factoryResolver 返回 FieldConfigDataFactory。
     * @param callable|null $scopeResolver 返回 ['feature_key' => ..., 'module' => ...]。
     * @return void
     */
    public static function configure(callable $factoryResolver, ?callable $scopeResolver = null)
    {
        self::$factoryResolver = $factoryResolver;
        self::$scopeResolver = $scopeResolver;
    }
    /**
     * 返回字段数据工厂。
     *
     * 无参数时绑定当前 HTTP 资源上下文；异步/CLI 使用
     * `FieldData::get('flowadmin/app', 'flowadmin')` 显式声明范围。
     *
     * @param string|null $featureKey 显式功能 key；null 表示自动解析 HTTP 上下文。
     * @param string $module 显式模块名。
     * @return FieldConfigDataFactory
     */
    public static function get($featureKey = null, $module = '')
    {
        if ($featureKey === null && $module === '') {
            return self::factory(self::httpScope());
        }
        $featureKey = trim((string)$featureKey);
        $module = trim((string)$module);
        if ($featureKey === '' || $module === '') {
            throw new \InvalidArgumentException('FieldData::get() requires feature_key and module outside an HTTP context.');
        }
        return self::factory([
            'feature_key' => $featureKey,
            'module' => $module,
        ]);
    }

    /**
     * 清理进程内装配配置，供测试和长驻进程重新装配。
     *
     * @return void
     */
    public static function reset()
    {
        self::$factoryResolver = null;
        self::$scopeResolver = null;
    }

    private static function factory(array $context)
    {
        if (!self::$factoryResolver) {
            throw new \LogicException('DeckCore field data is not configured.');
        }
        $factory = call_user_func(self::$factoryResolver);
        if (!$factory instanceof FieldConfigDataFactory) {
            throw new \LogicException('DeckCore field data resolver must return FieldConfigDataFactory.');
        }
        return $factory->withContext($context);
    }

    /**
     * 解析当前 DeckCore API 路由范围；CLI/异步任务没有范围时返回空值。
     *
     * @return array
     */
    private static function httpScope()
    {
        if (!self::$scopeResolver) {
            throw new \LogicException('Field data scope is unavailable outside an HTTP resource context; pass feature_key and module to FieldData::get().');
        }
        $scope = call_user_func(self::$scopeResolver);
        if (!is_array($scope) || empty($scope['feature_key']) || empty($scope['module'])) {
            throw new \LogicException('Field data scope cannot be resolved from the current request.');
        }
        return $scope;
    }
}
