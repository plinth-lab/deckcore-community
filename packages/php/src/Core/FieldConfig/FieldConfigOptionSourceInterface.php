<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 查表选项来源适配器契约。
 *
 * 将查表来源行读取、分组标签补充、字段列发现与连接切换抽象为接口。
 */
interface FieldConfigOptionSourceInterface
{
    /**
     * 查询一份完整的 table option 来源快照。
     *
     * @param array $source 查表来源配置。
     * @param array $filters 已归一化过滤条件。
     * @return array
     */
    public function rows(array $source, array $filters = []);

    /**
     * 查询分组展示名称。
     *
     * @param array $source 查表来源配置。
     * @param array $groupValues 已出现的分组值。
     * @param mixed $legacyDb 调用方显式提供的兼容连接。
     * @return array
     */
    public function groupLabels(array $source, array $groupValues, $legacyDb = null);

    /**
     * 读取来源表字段列表。
     *
     * @param string $tableName 表名。
     * @param string $connection 连接名。
     * @return array
     */
    public function columns($tableName, $connection = '');

    /**
     * 获取当前来源使用的数据库连接。
     *
     * @param array $source 查表来源配置。
     * @return mixed
     */
    public function database(array $source = []);

    /**
     * 为查表来源构造查询句柄。
     *
     * @param array $source 已校验表名的查表来源配置。
     * @return mixed
     */
    public function query(array $source);
}
