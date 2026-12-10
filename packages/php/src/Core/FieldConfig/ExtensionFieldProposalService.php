<?php

namespace Plinth\DeckCore\Core\FieldConfig;

/**
 * Signals that config was applied but the proposal status could not be synchronized.
 *
 * The approval flow must not reinterpret this exception as a failed/no-op apply.
 */
final class ExtensionFieldProposalStatusSyncException extends \RuntimeException
{
}

/**
 * 受控 AI / MCP 扩展字段与参数变更提案服务（PHP 7.2 ~ 8.5 兼容）。
 *
 * 安全不变量：
 * 1. AI / MCP 侧只能调用 describeContext()、preview()、propose()，永不直写生产配置；
 * 2. approve() / reject() 强制校验真实人工会话（is_human_session === true 且 actor 非空）；
 * 3. approve() 强制校验 base_hash 乐观锁，防止审批期间人工修改被静默覆盖；
 * 4. approve() 先原子抢占 `approving` 过渡态，禁止并发审批重复应用同一提案；
 * 5. 同一 resource_key + field_code 的审批再经字段级互斥串行化，并在锁内重新校验 base_hash，
 *    防止两个不同提案利用同一旧快照互相覆盖；
 * 6. 所有校验复用 FieldConfigPayloadNormalizer 与 ExtensionFieldConfigService，
 *    确保白名单与约束一致。
 */
class ExtensionFieldProposalService
{
    const STATUS_PENDING = 'pending_approval';
    const STATUS_APPROVING = 'approving';
    const STATUS_APPROVED = 'approved';
    const STATUS_FAILED = 'failed';
    const STATUS_REJECTED = 'rejected';
    const STATUS_APPLIED_STATUS_PENDING = 'applied_status_pending';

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
        $actor = trim((string) $approverContext['actor']);

        $approve = function () use ($proposalId, $actor) {
            $claimedAt = gmdate('c');
            $proposal = $this->claimPendingProposal($proposalId, [
                'status' => self::STATUS_APPROVING,
                'approving_by' => $actor,
                'approving_at' => $claimedAt,
                'updated_at' => $claimedAt,
            ]);

            try {
                $fieldCode = trim((string) (isset($proposal['field_code']) ? $proposal['field_code'] : ''));
                if ($fieldCode === '') {
                    throw new \RuntimeException('提案缺少 target field_code，无法建立字段级审批锁');
                }

                // Different proposals may share a stale base_hash. Serialize them by the
                // actual target field and re-read both proposal and config under that lock.
                return $this->withFieldApprovalLock(
                    $fieldCode,
                    function () use ($proposalId, $fieldCode, $actor) {
                        $lockedProposal = $this->store->get($proposalId);
                        if (!$lockedProposal
                            || (string) $lockedProposal['status'] !== self::STATUS_APPROVING
                        ) {
                            throw new \RuntimeException(
                                '提案已脱离 approving 状态，拒绝在字段锁内继续应用'
                            );
                        }
                        $lockedFieldCode = trim(
                            (string) (isset($lockedProposal['field_code'])
                                ? $lockedProposal['field_code']
                                : '')
                        );
                        if ($lockedFieldCode !== $fieldCode) {
                            throw new \RuntimeException(
                                '提案目标字段在审批期间发生变化，已拒绝应用'
                            );
                        }

                        // Re-read the live field config inside the field lock. The hash check
                        // must happen after the lock, otherwise concurrent same-field proposals
                        // can both observe the old snapshot and then clobber one another.
                        $currentBefore = $this->findExistingByCode($lockedFieldCode);
                        $currentHash = $this->computeHash($currentBefore);
                        if ($currentHash !== (string) $lockedProposal['base_hash']) {
                            $this->restorePending(
                                $lockedProposal,
                                '目标字段在审批期间已被修改，请重新生成预览后再审批'
                            );
                            return [
                                'approved' => false,
                                'drift_detected' => true,
                                'error' => '目标字段在审批期间已被修改，请重新生成预览后再审批',
                            ];
                        }
                        return $this->applyClaimedProposal($lockedProposal, $actor);
                    }
                );
            } catch (\Throwable $exception) {
                if ($exception instanceof ExtensionFieldProposalStatusSyncException) {
                    throw $exception;
                }
                $latest = $this->store->get($proposalId);
                if ($latest && (string) $latest['status'] === self::STATUS_PENDING) {
                    throw new \RuntimeException(
                        '审批失败，字段配置已回滚且提案已恢复 pending: ' . $exception->getMessage(),
                        0,
                        $exception
                    );
                }
                if (!$latest || (string) $latest['status'] !== self::STATUS_APPROVING) {
                    throw new \RuntimeException(
                        '审批失败且提案已脱离 approving 状态，拒绝覆盖终态: '
                        . $exception->getMessage(),
                        0,
                        $exception
                    );
                }
                $failedAt = gmdate('c');
                $proposal['status'] = self::STATUS_FAILED;
                $proposal['failed_by'] = $actor;
                $proposal['failed_at'] = $failedAt;
                $proposal['updated_at'] = $failedAt;
                $proposal['approval_error'] = $exception->getMessage();
                try {
                    $this->store->put($proposal);
                } catch (\Throwable $persistException) {
                    throw new \RuntimeException(
                        '审批失败且无法记录失败状态: ' . $exception->getMessage()
                        . '; ' . $persistException->getMessage(),
                        0,
                        $exception
                    );
                }
                throw $exception;
            }
        };

