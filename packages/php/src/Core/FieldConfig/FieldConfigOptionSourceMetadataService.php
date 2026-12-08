<?php

namespace Plinth\DeckCore\Core\FieldConfig;

use Plinth\DeckCore\Core\Support\DataValue;

/**
 * 收集字段配置声明的查表来源 metadata。
 *
 * 该服务只处理已经映射的字段配置行和 option_config，不读取数据库；
 * 行提供器与配置解析器由 TP5 facade 注入，避免把配置页目录组合继续
 * 混在 FieldConfigSupport 的运行时查询流程中。
 */
class FieldConfigOptionSourceMetadataService
{
    /** @var FieldConfigOptions */
    private $options;

    /** @var callable */
    private $rowsProvider;

    /** @var callable */
    private $configProvider;

    /**
     * @param FieldConfigOptions $options option_config 类型解析器。
     * @param callable $rowsProvider 返回已映射字段配置行。
     * @param callable $configProvider 从字段配置行返回 option_config。
     */
    public function __construct(FieldConfigOptions $options, callable $rowsProvider, callable $configProvider)
    {
        $this->options = $options;
        $this->rowsProvider = $rowsProvider;
        $this->configProvider = $configProvider;
    }

    /**
     * 收集实际使用的连接名；没有查表来源时保留默认连接。
     *
     * @return array
     */
    public function connections()
    {
        $connections = [];
        foreach (call_user_func($this->rowsProvider) as $row) {
            foreach ($this->tableSources($row) as $source) {
                $connection = isset($source['connection']) ? (string)$source['connection'] : '';
                $connections[$connection] = true;
            }
        }
        if (empty($connections)) {
            $connections[''] = true;
        }
        $names = array_keys($connections);
        sort($names);
        return $names;
    }

    /**
     * 收集允许作为查表选项来源的表名。
     *
     * @param string $connection 连接名；空值表示所有连接。
     * @return array
     */
    public function tableNames($connection = '')
    {
        $tables = [];
        foreach (call_user_func($this->rowsProvider) as $row) {
            foreach ($this->tableSources($row) as $source) {
                $sourceConnection = isset($source['connection']) ? (string)$source['connection'] : '';
                if ((string)$connection !== '' && $sourceConnection !== (string)$connection) {
                    continue;
                }
                $table = DataValue::safeIdentifier(isset($source['table_name']) ? $source['table_name'] : '');
                if ($table !== '') {
                    $tables[$table] = true;
                }
            }
        }
        $names = array_keys($tables);
        sort($names);
        return $names;
    }

    private function tableSources(array $row)
    {
        $config = call_user_func($this->configProvider, $row);
        return $this->options->tableSources(is_array($config) ? $config : []);
    }
}
