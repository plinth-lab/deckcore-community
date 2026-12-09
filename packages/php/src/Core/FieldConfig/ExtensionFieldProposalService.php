<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * 受控 AI / MCP 扩展字段与参数变更提案服务（PHP 7.2 ~ 8.5 兼容）。
 *
 * 安全不变量：
 * 1. AI / MCP 侧只能调用 describeContext()、preview()、propose()，永不直写生产配置；
 * 2. approve() / reject() 强制校验真实人工会话（is_human_session === true 且 actor 非空）；
 * 3. approve() 强制校验 base_hash 乐观锁，防止审批期间人工修改被静默覆盖；
 * 4. 所有校验复用 FieldConfigPayloadNormalizer 与 ExtensionFieldConfigService，确保白名单与约束一致。
 */
class ExtensionFieldProposalService
{
    const STATUS_PENDING = 'pending_approval';
    const STATUS_APPROVED = 'approved';
    const STATUS_REJECTED = 'rejected';

    /** @var ExtensionFieldConfigService */
    private $fieldService;

    /** @var ExtensionFieldProposalStoreInterface */
    private $store;

    /** @var string */
    private $resourceKey;

    /** @var string */
    private $approvalBaseUrl;

    /**
     * @param ExtensionFieldConfigService $fieldService
     * @param ExtensionFieldProposalStoreInterface $store
     * @param string $resourceKey 当前业务资源标识，如 flowadmin.app
     * @param string $approvalBaseUrl 后台审批页前缀，用于生成审批直达链接
     */
    public function __construct(
        ExtensionFieldConfigService $fieldService,
        ExtensionFieldProposalStoreInterface $store,
        $resourceKey,
        $approvalBaseUrl = ''
    ) {
        $this->fieldService = $fieldService;
        $this->store = $store;
        $this->resourceKey = trim((string) $resourceKey);
        $this->approvalBaseUrl = rtrim(trim((string) $approvalBaseUrl), '/');
    }

