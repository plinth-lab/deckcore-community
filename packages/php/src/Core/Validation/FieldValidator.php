<?php

namespace Plinth\DeckCore\Core\Validation;

use Plinth\DeckCore\Core\Service\OptionResolver;

/** Validates submitted values against resolved field metadata and option dictionaries. */
class FieldValidator
{
    private $optionResolver;

    public function __construct(OptionResolver $optionResolver)
    {
        $this->optionResolver = $optionResolver;
    }

    /**
     * 验证字段值是否合法
     *
     * @param string $featureKey 功能键
     * @param string $scopeKey   范围键
     * @param string $fieldKey   字段键
     * @param mixed  $value      字段值
     * @param array  $subject    权限主体
     * @throws ValidationException 值不合法时抛出异常
     */
    public function validateFieldValue(
        string $featureKey,
        string $scopeKey,
        string $fieldKey,
        $value,
        array $subject = []
    ) {
        // 空值跳过校验（由 required 规则处理）
        if ($value === null || $value === '' || $value === []) {
            return;
        }

        // 获取允许的选项
        $allowedOptions = $this->optionResolver->resolveOptions(
            $featureKey,
            $scopeKey,
            $fieldKey,
            [],
            $subject
        );

        // 如果没有配置选项，跳过校验
        if (empty($allowedOptions)) {
            return;
        }

        $allowedValues = array_column($allowedOptions, 'value');

        // 转换为数组统一处理
        $valuesToCheck = is_array($value) ? $value : [$value];

        // 检查每个值是否在允许列表中
        $invalidValues = [];
        foreach ($valuesToCheck as $v) {
            if (!in_array($v, $allowedValues, false)) {
                $invalidValues[] = $v;
            }
        }

        if (!empty($invalidValues)) {
            $invalidStr = implode(', ', $invalidValues);
            throw new ValidationException(
                "字段 {$fieldKey} 的值 [{$invalidStr}] 无权限或不存在",
                [
                    'fieldKey' => $fieldKey,
                    'invalidValues' => $invalidValues,
                    'allowedValues' => $allowedValues,
                ]
            );
        }
    }

    /**
     * 批量验证多个字段
     *
     * @param string $featureKey 功能键
     * @param string $scopeKey   范围键
     * @param array  $data       字段数据 ['field1' => value1, 'field2' => value2]
     * @param array  $subject    权限主体
     * @throws ValidationException 有字段值不合法时抛出异常
     */
    public function validateFields(
        string $featureKey,
        string $scopeKey,
        array $data,
        array $subject = []
    ) {
        $errors = [];

        foreach ($data as $fieldKey => $value) {
            try {
                $this->validateFieldValue($featureKey, $scopeKey, $fieldKey, $value, $subject);
            } catch (ValidationException $e) {
                $errors[$fieldKey] = $e->getMessage();
            }
        }

        if (!empty($errors)) {
            throw new ValidationException(
                '表单校验失败，共 ' . count($errors) . ' 个字段错误',
                ['errors' => $errors]
            );
        }
    }

    /**
     * 验证字段值（不抛出异常，返回布尔值）
     *
     * @param string $featureKey 功能键
     * @param string $scopeKey   范围键
     * @param string $fieldKey   字段键
     * @param mixed  $value      字段值
     * @param array  $subject    权限主体
     * @return bool 值是否合法
     */
    public function isValid(
        string $featureKey,
        string $scopeKey,
        string $fieldKey,
        $value,
        array $subject = []
    ): bool {
        try {
            $this->validateFieldValue($featureKey, $scopeKey, $fieldKey, $value, $subject);
            return true;
        } catch (ValidationException $e) {
            return false;
        }
    }

    /**
     * 验证并返回详细结果
     *
     * @param string $featureKey 功能键
     * @param string $scopeKey   范围键
     * @param string $fieldKey   字段键
     * @param mixed  $value      字段值
     * @param array  $subject    权限主体
     * @return array ['valid' => bool, 'errors' => array, 'invalidValues' => array]
     */
    public function validate(
        string $featureKey,
        string $scopeKey,
        string $fieldKey,
        $value,
        array $subject = []
    ): array {
        try {
            $this->validateFieldValue($featureKey, $scopeKey, $fieldKey, $value, $subject);
            return [
                'valid' => true,
                'errors' => [],
                'invalidValues' => [],
            ];
        } catch (ValidationException $e) {
            $context = $e->getContext();
            return [
                'valid' => false,
                'errors' => [$e->getMessage()],
                'invalidValues' => isset($context['invalidValues']) ? $context['invalidValues'] : [],
            ];
        }
    }
}
