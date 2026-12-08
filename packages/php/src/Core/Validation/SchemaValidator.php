<?php

namespace Plinth\DeckCore\Core\Validation;

/**
 * Schema 验证器
 *
 * 用于验证 Schema 配置的合法性，包括循环依赖检测
 */
class SchemaValidator
{
    /**
     * 验证 Schema 配置
     *
     * @param array $schema Schema 配置数组
     * @return ValidationResult 验证结果
     */
    public function validate(array $schema): ValidationResult
    {
        $errors = [];

        // 1. 检查必填字段
        $errors = array_merge($errors, $this->validateRequiredFields($schema));

        // 2. 检查字段类型
        $errors = array_merge($errors, $this->validateFieldTypes($schema));

        // 3. 检查循环依赖
        $errors = array_merge($errors, $this->validateDependencies($schema));

        // 4. 检查选项配置
        $errors = array_merge($errors, $this->validateOptionConfigs($schema));

        return new ValidationResult($errors);
    }

    /**
     * 验证必填字段
     */
    private function validateRequiredFields(array $schema): array
    {
        $errors = [];

        if (empty($schema['feature_key'])) {
            $errors[] = 'feature_key 是必填字段';
        }

        if (empty($schema['option_json'])) {
            return $errors; // option_json 为空时，其他检查跳过
        }

        return $errors;
    }

    /**
     * 验证字段类型
     */
    private function validateFieldTypes(array $schema): array
    {
        $errors = [];

        if (empty($schema['option_json'])) {
            return $errors;
        }

        $optionConfig = json_decode($schema['option_json'], true);
        if (!is_array($optionConfig)) {
            $errors[] = 'option_json 必须是有效的 JSON 对象';
            return $errors;
        }

        $supportedTypes = ['fixed', 'dynamic', 'dict'];

        foreach ($optionConfig as $fieldKey => $config) {
            if (!isset($config['type'])) {
                $errors[] = "字段 {$fieldKey} 缺少 type 配置";
                continue;
            }

            if (!in_array($config['type'], $supportedTypes)) {
                $errors[] = "字段 {$fieldKey} 的 type 值 '{$config['type']}' 不支持，仅支持: " . implode(', ', $supportedTypes);
            }

            // 验证动态选项的必填字段
            if ($config['type'] === 'dynamic') {
                $required = ['sourceTable', 'keyField', 'valueField'];
                foreach ($required as $field) {
                    if (empty($config[$field])) {
                        $errors[] = "字段 {$fieldKey} 的动态选项配置缺少必填字段: {$field}";
                    }
                }
            }

            // 验证固定选项的必填字段
            if ($config['type'] === 'fixed') {
                if (empty($config['items']) || !is_array($config['items'])) {
                    $errors[] = "字段 {$fieldKey} 的固定选项配置缺少 items 数组";
                }
            }

            // 验证字典选项的必填字段
            if ($config['type'] === 'dict') {
                if (empty($config['dictKey'])) {
                    $errors[] = "字段 {$fieldKey} 的字典选项配置缺少 dictKey";
                }
            }
        }

        return $errors;
    }

    /**
     * 验证依赖关系（循环依赖检测）
     */
    private function validateDependencies(array $schema): array
    {
        $errors = [];

        if (empty($schema['option_json'])) {
            return $errors;
        }

        $optionConfig = json_decode($schema['option_json'], true);
        if (!is_array($optionConfig)) {
            return $errors;
        }

        // 构建依赖图
        $graph = [];
        foreach ($optionConfig as $fieldKey => $config) {
            if (isset($config['groupBy']['dependsOn'])) {
                $dependsOn = $config['groupBy']['dependsOn'];
                $graph[$fieldKey] = [$dependsOn];
            }
        }

        // 检测循环依赖
        $cycles = $this->detectCycles($graph);
        if (!empty($cycles)) {
            foreach ($cycles as $cycle) {
                $errors[] = '检测到循环依赖: ' . implode(' → ', $cycle) . ' → ' . $cycle[0];
            }
        }

        // 检查依赖的字段是否存在
        foreach ($optionConfig as $fieldKey => $config) {
            if (isset($config['groupBy']['dependsOn'])) {
                $dependsOn = $config['groupBy']['dependsOn'];
                if (!isset($optionConfig[$dependsOn])) {
                    $errors[] = "字段 {$fieldKey} 依赖的字段 {$dependsOn} 不存在";
                }
            }
        }

        // 检查依赖深度
        $depths = $this->calculateDependencyDepths($graph);
        foreach ($depths as $fieldKey => $depth) {
            if ($depth > 3) {
                $errors[] = "字段 {$fieldKey} 的依赖深度为 {$depth}，超过推荐的最大深度 3";
            }
        }

        return $errors;
    }

