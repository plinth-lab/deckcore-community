<?php

namespace Plinth\DeckCore\Core\Traits;

use Plinth\DeckCore\Core\Validation\FieldValidator;
use Plinth\DeckCore\Core\Validation\ValidationException;
use Plinth\DeckCore\Core\Response\ResponseEnvelope;

/**
 * DeckCore 表单验证 Trait
 *
 * 在 Controller 中使用此 Trait，自动获得字段值校验能力
 *
 * 使用示例：
 * ```php
 * class VipUserController
 * {
 *     use DeckCoreValidation;
 *
 *     protected $featureKey = 'vip.user.index';
 *     protected $scopeKey = 'vip.user.profile';
 *
 *     public function save($request)
 *     {
 *         $data = $request['data'];
 *         $subject = ['userId' => $request['userId']];
 *
 *         // 验证字段值
 *         $this->validateDeckCoreFields($data, $subject);
 *
 *         // 保存数据
 *         // ...
 *     }
 * }
 * ```
 */
trait DeckCoreValidation
{
    /**
     * 字段验证器（延迟初始化）
     */
    private $fieldValidator;

    /**
     * 功能键（子类必须定义）
     */
    protected $featureKey;

    /**
     * 范围键（子类必须定义）
     */
    protected $scopeKey;

    /**
     * 获取字段验证器
     */
    protected function getFieldValidator(): FieldValidator
    {
        if (!$this->fieldValidator) {
            // 从容器获取（依赖注入）
            // 临时实现：直接创建（后续改为依赖注入）
            throw new \RuntimeException('FieldValidator 需要通过依赖注入提供');
        }

        return $this->fieldValidator;
    }

    /**
     * 设置字段验证器（用于依赖注入）
     */
    public function setFieldValidator(FieldValidator $validator)
    {
        $this->fieldValidator = $validator;
    }

    /**
     * 验证单个字段值
     *
     * @param string $fieldKey 字段键
     * @param mixed  $value    字段值
     * @param array  $subject  权限主体
     * @throws ValidationException 值不合法时抛出异常
     */
    protected function validateDeckCoreField(string $fieldKey, $value, array $subject = [])
    {
        $this->ensureKeysConfigured();

        $this->getFieldValidator()->validateFieldValue(
            $this->featureKey,
            $this->scopeKey,
            $fieldKey,
            $value,
            $subject
        );
    }

    /**
     * 验证多个字段
     *
     * @param array $data    字段数据 ['field1' => value1, 'field2' => value2]
     * @param array $subject 权限主体
     * @throws ValidationException 有字段值不合法时抛出异常
     */
    protected function validateDeckCoreFields(array $data, array $subject = [])
    {
        $this->ensureKeysConfigured();

        $this->getFieldValidator()->validateFields(
            $this->featureKey,
            $this->scopeKey,
            $data,
            $subject
        );
    }

    /**
     * 验证字段值（不抛出异常）
     *
     * @param string $fieldKey 字段键
     * @param mixed  $value    字段值
     * @param array  $subject  权限主体
     * @return bool 值是否合法
     */
    protected function isDeckCoreFieldValid(string $fieldKey, $value, array $subject = []): bool
    {
        $this->ensureKeysConfigured();

        return $this->getFieldValidator()->isValid(
            $this->featureKey,
            $this->scopeKey,
            $fieldKey,
            $value,
            $subject
        );
    }

    /**
     * 验证并返回响应（便捷方法）
     *
     * @param array $data    字段数据
     * @param array $subject 权限主体
     * @return array|null 如果验证失败，返回错误响应；成功返回 null
     */
    protected function validateAndRespond(array $data, array $subject = [])
    {
        try {
            $this->validateDeckCoreFields($data, $subject);
            return null; // 验证成功
        } catch (ValidationException $e) {
            return ResponseEnvelope::error($e->getMessage(), [
                'errorType' => 'validation_error',
                'errors' => $e->getErrors(),
                'context' => $e->getContext(),
            ])->toArray();
        }
    }

    /**
     * 确保 featureKey 和 scopeKey 已配置
     */
    private function ensureKeysConfigured()
    {
        if (empty($this->featureKey)) {
            throw new \RuntimeException('未配置 $featureKey，请在 Controller 中定义 protected $featureKey = "your.feature.key"');
        }

        if (empty($this->scopeKey)) {
            throw new \RuntimeException('未配置 $scopeKey，请在 Controller 中定义 protected $scopeKey = "your.scope.key"');
        }
    }

    /**
     * 保存前验证钩子（在 save 方法中调用）
     *
     * @param array $data    要保存的数据
     * @param array $subject 权限主体
     * @throws ValidationException 验证失败时抛出异常
     */
    protected function beforeSave(array $data, array $subject = [])
    {
        $this->validateDeckCoreFields($data, $subject);
    }

    /**
     * 批量操作前验证钩子
     *
     * @param array $records 批量数据 [['field1' => v1], ['field1' => v2]]
     * @param array $subject 权限主体
     * @throws ValidationException 验证失败时抛出异常
     */
    protected function beforeBatchSave(array $records, array $subject = [])
    {
        foreach ($records as $index => $record) {
            try {
                $this->validateDeckCoreFields($record, $subject);
            } catch (ValidationException $e) {
                throw new ValidationException(
                    "第 " . ($index + 1) . " 条记录验证失败: " . $e->getMessage(),
                    array_merge($e->getContext(), ['recordIndex' => $index])
                );
            }
        }
    }
}
