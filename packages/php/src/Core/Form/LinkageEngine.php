<?php

namespace Plinth\DeckCore\Core\Form;

/**
 * 联动规则引擎
 *
 * 支持复杂的表单字段联动规则：
 * - 条件显示/隐藏（visibilityRules）
 * - 条件启用/禁用（enableRules）
 * - 动态计算（computeRules）
 * - 选项过滤（optionFilterRules）
 */
class LinkageEngine
{
    /**
     * 评估联动规则
     *
     * @param array $rules 联动规则配置
     * @param array $formData 表单数据
     * @return array 评估结果
     */
    public function evaluate(array $rules, array $formData): array
    {
        $result = [
            'visibility' => [],  // 字段显示/隐藏状态
            'enabled' => [],     // 字段启用/禁用状态
            'computed' => [],    // 计算后的字段值
            'options' => [],     // 过滤后的选项
        ];

        foreach ($rules as $fieldKey => $rule) {
            // 显示规则
            if (isset($rule['visibilityRules'])) {
                $result['visibility'][$fieldKey] = $this->evaluateVisibility(
                    $rule['visibilityRules'],
                    $formData
                );
            }

            // 启用规则
            if (isset($rule['enableRules'])) {
                $result['enabled'][$fieldKey] = $this->evaluateEnable(
                    $rule['enableRules'],
                    $formData
                );
            }

            // 计算规则
            if (isset($rule['computeRules'])) {
                $result['computed'][$fieldKey] = $this->evaluateCompute(
                    $rule['computeRules'],
                    $formData
                );
            }

            // 选项过滤规则
            if (isset($rule['optionFilterRules'])) {
                $result['options'][$fieldKey] = $this->evaluateOptionFilter(
                    $rule['optionFilterRules'],
                    $formData
                );
            }
        }

        return $result;
    }

    /**
     * 评估显示规则
     */
    private function evaluateVisibility(array $rules, array $formData): bool
    {
        foreach ($rules as $rule) {
            if ($this->matchCondition($rule['when'], $formData)) {
                return isset($rule['then']) && $rule['then'] === 'show';
            }
        }

        // 默认显示
        return true;
    }

    /**
     * 评估启用规则
     */
    private function evaluateEnable(array $rules, array $formData): bool
    {
        foreach ($rules as $rule) {
            if ($this->matchCondition($rule['when'], $formData)) {
                return isset($rule['then']) && $rule['then'] === 'enable';
            }
        }

        // 默认启用
        return true;
    }

    /**
     * 评估计算规则
     */
    private function evaluateCompute(array $rules, array $formData)
    {
        foreach ($rules as $rule) {
            if ($this->matchCondition($rule['when'], $formData)) {
                return $this->executeFormula($rule['formula'], $formData);
            }
        }

        return null;
    }

    /**
     * 评估选项过滤规则
     */
    private function evaluateOptionFilter(array $rules, array $formData)
    {
        foreach ($rules as $rule) {
            if ($this->matchCondition($rule['when'], $formData)) {
                return isset($rule['filter']) ? $rule['filter'] : null;
            }
        }

        return null;
    }

    /**
     * 匹配条件表达式
     */
    private function matchCondition(array $condition, array $formData): bool
    {
        // and 逻辑
        if (isset($condition['and'])) {
            foreach ($condition['and'] as $subCondition) {
                if (!$this->matchCondition($subCondition, $formData)) {
                    return false;
                }
            }
            return true;
        }

        // or 逻辑
        if (isset($condition['or'])) {
            foreach ($condition['or'] as $subCondition) {
                if ($this->matchCondition($subCondition, $formData)) {
                    return true;
                }
            }
            return false;
        }

        // not 逻辑
        if (isset($condition['not'])) {
            return !$this->matchCondition($condition['not'], $formData);
        }

        // 单个字段条件
        foreach ($condition as $fieldKey => $expression) {
            $fieldValue = $this->getFieldValue($fieldKey, $formData);

            if (!$this->matchExpression($fieldValue, $expression)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 匹配表达式
     */
    private function matchExpression($value, $expression): bool
    {
        if (!is_array($expression)) {
            // 简单相等比较
            return $value == $expression;
        }

        // 操作符表达式
        foreach ($expression as $operator => $operand) {
            switch ($operator) {
                case 'eq':
                    return $value == $operand;
                case 'ne':
                    return $value != $operand;
                case 'gt':
                    return $value > $operand;
                case 'gte':
                    return $value >= $operand;
                case 'lt':
                    return $value < $operand;
                case 'lte':
                    return $value <= $operand;
                case 'in':
                    return is_array($operand) && in_array($value, $operand);
                case 'notIn':
                    return is_array($operand) && !in_array($value, $operand);
                case 'isEmpty':
                    return empty($value);
                case 'isNotEmpty':
                    return !empty($value);
                case 'contains':
                    return is_string($value) && strpos($value, $operand) !== false;
                case 'startsWith':
                    return is_string($value) && strpos($value, $operand) === 0;
                case 'endsWith':
                    return is_string($value) && substr($value, -strlen($operand)) === $operand;
                case 'matches':
                    return is_string($value) && preg_match($operand, $value);
                default:
                    throw new \InvalidArgumentException("Unknown operator: {$operator}");
            }
        }

        return true;
    }

    /**
     * 执行公式计算
     */
    private function executeFormula(string $formula, array $formData)
    {
        // 替换字段引用
        $expression = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function($matches) use ($formData) {
            $fieldKey = $matches[1];
            $value = $this->getFieldValue($fieldKey, $formData);
            return is_numeric($value) ? $value : 0;
        }, $formula);

        // 安全计算（使用白名单）
        $allowedOperators = ['+', '-', '*', '/', '(', ')', '.', ' '];
        $safeExpression = preg_replace('/[^0-9' . preg_quote(implode('', $allowedOperators), '/') . ']/', '', $expression);

        try {
            // 使用 eval 计算（已做安全处理）
            return eval("return {$safeExpression};");
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 获取字段值（支持嵌套）
     */
    private function getFieldValue(string $fieldKey, array $formData)
    {
        // 支持点号分隔的嵌套字段
        if (strpos($fieldKey, '.') !== false) {
            $parts = explode('.', $fieldKey);
            $value = $formData;

            foreach ($parts as $part) {
                if (!isset($value[$part])) {
                    return null;
                }
                $value = $value[$part];
            }

            return $value;
        }

        return isset($formData[$fieldKey]) ? $formData[$fieldKey] : null;
    }

    /**
     * 验证联动规则配置
     */
    public function validateRules(array $rules): array
    {
        $errors = [];

        foreach ($rules as $fieldKey => $rule) {
            // 检查规则类型
            $validRuleTypes = ['visibilityRules', 'enableRules', 'computeRules', 'optionFilterRules'];
            $ruleTypes = array_keys($rule);
            $invalidTypes = array_diff($ruleTypes, $validRuleTypes);

            if (!empty($invalidTypes)) {
                $errors[] = "字段 {$fieldKey} 包含无效的规则类型: " . implode(', ', $invalidTypes);
            }

            // 检查计算公式
            if (isset($rule['computeRules'])) {
                foreach ($rule['computeRules'] as $index => $computeRule) {
                    if (empty($computeRule['formula'])) {
                        $errors[] = "字段 {$fieldKey} 的计算规则 #{$index} 缺少 formula";
                    }
                }
            }
        }

        return $errors;
    }
}
