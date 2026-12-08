<?php

namespace Plinth\DeckCore\Core\DataScope;

/** Persists feature dimensions and subject-specific allow/deny data-scope rules. */
interface DataScopeRepositoryInterface
{
    public function listDimensions($featureKey);

    public function listRules($featureKey, array $subject);

    /**
     * 按字段 key 读取账号数据范围规则。
     *
     * 新的数据权限模型不再依赖 feature/dimension 配置表；业务 Model 声明
     * `a.app_id` 这类查询字段后，运行时用 `app_id` 作为 field_key 查规则。
     *
     * @param array $fieldKeys 权限字段 key 列表。
     * @param array $subject 当前主体。
     * @return array
     */
    public function listFieldRules($featureKey, array $fieldKeys, array $subject);
}
