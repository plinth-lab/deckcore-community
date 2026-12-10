<?php

namespace Plinth\DeckCore\Core\AI;

use Plinth\DeckCore\Core\FieldConfig\ExtensionFieldProposalStoreInterface;

/**
 * 受控 AI 多步执行计划引擎（PHP 7.2 ~ 8.5 兼容）。
 *
 * 同时支持两种运行模式（通过 approval_mode 选择性开启，流程完全一致）：
 * - `inline`（默认，零新表）：Dry-Run 预览校验 → 当前登录人现场点「确认执行」→ 按序落库；
 * - `async`（可选，复用提案存储/消息中心）：Dry-Run 预览 → 生成待审批单 → 管理员异步批准并按序落库。
 *
 * 多步引用语义：
 * - 预览阶段绝不生成真实 ID（如 mother_id / app_id），占位展示为 `<批准后自动生成>`；
 * - 批准执行阶段按序执行 Step 1 -> Step N，自动将后续步骤字段中的 `{{$step1.mother_id}}`
 *   替换为前序步骤真实返回的 ID，并在任一步失败时立即中止且如实返回已完成与失败步骤。
 * - 异步批准先原子抢占 `approving` 过渡态，避免并发请求重复执行有副作用的步骤。
 */
class AiActionPlanRunner
{
    const MODE_INLINE = 'inline';
    const MODE_ASYNC = 'async';
    const STATUS_PENDING = 'pending_approval';
    const STATUS_APPROVING = 'approving';
    const STATUS_APPROVED = 'approved';
    const STATUS_FAILED = 'failed';

    /** @var string */
    private $approvalMode;

    /** @var array<string, array{validate:callable,execute:callable,side_effects?:array<int,string>}> */
    private $handlers = [];

    /** @var ExtensionFieldProposalStoreInterface|null */
    private $store;

    /**
     * @param string $approvalMode 'inline'（零新表）或 'async'（持久化待审批）
     * @param ExtensionFieldProposalStoreInterface|null $store async 模式下必填
     */
    public function __construct($approvalMode = self::MODE_INLINE, ?ExtensionFieldProposalStoreInterface $store = null)
    {
        $mode = trim((string) $approvalMode);
        if (!in_array($mode, [self::MODE_INLINE, self::MODE_ASYNC], true)) {
            throw new \InvalidArgumentException('Unsupported approval_mode: ' . $mode);
        }
        if ($mode === self::MODE_ASYNC && $store === null) {
            throw new \InvalidArgumentException('async approval_mode requires a proposal store');
        }
        $this->approvalMode = $mode;
        $this->store = $store;
    }

    /**
     * 注册一种可执行业务动作（如 mother_app.create、app.create、extension_field.save）。
     *
     * @param string $actionKey
     * @param callable $validate fn(array $fields, array $context): array{valid:bool,errors?:array,normalized?:array,placeholders?:array,side_effects?:array}
     * @param callable $execute fn(array $fields, array $approverContext): array{ok:bool,outputs?:array,error?:string}
     * @param array<int, string> $defaultSideEffects
     * @return $this
     */
    public function registerAction($actionKey, callable $validate, callable $execute, array $defaultSideEffects = [])
    {
        $this->handlers[(string) $actionKey] = [
            'validate' => $validate,
            'execute' => $execute,
            'side_effects' => $defaultSideEffects,
        ];
        return $this;
    }

