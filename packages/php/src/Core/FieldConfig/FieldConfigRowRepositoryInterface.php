<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 字段配置行仓储契约。
 *
 * 将字段配置行查询、缺表降级和作用域过滤抽象成框架无关接口，
 * 供各宿主适配器和核心门面复用。
 */
interface FieldConfigRowRepositoryInterface
{
    /**
     * 查询字段配置列表行。
     *
     * @param bool $includeDisabled 是否包含停用行。
     * @return array
     */
    public function allRows($includeDisabled = false);

    /**
     * 在一次运行时构建中复用配置行快照。
     *
     * @param callable $callback 构建运行时的回调。
     * @return mixed
     */
    public function withRowsSnapshot(callable $callback);

    /**
     * 查询启用的 JSON 容器字段。
     *
     * @param string $tableName 业务作用域，空字符串查询全部作用域。
     * @return array
     */
    public function jsonRows($tableName);

    /**
     * 查询指定业务表可用字段配置行。
     *
     * @param string $tableName 业务表名。
     * @param array $context feature_key、module。
     * @return array
     */
    public function runtimeRows($tableName, array $context = []);

    /**
     * 执行绑定字段配置表的查询回调。
     *
     * @param callable $query 查询回调。
     * @return mixed
     */
    public function execute($query);
}
