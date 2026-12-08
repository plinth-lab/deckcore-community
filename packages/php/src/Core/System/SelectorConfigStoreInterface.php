<?php

namespace Plinth\DeckCore\Core\System;

/**
 * 选择器配置持久化仓储契约。
 */
interface SelectorConfigStoreInterface
{
    /**
     * 按主键 ID 查找已有字段配置行。
     *
     * @param int $id
     * @return array|null
     */
    public function findById($id);

    /**
     * 更新指定主键 ID 的行记录。
     *
     * @param int $id
     * @param array $payload
     * @return mixed
     */
    public function updateById($id, array $payload);

    /**
     * 按唯一键执行 upsert。
     *
     * @param array $keyFields
     * @param array $payload
     * @return int|string
     */
    public function upsertRow(array $keyFields, array $payload);

    /**
     * 读取参与字段排序的原始启用行。
     *
     * @return array
     */
    public function enabledOrderRows();

    /**
     * 按作用域与可选分组查询待重排顺序的主键 ID 列表。
     *
     * @param string $tableName
     * @param string $sectionKey
     * @return array<int>
     */
    public function scopeOrderIds($tableName, $sectionKey = '');
}