    /**
     * 干跑校验多步执行计划：只做校验与占位预览，绝不写库、绝不消耗真实 ID。
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function dryRun(array $plan, array $context = [])
    {
        $steps = isset($plan['steps']) && is_array($plan['steps']) ? array_values($plan['steps']) : [];
        if (empty($steps)) {
            return ['valid' => false, 'errors' => ['steps' => '执行计划至少包含 1 个步骤']];
        }

        $previewSteps = [];
        $allSideEffects = [];
        $hasErrors = false;

        foreach ($steps as $idx => $step) {
            $stepId = isset($step['step_id']) && trim((string) $step['step_id']) !== ''
                ? trim((string) $step['step_id'])
                : 'step' . ($idx + 1);
            $action = isset($step['action']) ? trim((string) $step['action']) : '';
            $title = isset($step['title']) ? trim((string) $step['title']) : $action;
            $fields = isset($step['fields']) && is_array($step['fields']) ? $step['fields'] : [];

            if (!isset($this->handlers[$action])) {
                $hasErrors = true;
                $previewSteps[] = [
                    'step_id' => $stepId,
                    'action' => $action,
                    'title' => $title,
                    'fields' => $fields,
                    'valid' => false,
                    'errors' => ['action' => '未注册的业务动作: ' . $action],
                    'placeholders' => [],
                    'side_effects' => [],
                ];
                continue;
            }

            $handler = $this->handlers[$action];
            $valResult = call_user_func($handler['validate'], $fields, $context);
            $isValid = !empty($valResult['valid']);
            if (!$isValid) {
                $hasErrors = true;
            }
            $sideEffects = isset($valResult['side_effects']) && is_array($valResult['side_effects'])
                ? $valResult['side_effects']
                : $handler['side_effects'];
            foreach ($sideEffects as $se) {
                $allSideEffects[] = '[' . $stepId . '] ' . $se;
            }

            $previewSteps[] = [
                'step_id' => $stepId,
                'action' => $action,
                'title' => $title,
                'fields' => isset($valResult['normalized']) && is_array($valResult['normalized']) ? $valResult['normalized'] : $fields,
                'valid' => $isValid,
                'errors' => isset($valResult['errors']) && is_array($valResult['errors']) ? $valResult['errors'] : [],
                'placeholders' => isset($valResult['placeholders']) && is_array($valResult['placeholders']) ? $valResult['placeholders'] : [],
                'side_effects' => $sideEffects,
            ];
        }

        return [
            'valid' => !$hasErrors,
            'approval_mode' => $this->approvalMode,
            'summary' => isset($plan['summary']) ? trim((string) $plan['summary']) : '',
            'steps' => $previewSteps,
            'side_effects' => $allSideEffects,
            'dry_run_only' => true,
        ];
    }

    /**
     * 在 async 模式下提交一条待审批执行计划（绝不执行写操作）。
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function submitForApproval(array $plan, array $meta = [])
    {
        if ($this->approvalMode !== self::MODE_ASYNC || $this->store === null) {
            throw new \RuntimeException('当前为 inline 零表模式，无需提交异步审批单，请直接走确认执行');
        }
        $preview = $this->dryRun($plan, $meta);
        if (empty($preview['valid'])) {
            return ['created' => false, 'preview' => $preview];
        }
        $id = 'plan_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $now = gmdate('c');
        $record = [
            'id' => $id,
            'status' => self::STATUS_PENDING,
            'approval_mode' => self::MODE_ASYNC,
            'summary' => $preview['summary'],
            'steps' => $preview['steps'],
            'side_effects' => $preview['side_effects'],
            'proposer' => isset($meta['proposer']) ? (string) $meta['proposer'] : 'ai_assistant',
            'source' => isset($meta['source']) ? (string) $meta['source'] : 'chat',
            'reason' => isset($meta['reason']) ? (string) $meta['reason'] : '',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->store->put($record);
        return ['created' => true, 'proposal' => $record];
    }

    /**
     * 人工确认后按序执行多步计划（inline 与 async 批准后共用此方法）。
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $approverContext 必须包含 is_human_session === true 与非空 actor
     * @return array<string, mixed>
     */
    public function execute(array $plan, array $approverContext)
    {
        $this->assertHumanApprover($approverContext);
        $preview = $this->dryRun($plan, $approverContext);
        if (empty($preview['valid'])) {
            return ['ok' => false, 'error' => '执行计划校验未通过', 'preview' => $preview];
        }

        $outputsByStep = [];
        $results = [];

        foreach ($preview['steps'] as $step) {
            $stepId = $step['step_id'];
            $action = $step['action'];
            $resolvedFields = $this->resolvePlaceholders($step['fields'], $outputsByStep);
            try {
                $execRes = call_user_func(
                    $this->handlers[$action]['execute'],
                    $resolvedFields,
                    $approverContext
                );
            } catch (\Throwable $exception) {
                $errorMessage = trim($exception->getMessage());
                if ($errorMessage === '') {
                    $errorMessage = get_class($exception);
                }
                $results[] = [
                    'step_id' => $stepId,
                    'action' => $action,
                    'title' => $step['title'],
                    'status' => 'failed',
                    'error' => $errorMessage,
                ];
                // A later step may fail after earlier side effects have committed. Return the
                // partial execution truthfully so callers and terminal approval records never
                // report a clean rollback that did not happen.
                return [
                    'ok' => false,
                    'completed_steps' => count($outputsByStep),
                    'results' => $results,
                    'outputs' => $outputsByStep,
                    'failed_step' => $stepId,
                    'error' => $errorMessage,
                ];
            }

            if (empty($execRes['ok'])) {
                $results[] = [
                    'step_id' => $stepId,
                    'action' => $action,
                    'title' => $step['title'],
                    'status' => 'failed',
                    'error' => isset($execRes['error']) ? (string) $execRes['error'] : '执行失败',
                ];
                return [
                    'ok' => false,
                    'completed_steps' => count($outputsByStep),
                    'results' => $results,
                ];
            }

            $outputs = isset($execRes['outputs']) && is_array($execRes['outputs']) ? $execRes['outputs'] : [];
            $outputsByStep[$stepId] = $outputs;
            $results[] = [
                'step_id' => $stepId,
                'action' => $action,
                'title' => $step['title'],
                'status' => 'completed',
                'outputs' => $outputs,
            ];
        }

        return [
            'ok' => true,
            'completed_steps' => count($results),
            'results' => $results,
            'outputs' => $outputsByStep,
            'executed_by' => trim((string) $approverContext['actor']),
            'executed_at' => gmdate('c'),
        ];
    }