        if ($this->hasStoreLevelApprovalClaim()) {
            return $approve();
        }
        return $this->withApprovalLock($proposalId, $approve);
    }

    /**
     * Claim pending -> approving through a shared store when CAS is available.
     *
     * @param string $proposalId
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private function claimPendingProposal($proposalId, array $patch)
    {
        if ($this->storeHasClaimPending()) {
            $claimed = call_user_func([$this->store, 'claimPending'], (string) $proposalId, $patch);
            if ($claimed === false || $claimed === null) {
                $latest = $this->store->get($proposalId);
                $status = $latest && isset($latest['status']) ? (string) $latest['status'] : 'missing';
                throw new \RuntimeException('审批单当前状态不可批准: ' . $status);
            }
            $record = $this->store->get($proposalId);
            if (!$record) {
                throw new \InvalidArgumentException('审批单不存在: ' . $proposalId);
            }
            return is_array($claimed) ? array_merge($record, $claimed) : $record;
        }

        $pdo = $this->storePdo();
        if ($pdo !== null) {
            $table = $this->storeTableName();
            if ($table === '') {
                throw new \RuntimeException(
                    'PDO 提案存储必须提供 claimPending() 或 tableName()，'
                    . '禁止在多节点环境退化为 flock'
                );
            }
            $assignments = [];
            $params = [];
            foreach ($patch as $field => $value) {
                $identifier = $this->safeIdentifier($field);
                if ($identifier === '') {
                    throw new \RuntimeException('提案 CAS patch 包含非法字段: ' . $field);
                }
                $assignments[] = $identifier . ' = ?';
                $params[] = $value;
            }
            $params[] = (string) $proposalId;
            $params[] = self::STATUS_PENDING;
            $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', $assignments)
                . ' WHERE id = ? AND status = ?';
            $statement = $pdo->prepare($sql);
            $statement->execute($params);
            if ($statement->rowCount() !== 1) {
                $record = $this->store->get($proposalId);
                if (!$record) {
                    throw new \InvalidArgumentException('审批单不存在: ' . $proposalId);
                }
                throw new \RuntimeException(
                    '审批单当前状态不可批准: '
                    . (isset($record['status']) ? (string) $record['status'] : 'unknown')
                );
            }
            $record = $this->store->get($proposalId);
            if (!$record) {
                throw new \RuntimeException('审批单 CAS 成功后无法读取记录: ' . $proposalId);
            }
            return $record;
        }

        $proposal = $this->store->get($proposalId);
        if (!$proposal) {
            throw new \InvalidArgumentException('审批单不存在: ' . $proposalId);
        }
        if ((string) $proposal['status'] !== self::STATUS_PENDING) {
            throw new \RuntimeException('审批单当前状态不可批准: ' . $proposal['status']);
        }
        $proposal = array_merge($proposal, $patch);
        $this->store->put($proposal);
        return $proposal;
    }

    /**
     * Apply config and persist approval with the strongest transaction boundary available.
     *
     * @param array<string, mixed> $proposal
     * @param string $actor
     * @return array<string, mixed>
     */
    private function applyClaimedProposal(array $proposal, $actor)
    {
        $sharedPdo = $this->sharedProposalConfigPdo();
        if ($sharedPdo !== null) {
            return $this->applyProposalInSharedTransaction($proposal, $actor, $sharedPdo);
        }

        $saveResult = $this->fieldService->save($proposal['draft']);
        if (empty($saveResult['saved'])) {
            $errors = isset($saveResult['errors'])
                ? $saveResult['errors']
                : ['save' => '保存失败'];
            $this->restorePending($proposal, '字段配置保存失败');
            return ['approved' => false, 'errors' => $errors];
        }

        $approved = $this->buildApprovedProposal($proposal, $actor, $saveResult);
        try {
            $this->persistApprovedProposal($approved);
        } catch (\Throwable $statusException) {
            $this->recordAppliedStatusPending($approved, $statusException);
            throw new ExtensionFieldProposalStatusSyncException(
                '字段配置已应用，但提案状态同步失败；'
                . '已记录 applied_status_pending，禁止按未应用回滚处理。'
                . ' 提案: ' . (string) $proposal['id'] . '; 原因: ' . $statusException->getMessage(),
                0,
                $statusException
            );
        }

        return [
            'approved' => true,
            'saved' => true,
            'id' => $approved['saved_id'],
            'proposal' => $approved,
        ];
    }

    /**
     * Persist config and proposal status in one PDO transaction when both share the connection.
     *
     * @param array<string, mixed> $proposal
     * @param string $actor
     * @param \PDO $pdo
     * @return array<string, mixed>
     */
    private function applyProposalInSharedTransaction(array $proposal, $actor, \PDO $pdo)
    {
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            if (!$pdo->beginTransaction()) {
                throw new \RuntimeException('字段配置与提案状态事务无法启动');
            }
        }

        try {
            $saveResult = $this->fieldService->save($proposal['draft']);
            if (empty($saveResult['saved'])) {
                if ($ownsTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors = isset($saveResult['errors'])
                    ? $saveResult['errors']
                    : ['save' => '保存失败'];
                $this->restorePending($proposal, '字段配置保存失败');
                return ['approved' => false, 'errors' => $errors];
            }

            $approved = $this->buildApprovedProposal($proposal, $actor, $saveResult);
            $this->persistApprovedProposal($approved);
            if ($ownsTransaction) {
                if (!$pdo->commit()) {
                    throw new \RuntimeException('字段配置与提案状态事务提交失败');
                }
            }
            return [
                'approved' => true,
                'saved' => true,
                'id' => $approved['saved_id'],
                'proposal' => $approved,
            ];
        } catch (\Throwable $exception) {
            $rolledBack = false;
            if ($ownsTransaction && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                    $rolledBack = true;
                } catch (\Throwable $rollbackException) {
                    throw new \RuntimeException(
                        '字段配置与提案状态事务回滚失败，结果未知: '
                        . $rollbackException->getMessage(),
                        0,
                        $exception
                    );
                }
            }
            if ($ownsTransaction && !$pdo->inTransaction() && !$rolledBack) {
                throw new \RuntimeException(
                    '字段配置与提案状态事务提交结果未知，不能声称配置已回滚: '
                    . $exception->getMessage(),
                    0,
                    $exception
                );
            }
            try {
                $this->restorePending($proposal, '字段配置与提案状态事务失败，配置已回滚');
            } catch (\Throwable $restoreException) {
                throw new \RuntimeException(
                    '字段配置已回滚，但提案状态无法恢复 pending: ' . $restoreException->getMessage(),
                    0,
                    $exception
                );
            }
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $proposal
     * @param string $actor
     * @param array<string, mixed> $saveResult
     * @return array<string, mixed>
     */
    private function buildApprovedProposal(array $proposal, $actor, array $saveResult)
    {
        $now = gmdate('c');
        $proposal['status'] = self::STATUS_APPROVED;
        $proposal['approved_by'] = $actor;
        $proposal['approved_at'] = $now;
        $proposal['updated_at'] = $now;
        unset($proposal['approving_by'], $proposal['approving_at'], $proposal['approval_error']);
        $proposal['saved_id'] = isset($saveResult['id']) ? $saveResult['id'] : null;
        $proposal['audit'] = [
            'actor' => $proposal['approved_by'],
            'origin' => 'ai_proposal:' . (isset($proposal['source']) ? $proposal['source'] : ''),
            'proposal_id' => $proposal['id'],
            'proposer' => isset($proposal['proposer']) ? $proposal['proposer'] : '',
            'before' => isset($proposal['before']) ? $proposal['before'] : null,
            'after' => isset($proposal['after']) ? $proposal['after'] : null,
            'approved_at' => $now,
        ];
        return $proposal;
    }

    /**
     * Refuse to overwrite a proposal that another worker has already finalized.
     *
     * @param array<string, mixed> $approved
     * @return void
     */
    private function persistApprovedProposal(array $approved)
    {
        $latest = $this->store->get($approved['id']);
        if (!$latest || (string) $latest['status'] !== self::STATUS_APPROVING) {
            throw new \RuntimeException('提案已脱离 approving 状态，拒绝覆盖其他 worker 写入的终态');
        }
        $this->store->put($approved);
    }

    /**
     * Record a recoverable state after config applied but proposal persistence failed.
     *
     * @param array<string, mixed> $approved
     * @param \Throwable $statusException
     * @return void
     */
    private function recordAppliedStatusPending(array $approved, \Throwable $statusException)
    {
        $pending = $approved;
        $pending['status'] = self::STATUS_APPLIED_STATUS_PENDING;
        $pending['config_applied'] = true;
        $pending['status_sync_error'] = $statusException->getMessage();
        $pending['updated_at'] = gmdate('c');
        $latest = $this->store->get($approved['id']);
        if (!$latest || (string) $latest['status'] !== self::STATUS_APPROVING) {
            throw new ExtensionFieldProposalStatusSyncException(
                '字段配置已应用，但提案已脱离 approving 状态，拒绝覆盖终态',
                0,
                $statusException
            );
        }
        try {
            $this->store->put($pending);
        } catch (\Throwable $persistException) {
            throw new ExtensionFieldProposalStatusSyncException(
                '字段配置已应用，但提案状态既无法标记 approved '
                . '也无法记录 applied_status_pending: '
                . $persistException->getMessage(),
                0,
                $statusException
            );
        }
    }

    /** @return \PDO|null */
    private function sharedProposalConfigPdo()
    {
        $configPdo = $this->fieldConfigPdo();
        $storePdo = $this->storePdo();
        return $configPdo !== null && $configPdo === $storePdo ? $configPdo : null;
    }

    /** @return \PDO|null */
    private function fieldConfigPdo()
    {
        if (method_exists($this->fieldService, 'getPdo') || method_exists($this->fieldService, 'pdo')) {
            $pdo = $this->resolvePdo($this->fieldService);
            if ($pdo !== null) {
                return $pdo;
            }
        }

        try {
            $reflection = new \ReflectionObject($this->fieldService);
            while ($reflection && !$reflection->hasProperty('support')) {
                $reflection = $reflection->getParentClass();
            }
            if (!$reflection) {
                return null;
            }
            $property = $reflection->getProperty('support');
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $support = $property->getValue($this->fieldService);
            if (is_object($support) && method_exists($support, 'database')) {
                return $this->resolvePdo(call_user_func([$support, 'database']));
            }
        } catch (\Throwable $exception) {
            return null;
        }
        return null;
    }

    /** @return bool */
    private function hasStoreLevelApprovalClaim()
    {
        if ($this->storeHasClaimPending()) {
            return true;
        }
        return $this->storePdo() !== null;
    }

    /** @return bool */
    private function storeHasClaimPending()
    {
        return method_exists($this->store, 'claimPending')
            && is_callable([$this->store, 'claimPending']);
    }

    /** @return \PDO|null */
    private function storePdo()
    {
        return $this->resolvePdo($this->store);
    }

    /**
     * @param mixed $candidate
     * @param int $depth
     * @return \PDO|null
     */
    private function resolvePdo($candidate, $depth = 0)
    {
        if ($candidate instanceof \PDO) {
            return $candidate;
        }
        if (!is_object($candidate) || $depth > 2) {
            return null;
        }
        foreach (['getPdo', 'pdo', 'getConnection', 'connection'] as $method) {
            if (!method_exists($candidate, $method) || !is_callable([$candidate, $method])) {
                continue;
            }
            try {
                $resolved = call_user_func([$candidate, $method]);
            } catch (\Throwable $exception) {
                continue;
            }
            if ($resolved instanceof \PDO) {
                return $resolved;
            }
            $nested = $this->resolvePdo($resolved, $depth + 1);
            if ($nested !== null) {
                return $nested;
            }
        }
        try {
            $reflection = new \ReflectionObject($candidate);
            foreach ($reflection->getProperties() as $property) {
                if ($property->isStatic()) {
                    continue;
                }
                if (PHP_VERSION_ID < 80100) {
                    $property->setAccessible(true);
                }
                try {
                    $value = $property->getValue($candidate);
                } catch (\Throwable $exception) {
                    continue;
                }
                if ($value instanceof \PDO) {
                    return $value;
                }
                $nested = $this->resolvePdo($value, $depth + 1);
                if ($nested !== null) {
                    return $nested;
                }
            }
        } catch (\ReflectionException $exception) {
            return null;
        }
        return null;
    }

    /** @return string */
    private function storeTableName()
    {
        foreach (['proposalTableName', 'getProposalTableName', 'tableName', 'getTableName'] as $method) {
            if (method_exists($this->store, $method) && is_callable([$this->store, $method])) {
                $table = $this->safeIdentifier(call_user_func([$this->store, $method]));
                if ($table !== '') {
                    return $table;
                }
            }
        }
        foreach (['proposalTable', 'tableName', 'table'] as $property) {
            if (!property_exists($this->store, $property)) {
                continue;
            }
            try {
                $reflection = new \ReflectionProperty($this->store, $property);
                if (PHP_VERSION_ID < 80100) {
                    $reflection->setAccessible(true);
                }
                $table = $this->safeIdentifier($reflection->getValue($this->store));
                if ($table !== '') {
                    return $table;
                }
            } catch (\ReflectionException $exception) {
                continue;
            }
        }
        return '';
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function safeIdentifier($value)
    {
        $identifier = trim((string) $value);
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier) ? $identifier : '';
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
        return $this->withApprovalLock($proposalId, function () use ($proposalId, $approverContext, $reason) {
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
        });
    }

    /**
     * Restore a failed preflight/save attempt so the proposal can be revised and retried safely.
     *
     * @param array<string, mixed> $proposal
     * @param string $reason
     * @return void
     */
    private function restorePending(array &$proposal, $reason)
    {
        $latest = $this->store->get($proposal['id']);
        if ($latest && (string) $latest['status'] !== self::STATUS_APPROVING) {
            throw new \RuntimeException(
                '提案已脱离 approving 状态，拒绝恢复 pending 覆盖终态: '
                . (isset($latest['status']) ? (string) $latest['status'] : 'unknown')
            );
        }
        $proposal['status'] = self::STATUS_PENDING;
        $proposal['approval_error'] = (string) $reason;
        $proposal['updated_at'] = gmdate('c');
        unset($proposal['approving_by'], $proposal['approving_at']);
        $this->store->put($proposal);
    }

    /**
     * Serialize approval/rejection for stores that only expose get/put.
     *
     * @param string $proposalId
     * @param callable $callback
     * @return mixed
     */
    private function withApprovalLock($proposalId, callable $callback)
    {
        $lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'deckcore-field-proposal-approval-'
            . hash('sha256', $this->resourceKey . ':' . (string) $proposalId) . '.lock';
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            throw new \RuntimeException('无法建立提案审批互斥锁');
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new \RuntimeException('提案正在审批中，请勿重复提交');
        }
        try {
            return call_user_func($callback);
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Serialize approvals that target the same resource field.
     *
     * The proposal claim only prevents the same proposal from running twice. Two distinct
     * proposals can still carry the same base_hash; blocking on this key makes the later
     * approval re-read the config after the first one commits.
     *
     * @param string $fieldCode
     * @param callable $callback
     * @return mixed
     */
    private function withFieldApprovalLock($fieldCode, callable $callback)
    {
        $lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'deckcore-field-proposal-target-'
            . hash('sha256', $this->resourceKey . ':' . (string) $fieldCode) . '.lock';
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            throw new \RuntimeException('无法建立目标字段审批互斥锁');
        }
        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new \RuntimeException('目标字段审批锁获取失败');
        }
        try {
            return call_user_func($callback);
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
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