    /**
     * 验证选项配置
     */
    private function validateOptionConfigs(array $schema): array
    {
        $errors = [];

        if (empty($schema['option_json'])) {
            return $errors;
        }

        $optionConfig = json_decode($schema['option_json'], true);
        if (!is_array($optionConfig)) {
            return $errors;
        }

        foreach ($optionConfig as $fieldKey => $config) {
            // 验证 cascadeMode
            if (isset($config['groupBy']['cascadeMode'])) {
                $mode = $config['groupBy']['cascadeMode'];
                if (!in_array($mode, ['filter', 'reset'])) {
                    $errors[] = "字段 {$fieldKey} 的 cascadeMode 值 '{$mode}' 不支持，仅支持: filter, reset";
                }
            }

            // 验证 cacheTTL
            if (isset($config['cacheTTL'])) {
                $ttl = $config['cacheTTL'];
                if (!is_int($ttl) || $ttl < 0) {
                    $errors[] = "字段 {$fieldKey} 的 cacheTTL 必须是非负整数";
                }
            }
        }

        return $errors;
    }

    /**
     * 检测图中的环（循环依赖）
     *
     * 使用 DFS 检测环
     */
    private function detectCycles(array $graph): array
    {
        $visited = [];
        $recStack = [];
        $cycles = [];

        foreach (array_keys($graph) as $node) {
            if (!isset($visited[$node])) {
                $path = [];
                $this->dfs($node, $graph, $visited, $recStack, $path, $cycles);
            }
        }

        return $cycles;
    }

    /**
     * DFS 深度优先搜索
     */
    private function dfs(
        string $node,
        array $graph,
        array &$visited,
        array &$recStack,
        array &$path,
        array &$cycles
    ): bool {
        $visited[$node] = true;
        $recStack[$node] = true;
        $path[] = $node;

        if (isset($graph[$node])) {
            foreach ($graph[$node] as $neighbor) {
                if (!isset($visited[$neighbor])) {
                    if ($this->dfs($neighbor, $graph, $visited, $recStack, $path, $cycles)) {
                        return true;
                    }
                } elseif (isset($recStack[$neighbor]) && $recStack[$neighbor]) {
                    // 找到环
                    $cycleStart = array_search($neighbor, $path);
                    $cycle = array_slice($path, $cycleStart);
                    $cycles[] = $cycle;
                    return true;
                }
            }
        }

        array_pop($path);
        $recStack[$node] = false;
        return false;
    }

    /**
     * 计算依赖深度
     */
    private function calculateDependencyDepths(array $graph): array
    {
        $depths = [];

        foreach (array_keys($graph) as $node) {
            $depths[$node] = $this->calculateDepth($node, $graph, []);
        }

        return $depths;
    }

    /**
     * 递归计算单个节点的深度
     */
    private function calculateDepth(string $node, array $graph, array $visited): int
    {
        if (isset($visited[$node])) {
            return 0; // 避免循环
        }

        $visited[$node] = true;

        if (!isset($graph[$node]) || empty($graph[$node])) {
            return 0;
        }

        $maxDepth = 0;
        foreach ($graph[$node] as $neighbor) {
            $depth = $this->calculateDepth($neighbor, $graph, $visited);
            $maxDepth = max($maxDepth, $depth);
        }

        return $maxDepth + 1;
    }
}

/**
 * 验证结果类
 */
class ValidationResult
{
    private $errors;

    public function __construct(array $errors)
    {
        $this->errors = $errors;
    }

    public function isValid(): bool
    {
        return empty($this->errors);
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public function getErrorMessage(): string
    {
        if (empty($this->errors)) {
            return '';
        }

        return implode("\n", $this->errors);
    }

    public function toArray(): array
    {
        return [
            'valid' => $this->isValid(),
            'errors' => $this->errors,
        ];
    }
}
