<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 将 AUC 角色账号读取转换为 DeckCore 字段选项。
 *
 * AUC 账号属于外部登录系统，字段配置运行时只应依赖只读仓储边界；
 * 该服务不创建数据库连接，也不吞掉仓储异常。scope 过滤和快照元数据
 * 清理由调用方注入，确保 AUC 选项与普通选项共用同一权限合同。
 */
class FieldConfigAucOptionService
{
    /** @var callable */
    private $repositoryFactory;

    /** @var FieldConfigOptions */
    private $options;

    /** @var callable */
    private $scopeFilter;

    /** @var callable */
    private $scopeMetadataStripper;

    /** @var FieldConfigOptionSnapshotCache */
    private $snapshotCache;

    /** @var string 外部目录配置摘要；缓存键不暴露连接凭据。 */
    private $namespace;

    /**
     * @param callable $repositoryFactory 接收 source 并返回带有 roleAccounts() 的只读仓储。
     * @param FieldConfigOptions $options 字段选项 API 映射器。
     * @param callable $scopeFilter 接收 items、conditions、fieldKey、supportedFields。
     * @param callable $scopeMetadataStripper 清理内部 scope 元数据。
     * @param FieldConfigOptionSnapshotCache|null $snapshotCache 与映射、表选项共用的缓存中心。
     * @param string $namespace AUC连接配置摘要，隔离不同外部账号库。
     */
    public function __construct(
        callable $repositoryFactory,
        FieldConfigOptions $options,
        callable $scopeFilter,
        callable $scopeMetadataStripper,
        ?FieldConfigOptionSnapshotCache $snapshotCache = null,
        $namespace = 'default'
    ) {
        $this->repositoryFactory = $repositoryFactory;
        $this->options = $options;
        $this->scopeFilter = $scopeFilter;
        $this->scopeMetadataStripper = $scopeMetadataStripper;
        $this->snapshotCache = $snapshotCache ?: new FieldConfigOptionSnapshotCache();
        $this->namespace = (string)$namespace;
    }

    /**
     * 读取角色账号并返回字段选项响应。
     *
     * `keyword` 保持旧接口优先级，未提供时回退到 `query`；任何仓储异常
     * 都继续向上传播，避免把 AUC 不可用伪装成空选项。scope 过滤在 API
     * 映射后执行，并以当前字段作为支持的 scope 维度。
     *
     * @param array $source 已归一化的 AUC source。
     * @param array $params 请求参数。
     * @param array $scopeConditions Subject DataScope 条件。
     * @param string $fieldKey 当前字段 key。
     * @return array
     */
    public function options(array $source, array $params, array $scopeConditions, $fieldKey)
    {
        $keyword = isset($params['keyword'])
            ? (string)$params['keyword']
            : (isset($params['query']) ? (string)$params['query'] : '');
        $key = $this->cacheKey($source, $keyword);
        // 保留数据库对账号、姓名和数字 ID 的搜索语义；不同关键词分别缓存完整结果。
        $items = $this->snapshotCache->snapshot($key, $source, null, function () use ($source, $keyword) {
            return $this->uncached($source, $keyword);
        });

        $items = $this->options->apiItems($items);
        $items = call_user_func($this->scopeFilter, $items, $scopeConditions, (string)$fieldKey, [(string)$fieldKey]);
        $items = call_user_func($this->scopeMetadataStripper, $items);
        return ['items' => $items];
    }

    /**
     * 强制刷新 AUC 完整目录快照；关键词快照按需生成，失败不覆盖旧快照。
     * @param array $source AUC角色来源。
     * @param mixed $cache Redis适配器。
     * @param int $ttl 缓存秒数。
     * @return bool
     */
    public function prewarm(array $source, $cache, $ttl = 3600)
    {
        $key = $this->cacheKey($source, '');
        return $this->snapshotCache->store($key, $this->uncached($source, ''), $cache, $ttl);
    }

    /** 返回不包含凭据的来源标识，角色和查询条件变化时自然隔离。 */
    public function cacheKey(array $source, $keyword = '')
    {
        $roleId = isset($source['role_id']) ? trim((string)$source['role_id']) : '';
        if (!preg_match('/^[1-9][0-9]*$/D', $roleId) || (float)$roleId > 2147483647) {
            throw new \InvalidArgumentException('AUC 角色 ID 必须为正整数');
        }
        return 'flowdesk:auc_option_snapshot:v2:' . hash('sha256', json_encode([
            $this->namespace, (int)$roleId, trim((string)$keyword),
            isset($source['display_option']) ? $source['display_option'] : 'label',
        ]));
    }

    /** 只读角色目录并投影必要展示字段；查询异常向上传播，不写空快照。 */
    private function uncached(array $source, $keyword)
    {
        $repository = call_user_func($this->repositoryFactory, $source);
        if (!is_object($repository) || !method_exists($repository, 'roleAccounts')) {
            throw new \RuntimeException('AUC 选项仓储未实现只读账号接口');
        }
        $items = [];
        foreach ($repository->roleAccounts((int)$source['role_id'], $keyword) as $account) {
            $userName = isset($account['user_name']) ? (string)$account['user_name'] : '';
            $nickname = isset($account['nickname']) ? (string)$account['nickname'] : '';
            $items[] = [
                'type' => 'fixed', 'value' => $userName,
                'label' => trim($nickname) !== '' ? $nickname : $userName,
                'display_option' => isset($source['display_option']) ? $source['display_option'] : 'label',
            ];
        }
        return $items;
    }

}