    /**
     * 返回供 AI / MCP 只读消费的业务上下文（可用 JSON 容器、分组、组件、已有字段摘要）。
     *
     * @return array<string, mixed>
     */
    public function describeContext()
    {
        $ctx = $this->fieldService->context();
        $rowsResult = $this->fieldService->rows();
        $rows = isset($rowsResult['rows']) && is_array($rowsResult['rows']) ? $rowsResult['rows'] : [];
        $existing = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $existing[] = [
                'id' => isset($row['id']) ? (int) $row['id'] : 0,
                'field_code' => isset($row['field_code']) ? (string) $row['field_code'] : '',
                'field_label' => isset($row['field_label']) ? (string) $row['field_label'] : '',
                'component' => isset($row['component']) ? (string) $row['component'] : 'text',
                'json_field' => isset($row['json_field']) && is_array($row['json_field']) ? $row['json_field'] : [],
                'section_key' => isset($row['section_key']) ? (string) $row['section_key'] : '',
                'status' => isset($row['status']) ? (int) $row['status'] : 1,
            ];
        }
        return [
            'resource_key' => $this->resourceKey,
            'scope_key' => isset($ctx['scopeKey']) ? (string) $ctx['scopeKey'] : '',
            'json_fields' => isset($ctx['jsonFields']) && is_array($ctx['jsonFields']) ? $ctx['jsonFields'] : [],
            'groups' => isset($ctx['groups']) && is_array($ctx['groups']) ? $ctx['groups'] : [],
            'components' => FieldConfigFormSchema::fieldComponentOptions(),
            'value_types' => ['string' => '字符串', 'number' => '数字', 'boolean' => '布尔', 'json' => 'JSON'],
            'existing_fields' => $existing,
        ];
    }

    /**
     * 干跑校验并生成 Before -> After 变更预览，不写入任何配置。
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public function preview(array $draft)
    {
        $fieldCode = trim((string) (isset($draft['field_code']) ? $draft['field_code'] : ''));
        $fieldLabel = trim((string) (isset($draft['field_label']) ? $draft['field_label'] : ''));
        $errors = [];
        if ($fieldCode === '') {
            $errors['field_code'] = '字段代码不能为空';
        } elseif (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $fieldCode)) {
            $errors['field_code'] = '字段代码仅允许字母开头及字母/数字/下划线（最长 64 位）';
        }
        if ($fieldLabel === '') {
            $errors['field_label'] = '字段名称不能为空';
        }
        $ctx = $this->fieldService->context();
        $allowedJson = isset($ctx['jsonFields']) && is_array($ctx['jsonFields']) ? $ctx['jsonFields'] : [];
        $jsonFields = $this->normalizeJsonFieldInput(isset($draft['json_field']) ? $draft['json_field'] : []);
        foreach ($jsonFields as $jf) {
            if (!in_array($jf, $allowedJson, true)) {
                $errors['json_field'] = '所属JSON字段 "' . $jf . '" 不属于当前功能白名单';
                break;
            }
        }
        $component = trim((string) (isset($draft['component']) && $draft['component'] !== '' ? $draft['component'] : 'text'));
        $validComponents = array_keys(FieldConfigFormSchema::fieldComponentOptions());
        if (!in_array($component, $validComponents, true)) {
            $errors['component'] = '不支持的组件类型: ' . $component;
        }
        if (!empty($errors)) {
            return ['valid' => false, 'errors' => $errors];
        }

        $before = $this->findExistingByCode($fieldCode);
        $action = $before !== null ? 'update' : 'create';
        $normalizedDraft = $this->canonicalizeDraft($draft, $before, $jsonFields, $component);
        $baseHash = $this->computeHash($before);
        $diff = $this->buildDiff($before, $normalizedDraft);
        $previewToken = hash('sha256', (string) json_encode([$this->resourceKey, $fieldCode, $baseHash, $normalizedDraft]));

        return [
            'valid' => true,
            'resource_key' => $this->resourceKey,
            'action' => $action,
            'field_code' => $fieldCode,
            'before' => $before,
            'after' => $normalizedDraft,
            'diff' => $diff,
            'base_hash' => $baseHash,
            'preview_token' => $previewToken,
        ];
    }

    /**
     * 创建一条待人工审批的字段变更提案（绝不直写业务配置表）。
     *
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $meta 可选：proposer / reason / source
     * @return array<string, mixed>
     */
    public function propose(array $draft, array $meta = [])
    {
        $preview = $this->preview($draft);
        if (empty($preview['valid'])) {
            return ['created' => false, 'errors' => $preview['errors']];
        }
        $id = 'prop_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $now = gmdate('c');
        $proposal = [
            'id' => $id,
            'status' => self::STATUS_PENDING,
            'resource_key' => $this->resourceKey,
            'action' => $preview['action'],
            'field_code' => $preview['field_code'],
            'draft' => $preview['after'],
            'before' => $preview['before'],
            'after' => $preview['after'],
            'diff' => $preview['diff'],
            'base_hash' => $preview['base_hash'],
            'preview_token' => $preview['preview_token'],
            'proposer' => trim((string) (isset($meta['proposer']) && $meta['proposer'] !== '' ? $meta['proposer'] : 'ai_mcp')),
            'source' => trim((string) (isset($meta['source']) && $meta['source'] !== '' ? $meta['source'] : 'mcp')),
            'reason' => trim((string) (isset($meta['reason']) ? $meta['reason'] : '')),
            'created_at' => $now,
            'updated_at' => $now,
            'approval_url' => $this->approvalBaseUrl !== '' ? $this->approvalBaseUrl . '/' . $id : '',
        ];
        $this->store->put($proposal);
        return ['created' => true, 'proposal' => $proposal];
    }

    /**
     * 查询单条提案。
     *
     * @param string $proposalId
     * @return array|null
     */
    public function getProposal($proposalId)
    {
        return $this->store->get($proposalId);
    }

    /**
     * 列出提案。
     *
     * @param string $status
     * @return array<int, array>
     */
    public function listProposals($status = '')
    {
        return $this->store->listByStatus($status);
    }

    /**
     * 人工审批通过并原子落库。
     *
     * @param string $proposalId
     * @param array<string, mixed> $approverContext 必须包含 actor（非空）与 is_human_session === true
     * @return array<string, mixed>
     */
    public function approve($proposalId, array $approverContext)
    {
        $this->assertHumanApprover($approverContext);
        $proposal = $this->store->get($proposalId);
        if (!$proposal) {
            throw new \InvalidArgumentException('审批单不存在: ' . $proposalId);
        }
        if ((string) $proposal['status'] !== self::STATUS_PENDING) {
            throw new \RuntimeException('审批单当前状态不可批准: ' . $proposal['status']);
        }

        // 乐观锁防并发漂移：比对目标字段当前状态与提案生成时的 base_hash。
        $currentBefore = $this->findExistingByCode((string) $proposal['field_code']);
        $currentHash = $this->computeHash($currentBefore);
        if ($currentHash !== (string) $proposal['base_hash']) {
            return [
                'approved' => false,
                'drift_detected' => true,
                'error' => '目标字段在审批期间已被修改，请重新生成预览后再审批',
            ];
        }

        $saveResult = $this->fieldService->save($proposal['draft']);
        if (empty($saveResult['saved'])) {
            return [
                'approved' => false,
                'errors' => isset($saveResult['errors']) ? $saveResult['errors'] : ['save' => '保存失败'],
            ];
        }

        $now = gmdate('c');
        $proposal['status'] = self::STATUS_APPROVED;
        $proposal['approved_by'] = trim((string) $approverContext['actor']);
        $proposal['approved_at'] = $now;
        $proposal['updated_at'] = $now;
        $proposal['saved_id'] = isset($saveResult['id']) ? $saveResult['id'] : null;
        $proposal['audit'] = [
            'actor' => $proposal['approved_by'],
            'origin' => 'ai_proposal:' . $proposal['source'],
            'proposal_id' => $proposal['id'],
            'proposer' => $proposal['proposer'],
            'before' => $proposal['before'],
            'after' => $proposal['after'],
            'approved_at' => $now,
        ];
        $this->store->put($proposal);

        return [
            'approved' => true,
            'saved' => true,
            'id' => $proposal['saved_id'],
            'proposal' => $proposal,
        ];
    }

    /**
     * 人工驳回提案。
     *
     * @param string $proposalId
     * @param array<string, mixed> $approverContext
     * @param string $reason
     * @return array<string, mixed>
     */
    public function reject($proposalId, array $approverContext, $reason = '')
    {
        $this->assertHumanApprover($approverContext);
        $proposal = $this->store->get($proposalId);
        if (!$proposal) {
            throw new \InvalidArgumentException('审批单不存在: ' . $proposalId);
        }
        if ((string) $proposal['status'] !== self::STATUS_PENDING) {
            throw new \RuntimeException('审批单当前状态不可驳回: ' . $proposal['status']);
        }
        $now = gmdate('c');
        $proposal['status'] = self::STATUS_REJECTED;
        $proposal['rejected_by'] = trim((string) $approverContext['actor']);
        $proposal['rejected_at'] = $now;
        $proposal['reject_reason'] = trim((string) $reason);
        $proposal['updated_at'] = $now;
        $this->store->put($proposal);
        return ['rejected' => true, 'proposal' => $proposal];
    }

    /**
     * @param array<string, mixed> $approverContext
     * @return void
     */
    private function assertHumanApprover(array $approverContext)
    {
        $isHuman = isset($approverContext['is_human_session']) && $approverContext['is_human_session'] === true;
        $actor = trim((string) (isset($approverContext['actor']) ? $approverContext['actor'] : ''));
        if (!$isHuman || $actor === '') {
            throw new \RuntimeException('仅允许真实人工登录会话执行审批操作，禁止 AI/MCP 令牌直接批准');
        }
    }

    /**
     * @param string $fieldCode
     * @return array<string, mixed>|null
     */
    private function findExistingByCode($fieldCode)
    {
        $res = $this->fieldService->rows(['field_code' => $fieldCode]);
        $rows = isset($res['rows']) && is_array($res['rows']) ? $res['rows'] : [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['field_code']) && (string) $row['field_code'] === $fieldCode) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @param mixed $raw
     * @return array<int, string>
     */
    private function normalizeJsonFieldInput($raw)
    {
        if (is_string($raw) && trim($raw) !== '') {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            $v = trim((string) $item);
            if ($v !== '' && $v !== 'root' && !in_array($v, $out, true)) {
                $out[] = $v;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $draft
     * @param array<string, mixed>|null $before
     * @param array<int, string> $jsonFields
     * @param string $component
     * @return array<string, mixed>
     */
    private function canonicalizeDraft(array $draft, $before, array $jsonFields, $component)
    {
        $out = [
            'id' => ($before !== null && isset($before['id'])) ? (int) $before['id'] : 0,
            'field_code' => trim((string) $draft['field_code']),
            'field_label' => trim((string) $draft['field_label']),
            'json_field' => $jsonFields,
            'section_key' => trim((string) (isset($draft['section_key']) ? $draft['section_key'] : '')),
            'sort_order' => isset($draft['sort_order']) ? (int) $draft['sort_order'] : 0,
            'component' => $component,
            'value_type' => trim((string) (isset($draft['value_type']) && $draft['value_type'] !== '' ? $draft['value_type'] : 'string')),
            'status' => isset($draft['status']) ? (int) $draft['status'] : 1,
            'help' => trim((string) (isset($draft['help']) ? $draft['help'] : '')),
            'remark' => trim((string) (isset($draft['remark']) ? $draft['remark'] : '')),
            'option_config' => isset($draft['option_config']) && is_array($draft['option_config']) ? $draft['option_config'] : [],
            'option_filter_rules' => isset($draft['option_filter_rules']) && is_array($draft['option_filter_rules']) ? $draft['option_filter_rules'] : [],
            'field_visibility_rules' => isset($draft['field_visibility_rules']) && is_array($draft['field_visibility_rules']) ? $draft['field_visibility_rules'] : [],
            'validation_rules' => isset($draft['validation_rules']) && is_array($draft['validation_rules']) ? $draft['validation_rules'] : [],
            'auto_fill_rules' => isset($draft['auto_fill_rules']) && is_array($draft['auto_fill_rules']) ? $draft['auto_fill_rules'] : [],
            'additional_fields' => isset($draft['additional_fields']) && is_array($draft['additional_fields']) ? $draft['additional_fields'] : [],
        ];
        return $out;
    }

    /**
     * @param array<string, mixed>|null $before
     * @return string
     */
    private function computeHash($before)
    {
        if ($before === null) {
            return 'none';
        }
        $stable = [];
        foreach (['field_code', 'field_label', 'json_field', 'section_key', 'sort_order', 'component', 'value_type', 'status', 'help', 'remark', 'option_config', 'option_filter_rules', 'field_visibility_rules', 'validation_rules', 'auto_fill_rules', 'additional_fields'] as $k) {
            $stable[$k] = isset($before[$k]) ? $before[$k] : null;
        }
        return hash('sha256', (string) json_encode($stable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed> $after
     * @return array<int, array{field:string,before:mixed,after:mixed}>
     */
    private function buildDiff($before, array $after)
    {
        $changes = [];
        foreach (['field_label', 'json_field', 'section_key', 'sort_order', 'component', 'value_type', 'status', 'help', 'remark', 'option_config', 'option_filter_rules', 'field_visibility_rules', 'validation_rules', 'auto_fill_rules', 'additional_fields'] as $key) {
            $prev = ($before !== null && array_key_exists($key, $before)) ? $before[$key] : null;
            $next = isset($after[$key]) ? $after[$key] : null;
            if (json_encode($prev) !== json_encode($next)) {
                $changes[] = [
                    'field' => $key,
                    'before' => $prev,
                    'after' => $next,
                ];
            }
        }
        return $changes;
    }
}
