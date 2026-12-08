<?php

namespace Plinth\DeckCore\Core\Storage;

/** Persists versioned page schemas by stable configuration key. */
interface SchemaRepositoryInterface
{
    /**
     * 根据配置键查找 Schema
     *
     * @param string $configKey 配置键（通常是 feature_key）
     * @return array|null Schema 配置数组，不存在返回 null
     */
    public function findByKey(string $configKey);

    /**
     * 查找多个 Schema
     *
     * @param array $configKeys 配置键数组
     * @return array ['key1' => [...], 'key2' => [...]]
     */
    public function batchFind(array $configKeys): array;

    /**
     * 保存 Schema
     *
     * @param string $configKey 配置键
     * @param array $schema Schema 数据
     * @return void
     */
    public function save(string $configKey, array $schema);

    /**
     * 删除 Schema
     *
     * @param string $configKey 配置键
     * @return void
     */
    public function delete(string $configKey);

    /**
     * 列出所有 Schema
     *
     * @param string $ownerModule 所属模块（可选）
     * @param int $page 页码
     * @param int $pageSize 每页数量
     * @return array ['items' => [...], 'total' => 100]
     */
    public function list(string $ownerModule = '', int $page = 1, int $pageSize = 50): array;
}
