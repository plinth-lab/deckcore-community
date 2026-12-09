<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * AI / MCP 提案持久化存储契约。
 *
 * 默认提供基于 JSON 文件的零迁移实现，宿主也可替换为数据库表实现。
 */
interface ExtensionFieldProposalStoreInterface
{
    /**
     * 保存或更新一条提案记录。
     *
     * @param array $proposal
     * @return array
     */
    public function put(array $proposal);

    /**
     * 按提案 ID 查询单条记录，不存在返回 null。
     *
     * @param string $id
     * @return array|null
     */
    public function get($id);

    /**
     * 按状态列出提案（空字符串表示全部），按创建时间倒序。
     *
     * @param string $status
     * @return array<int, array>
     */
    public function listByStatus($status = '');
}
