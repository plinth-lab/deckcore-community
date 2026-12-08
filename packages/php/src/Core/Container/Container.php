<?php

namespace Plinth\DeckCore\Core\Container;

/**
 * 简单的依赖注入容器
 *
 * 用于管理 DeckCore 服务的依赖关系
 */
class Container
{
    private $bindings = [];
    private $instances = [];
    private $aliases = [];

    /**
     * 绑定服务到容器（每次创建新实例）
     *
     * @param string $abstract 抽象名称或接口
     * @param callable|string|null $concrete 具体实现
     */
    public function bind(string $abstract, $concrete = null)
    {
        if ($concrete === null) {
            $concrete = $abstract;
        }

        $this->bindings[$abstract] = [
            'concrete' => $concrete,
            'shared' => false,
        ];
    }

    /**
     * 绑定单例服务到容器（共享实例）
     *
     * @param string $abstract 抽象名称或接口
     * @param callable|string|null $concrete 具体实现
     */
    public function singleton(string $abstract, $concrete = null)
    {
        if ($concrete === null) {
            $concrete = $abstract;
        }

        $this->bindings[$abstract] = [
            'concrete' => $concrete,
            'shared' => true,
        ];
    }

    /**
     * 注册已存在的实例
     *
     * @param string $abstract 抽象名称
     * @param mixed $instance 实例对象
     */
    public function instance(string $abstract, $instance)
    {
        $this->instances[$abstract] = $instance;
    }

    /**
     * 从容器解析服务
     *
     * @param string $abstract 抽象名称
     * @return mixed 服务实例
     */
    public function make(string $abstract)
    {
        // 检查别名
        $abstract = $this->getAlias($abstract);

        // 如果已有实例，直接返回
        if (isset($this->instances[$abstract])) {
            return $this->instances[$abstract];
        }

        // 如果没有绑定，尝试自动解析
        if (!isset($this->bindings[$abstract])) {
            return $this->build($abstract);
        }

        $binding = $this->bindings[$abstract];
        $concrete = $binding['concrete'];

        // 解析具体实现
        if ($concrete instanceof \Closure) {
            $object = $concrete($this);
        } else {
            $object = $this->build($concrete);
        }

        // 如果是单例，缓存实例
        if ($binding['shared']) {
            $this->instances[$abstract] = $object;
        }

        return $object;
    }

    /**
     * 检查容器中是否有绑定
     *
     * @param string $abstract 抽象名称
     * @return bool
     */
    public function has(string $abstract): bool
    {
        $abstract = $this->getAlias($abstract);
        return isset($this->bindings[$abstract]) || isset($this->instances[$abstract]);
    }

    /**
     * 设置别名
     *
     * @param string $alias 别名
     * @param string $abstract 实际名称
     */
    public function alias(string $alias, string $abstract)
    {
        $this->aliases[$alias] = $abstract;
    }

    /**
     * 获取实际名称（解析别名）
     *
     * @param string $abstract 抽象名称或别名
     * @return string 实际名称
     */
    protected function getAlias(string $abstract): string
    {
        return isset($this->aliases[$abstract]) ? $this->aliases[$abstract] : $abstract;
    }

    /**
     * 构建类实例（自动依赖注入）
     *
     * @param string $concrete 类名
     * @return object 类实例
     */
    protected function build(string $concrete)
    {
        // 如果不是类名，直接返回
        if (!class_exists($concrete)) {
            throw new \Exception("Target class [{$concrete}] does not exist.");
        }

        $reflector = new \ReflectionClass($concrete);

        // 检查是否可实例化
        if (!$reflector->isInstantiable()) {
            throw new \Exception("Target [{$concrete}] is not instantiable.");
        }

        $constructor = $reflector->getConstructor();

        // 如果没有构造函数，直接实例化
        if (is_null($constructor)) {
            return new $concrete;
        }

        // 解析构造函数参数
        $dependencies = $constructor->getParameters();
        $instances = $this->resolveDependencies($dependencies);

        return $reflector->newInstanceArgs($instances);
    }

    /**
     * 解析依赖
     *
     * @param array $dependencies ReflectionParameter[]
     * @return array 依赖实例数组
     */
    protected function resolveDependencies(array $dependencies): array
    {
        $results = [];

        foreach ($dependencies as $dependency) {
            // 获取类型提示
            $type = $dependency->getType();

            if ($type === null || $type->isBuiltin()) {
                // 没有类型提示或者是基本类型，使用默认值
                if ($dependency->isDefaultValueAvailable()) {
                    $results[] = $dependency->getDefaultValue();
                } else {
                    throw new \Exception("Cannot resolve dependency [{$dependency->getName()}]");
                }
                continue;
            }

            // 解析类依赖
            // ReflectionType::getName() was added in PHP 7.1; PHP 7.0 exposes the name via __toString().
            $className = method_exists($type, 'getName') ? $type->getName() : (string)$type;
            $results[] = $this->make($className);
        }

        return $results;
    }

    /**
     * 调用方法并自动注入依赖
     *
     * @param callable|array $callback 回调函数或 [object, method]
     * @param array $parameters 额外参数
     * @return mixed 方法返回值
     */
    public function call($callback, array $parameters = [])
    {
        if (is_array($callback)) {
            list($object, $method) = $callback;
            $reflector = new \ReflectionMethod($object, $method);
        } else {
            $reflector = new \ReflectionFunction($callback);
        }

        $dependencies = $reflector->getParameters();
        $instances = $this->resolveDependencies($dependencies);

        // 合并额外参数
        $instances = array_merge($instances, $parameters);

        return is_array($callback)
            ? $reflector->invokeArgs($callback[0], $instances)
            : $reflector->invokeArgs($instances);
    }

    /**
     * 清空容器
     */
    public function flush()
    {
        $this->bindings = [];
        $this->instances = [];
        $this->aliases = [];
    }
}