    /**
     * async 模式下管理员批准并执行待审批计划。
     *
     * @param string $planId
     * @param array<string, mixed> $approverContext
     * @return array<string, mixed>
     */
    public function approveAndExecute($planId, array $approverContext)
    {
        $this->assertHumanApprover($approverContext);
        if ($this->store === null) {
            throw new \RuntimeException('proposal store not configured');
        }
        $actor = trim((string) $approverContext['actor']);

        $approve = function () use ($planId, $approverContext, $actor) {
            $claimedAt = gmdate('c');
            $record = $this->claimPendingPlan($planId, [
                'status' => self::STATUS_APPROVING,
                'approving_by' => $actor,
                'approving_at' => $claimedAt,
                'updated_at' => $claimedAt,
            ]);

            try {
                $exec = $this->execute(
                    ['summary' => $record['summary'], 'steps' => $record['steps']],
                    $approverContext
                );
            } catch (\Throwable $exception) {
                $failedAt = gmdate('c');
                $failedRecord = $this->transitionFromApproving($planId, [
                    'status' => self::STATUS_FAILED,
                    'failed_by' => $actor,
                    'failed_at' => $failedAt,
                    'updated_at' => $failedAt,
                    'execution_result' => [
                        'ok' => false,
                        'error' => $exception->getMessage(),
                    ],
                ]);
                if ($failedRecord === null) {
                    throw new \RuntimeException(
                        '执行失败且审批单已不处于 approving 状态，拒绝覆盖终态: '
                        . $exception->getMessage(),
                        0,
                        $exception
                    );
                }
                throw $exception;
            }

            $finishedAt = gmdate('c');
            $status = !empty($exec['ok']) ? self::STATUS_APPROVED : self::STATUS_FAILED;
            $record = $this->transitionFromApproving($planId, [
                'status' => $status,
                'approved_by' => $actor,
                'approved_at' => $finishedAt,
                'updated_at' => $finishedAt,
                'execution_result' => $exec,
            ]);
            if ($record === null) {
                throw new \RuntimeException(
                    '审批单已脱离 approving 状态，拒绝覆盖其他 worker 写入的终态'
                );
            }
            return array_merge($exec, ['proposal' => $record]);
        };

        if ($this->hasStoreLevelApprovalClaim()) {
            return $approve();
        }
        return $this->withApprovalLock($planId, $approve);
    }

