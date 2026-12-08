<?php

namespace Plinth\DeckCore\Examples;

use Plinth\DeckCore\Core\Traits\DeckCoreValidation;
use Plinth\DeckCore\Core\Response\ResponseEnvelope;
use Plinth\DeckCore\Core\Validation\ValidationException;

/**
 * VIP 用户管理示例 Controller
 *
 * 展示如何使用 DeckCoreValidation Trait 进行字段值校验
 */
class VipUserController
{
    use DeckCoreValidation;

    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->featureKey = 'vip.user.index';
        $this->scopeKey = 'vip.user.profile';
    }

    /**
     * 保存用户信息
     *
     * 示例 1：手动调用验证
     */
    public function save(array $request)
    {
        $data = $request['data'] ?? [];
        $subject = [
            'userId' => $request['userId'] ?? '',
            'userName' => $request['userName'] ?? '',
        ];

        // 方式 1：手动验证，抛出异常
        try {
            $this->validateDeckCoreFields($data, $subject);
        } catch (ValidationException $e) {
            return ResponseEnvelope::error($e->getMessage(), [
                'errorType' => 'validation_error',
                'errors' => $e->getErrors(),
            ])->toArray();
        }

        // 验证通过，保存数据
        $this->db->table('vip_user')->insert($data);

        return ResponseEnvelope::success(['id' => $this->db->lastInsertId()])->toArray();
    }

    /**
     * 更新用户信息
     *
     * 示例 2：使用便捷方法
     */
    public function update(array $request)
    {
        $id = $request['id'] ?? 0;
        $data = $request['data'] ?? [];
        $subject = ['userId' => $request['userId'] ?? ''];

        // 方式 2：使用便捷方法，自动返回错误响应
        $errorResponse = $this->validateAndRespond($data, $subject);
        if ($errorResponse) {
            return $errorResponse;
        }

        // 验证通过，更新数据
        $this->db->table('vip_user')->where('id', $id)->update($data);

        return ResponseEnvelope::success(['updated' => true])->toArray();
    }

    /**
     * 批量导入
     *
     * 示例 3：使用 beforeBatchSave 钩子
     */
    public function batchImport(array $request)
    {
        $records = $request['records'] ?? [];
        $subject = ['userId' => $request['userId'] ?? ''];

        try {
            // 批量验证
            $this->beforeBatchSave($records, $subject);

            // 验证通过，批量插入
            $this->db->table('vip_user')->insertAll($records);

            return ResponseEnvelope::success([
                'imported' => count($records)
            ])->toArray();

        } catch (ValidationException $e) {
            return ResponseEnvelope::error($e->getMessage(), [
                'errorType' => 'batch_validation_error',
                'context' => $e->getContext(),
            ])->toArray();
        }
    }

    /**
     * 检查字段值是否合法
     *
     * 示例 4：不抛出异常的验证
     */
    public function checkFieldValue(array $request)
    {
        $fieldKey = $request['fieldKey'] ?? '';
        $value = $request['value'] ?? null;
        $subject = ['userId' => $request['userId'] ?? ''];

        $isValid = $this->isDeckCoreFieldValid($fieldKey, $value, $subject);

        return ResponseEnvelope::success([
            'fieldKey' => $fieldKey,
            'value' => $value,
            'isValid' => $isValid,
        ])->toArray();
    }

    /**
     * 创建用户（带自动验证）
     *
     * 示例 5：使用 beforeSave 钩子
     */
    public function create(array $request)
    {
        $data = $request['data'] ?? [];
        $subject = ['userId' => $request['userId'] ?? ''];

        try {
            // 调用钩子，自动验证
            $this->beforeSave($data, $subject);

            // 业务逻辑：检查重复等
            $exists = $this->db->table('vip_user')
                ->where('uid', $data['uid'])
                ->find();

            if ($exists) {
                return ResponseEnvelope::error('用户已存在')->toArray();
            }

            // 插入数据
            $this->db->table('vip_user')->insert($data);

            return ResponseEnvelope::success(['id' => $this->db->lastInsertId()])->toArray();

        } catch (ValidationException $e) {
            return ResponseEnvelope::error($e->getMessage(), [
                'errorType' => 'validation_error',
                'errors' => $e->getErrors(),
            ])->toArray();
        }
    }

    /**
     * 转移归属
     *
     * 示例 6：只验证特定字段
     */
    public function transferOwner(array $request)
    {
        $ids = $request['ids'] ?? [];
        $newOwner = $request['newOwner'] ?? '';
        $subject = ['userId' => $request['userId'] ?? ''];

        try {
            // 只验证 owner 字段
            $this->validateDeckCoreField('owner', $newOwner, $subject);

            // 批量更新归属
            $this->db->table('vip_user')
                ->whereIn('id', $ids)
                ->update(['owner' => $newOwner]);

            return ResponseEnvelope::success([
                'transferred' => count($ids)
            ])->toArray();

        } catch (ValidationException $e) {
            return ResponseEnvelope::error($e->getMessage())->toArray();
        }
    }
}
