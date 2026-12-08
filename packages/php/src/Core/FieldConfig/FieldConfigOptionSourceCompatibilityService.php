<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 查表选项来源的宿主历史兼容服务。
 *
 * 该服务只归一化宿主兼容配置和请求级运行时过滤，不执行数据库查询；
 * 旧配置补齐规则由宿主注册，框架不推断业务字段或连接。
 */
class FieldConfigOptionSourceCompatibilityService
{
    /** @var OptionSourceNormalizer */
    private $normalizer;

    /** @var callable|null 宿主的旧来源补齐函数。 */
    private $compatibility;

    /**
     * @param OptionSourceNormalizer $normalizer 来源过滤归一化器。
     * @param callable|null $compatibility 宿主纯转换函数，接收并返回来源数组。
     */
    public function __construct(?OptionSourceNormalizer $normalizer = null, ?callable $compatibility = null)
    {
        $this->normalizer = $normalizer ?: new OptionSourceNormalizer();
        if ($compatibility !== null) {
            $this->compatibility = $compatibility;
            return;
        }
        $resolved = HostRuntime::config('flowdesk.fieldConfig.optionSourceCompatibility');
        if (!is_callable($resolved)) {
            $resolved = DeckCore::get()->config()->get('fieldConfig.optionSourceCompatibility');
        }
        $this->compatibility = is_callable($resolved) ? $resolved : null;
    }

    /**
     * 通过宿主兼容函数补齐历史来源；未注册时原样返回。
     *
     * @param array $source 查表来源。
     * @return array
     */
    public function withLegacyGroupLabel(array $source)
    {
        return is_callable($this->compatibility) ? call_user_func($this->compatibility, $source) : $source;
    }

    /**
     * 合并请求允许字段对应的运行时过滤，并先应用历史来源兼容。
     *
     * @param array $source 查表来源。
     * @param array $params 请求参数。
     * @param array $allowedRuntimeFilterKeys 页面声明的依赖字段。
     * @return array
     */
    public function withRuntimeFilters(array $source, array $params, array $allowedRuntimeFilterKeys)
    {
        $source = $this->withLegacyGroupLabel($source);
        $filters = $this->runtimeFilters($params, $allowedRuntimeFilterKeys);
        if (empty($filters)) {
            return $source;
        }
        $source['filters'] = array_merge($this->normalizer->normalizeFilters(isset($source['filters']) ? $source['filters'] : []), $filters);
        return $source;
    }

    /**
     * 从结构化过滤参数或兼容的平铺参数中提取允许字段。
     *
     * 结构化 `where`、`filters`、`filter` 优先；平铺字段仅作为旧页面兼容，
     * 且始终限制在调用方声明的字段白名单内。
     *
     * @param array $params 请求参数。
     * @param array $allowedRuntimeFilterKeys 允许字段。
     * @return array
     */
    public function runtimeFilters(array $params, array $allowedRuntimeFilterKeys)
    {
        $allowed = [];
        foreach ($allowedRuntimeFilterKeys as $requestedField) {
            $field = DataValue::safeIdentifier((string)$requestedField);
            if ($field !== '') {
                $allowed[$field] = true;
            }
        }
        if (empty($allowed)) {
            return [];
        }

        foreach (['where', 'filters', 'filter'] as $key) {
            $value = DataValue::value($params, $key, []);
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : [];
            }
            if (is_array($value) && !empty($value)) {
                return array_values(array_filter(
                    $this->normalizer->normalizeFilters($value),
                    function ($filter) use ($allowed) {
                        return isset($filter['field']) && isset($allowed[(string)$filter['field']]);
                    }
                ));
            }
        }

        $filters = [];
        foreach (array_keys($allowed) as $field) {
            if (!array_key_exists($field, $params)) {
                continue;
            }
            $value = $params[$field];
            if (is_string($value) && strpos($value, ',') !== false) {
                $value = array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
            }
            $filters[$field] = $value;
        }
        return $this->normalizer->normalizeFilters($filters);
    }
}