    /**
     * Claim pending -> approving through the shared store when it can provide CAS semantics.
     *
     * @param string $planId
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private function claimPendingPlan($planId, array $patch)
    {
        if ($this->storeHasClaimPending()) {
            $claimed = call_user_func([$this->store, 'claimPending'], (string) $planId, $patch);
            if ($claimed === false || $claimed === null) {
                $latest = $this->store->get($planId);
                $status = $latest && isset($latest['status']) ? (string) $latest['status'] : 'missing';
                throw new \RuntimeException('审批单状态不可批准: ' . $status);
            }
            $record = $this->store->get($planId);
            if (!$record) {
                if (is_array($claimed)) {
                    return $claimed;
                }
                throw new \InvalidArgumentException('审批单不存在: ' . $planId);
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
                    throw new \RuntimeException('审批 CAS patch 包含非法字段: ' . $field);
                }
                $assignments[] = $identifier . ' = ?';
                $params[] = $value;
            }
            $params[] = (string) $planId;
            $params[] = self::STATUS_PENDING;
            $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', $assignments)
                . ' WHERE id = ? AND status = ?';
            $statement = $pdo->prepare($sql);
            $statement->execute($params);
            if ($statement->rowCount() !== 1) {
                $record = $this->store->get($planId);
                if (!$record) {
                    throw new \InvalidArgumentException('审批单不存在: ' . $planId);
                }
                throw new \RuntimeException(
                    '审批单状态不可批准: '
                    . (isset($record['status']) ? (string) $record['status'] : 'unknown')
                );
            }
            $record = $this->store->get($planId);
            if (!$record) {
                throw new \RuntimeException('审批单 CAS 成功后无法读取记录: ' . $planId);
            }
            return $record;
        }

        $record = $this->store->get($planId);
        if (!$record) {
            throw new \InvalidArgumentException('审批单不存在: ' . $planId);
        }
        if ((string) $record['status'] !== self::STATUS_PENDING) {
            throw new \RuntimeException('审批单状态不可批准: ' . $record['status']);
        }
        $record = array_merge($record, $patch);
        $this->store->put($record);
        return $record;
    }

    /**
     * Check the expected approving state immediately before a terminal write.
     *
     * @param string $planId
     * @param array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    private function transitionFromApproving($planId, array $patch)
    {
        $latest = $this->store->get($planId);
        if (!$latest || (string) $latest['status'] !== self::STATUS_APPROVING) {
            return null;
        }
        $record = array_merge($latest, $patch);
        $this->store->put($record);
        return $record;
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
        return $this->store !== null
            && method_exists($this->store, 'claimPending')
            && is_callable([$this->store, 'claimPending']);
    }

    /** @return \PDO|null */
    private function storePdo()
    {
        return $this->resolvePdo($this->store);
    }

    /**
     * Resolve an explicitly exposed PDO connection without reflection into private state.
     *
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
     * Serialize the pending -> approving claim for stores that only expose get/put.
     *
     * @param string $planId
     * @param callable $callback
     * @return mixed
     */
    private function withApprovalLock($planId, callable $callback)
    {
        $lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'deckcore-ai-plan-approval-' . hash('sha256', (string) $planId) . '.lock';
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            throw new \RuntimeException('无法建立审批互斥锁');
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new \RuntimeException('审批计划正在处理中，请勿重复提交');
        }
        try {
            return call_user_func($callback);
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * 递归替换字段值中的 `{{$step1.mother_id}}` 占位引用。
     *
     * @param mixed $value
     * @param array<string, array<string, mixed>> $outputsByStep
     * @return mixed
     */
    private function resolvePlaceholders($value, array $outputsByStep)
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->resolvePlaceholders($v, $outputsByStep);
            }
            return $out;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('/^\{\{\$([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)\}\}$/', trim($value), $m)) {
            $sId = $m[1];
            $key = $m[2];
            if (isset($outputsByStep[$sId]) && array_key_exists($key, $outputsByStep[$sId])) {
                return $outputsByStep[$sId][$key];
            }
        }
        return preg_replace_callback('/\{\{\$([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)\}\}/', function ($m) use ($outputsByStep) {
            $sId = $m[1];
            $key = $m[2];
            if (isset($outputsByStep[$sId]) && array_key_exists($key, $outputsByStep[$sId])) {
                return (string) $outputsByStep[$sId][$key];
            }
            return $m[0];
        }, $value);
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
            throw new \RuntimeException('仅允许真实人工登录会话执行或批准计划');
        }
    }
}
