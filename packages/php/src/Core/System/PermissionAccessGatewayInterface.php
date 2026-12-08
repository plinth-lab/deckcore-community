<?php

namespace Plinth\DeckCore\Core\System;

/**
 * 权限配置中心与账号角色/扩展能力门户之间的抽象网关契约。
 *
 * 将角色标签、功能开关、敏感能力、审批通知及活跃层级树抽象成接口，
 * 使 Core\System\PermissionManagementService 与具体导出模块解耦。
 */
interface PermissionAccessGatewayInterface
{
    /**
     * 网关底层能力是否可用。
     *
     * @return bool
     */
    public function isAvailable();

    /**
     * 返回可选角色标签定义列表，每项包含 key、label，可选 desc。
     *
     * @return array
     */
    public function availableRoleTags();

    /**
     * 返回角色标签到前端徽章样式的映射。
     *
     * @return array<string, string>
     */
    public function roleTagStyles();

    /**
     * 返回可选敏感能力定义列表，每项包含 key、label，可选 short、desc。
     *
     * @return array
     */
    public function availableCapabilities();

    /**
     * 加载用于数据范围矩阵与汇总统计的活跃层级树。
     *
     * @return array
     */
    public function loadActiveHierarchyTree();

    /**
     * 读取指定账号已配置的角色标签键列表。
     *
     * @param string $subjectKey
     * @return array<string>
     */
    public function getUserTags($subjectKey);

    /**
     * 读取指定账号的导出授权配置。
     *
     * @param string $subjectKey
     * @return array|null
     */
    public function getUserGrant($subjectKey);

    /**
     * 读取指定账号是否开启审批通知。
     *
     * @param string $subjectKey
     * @return bool
     */
    public function isApproverNotifyEnabled($subjectKey);

    /**
     * 读取指定账号的敏感能力开关映射。
     *
     * @param string $subjectKey
     * @return array<string, bool>
     */
    public function getUserCapabilities($subjectKey);

    /**
     * 保存账号角色标签、导出授权和可选敏感能力配置。
     *
     * @param string $subjectKey
     * @param array $tags
     * @param array $grant
     * @param string $actor
     * @param array|null $capabilities
     * @return bool
     */
    public function saveUserConfig($subjectKey, array $tags, array $grant, $actor = '', ?array $capabilities = null);

    /**
     * 仅更新指定账号的敏感能力开关。
     *
     * @param string $subjectKey
     * @param array $capabilities
     * @param string $actor
     * @return bool
     */
    public function saveUserCapabilities($subjectKey, array $capabilities, $actor = '');

    /**
     * 更新指定账号审批通知开关。
     *
     * @param string $subjectKey
     * @param bool $enabled
     * @param string $actor
     * @return bool
     */
    public function setApproverNotify($subjectKey, $enabled, $actor = '');

    /**
     * 清空指定已停用账号的扩展权限与角色配置。
     *
     * @param string $subjectKey
     * @param string $actor
     * @return bool
     */
    public function clearAccountAccess($subjectKey, $actor = '');
}
