<?php

namespace Plinth\DeckCore\Core\Migration;

use Plinth\DeckCore\Core\Storage\SqlExecutorInterface;

/** Reconciles compatible foundation columns/indexes without deleting host data. */
class FoundationSchemaReconciler
{
    private $executor;

    public function __construct(SqlExecutorInterface $executor)
    {
        $this->executor = $executor;
    }

    public function reconcile()
    {
        $table = 'flowdesk_data_scope_rule';
        if (!$this->tableExists($table)) {
            return 0;
        }

        $changes = 0;
        $columns = $this->columns($table);
        $definitions = [
            'feature_key' => "varchar(160) NOT NULL DEFAULT '' COMMENT '功能键；字段级规则必须按功能隔离' AFTER `id`",
            'dimension_key' => "varchar(120) NOT NULL DEFAULT '' COMMENT '数据范围维度键' AFTER `feature_key`",
            'value_mode' => "varchar(24) NOT NULL DEFAULT 'explicit' COMMENT 'explicit、all' AFTER `field_key`",
            'allow_values_json' => "mediumtext COMMENT '显式允许值' AFTER `values_json`",
            'deny_values_json' => "mediumtext COMMENT '显式拒绝值' AFTER `allow_values_json`",
            'effect' => "varchar(16) NOT NULL DEFAULT 'allow' AFTER `deny_values_json`",
            'priority' => "int NOT NULL DEFAULT 0 AFTER `effect`",
        ];
        foreach ($definitions as $column => $definition) {
            if (isset($columns[$column])) {
                continue;
            }
            $this->executor->execute(
                'ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition,
                []
            );
            $changes++;
        }

        $unmappedRules = $this->unmappedFeatureRuleCount($table);
        if ($unmappedRules > 0) {
            throw new \RuntimeException(
                '检测到 ' . $unmappedRules . ' 条旧数据权限规则的 feature_key 为空。'
                . '框架不能猜测其业务归属，请先按实际功能显式更新 feature_key，确认映射后重新执行安装/升级。'
            );
        }

        $expectedIndex = ['feature_key', 'dimension_key', 'field_key', 'subject_type', 'subject_key'];
        $currentIndex = $this->indexColumns($table, 'uk_data_scope_rule');
        if ($currentIndex !== $expectedIndex) {
            if ($currentIndex) {
                $this->executor->execute('ALTER TABLE `' . $table . '` DROP INDEX `uk_data_scope_rule`', []);
                $changes++;
            }
            $this->executor->execute(
                'ALTER TABLE `' . $table . '` ADD UNIQUE KEY `uk_data_scope_rule`'
                . ' (`feature_key`, `dimension_key`, `field_key`, `subject_type`, `subject_key`)',
                []
            );
            $changes++;
        }

        return $changes;
    }

    private function unmappedFeatureRuleCount($table)
    {
        $row = $this->executor->fetchOne(
            'SELECT COUNT(*) AS `row_count` FROM `' . $table . '` WHERE `feature_key` = \'\' OR `feature_key` IS NULL',
            []
        );
        if (is_array($row)) {
            if (isset($row['row_count'])) {
                return (int)$row['row_count'];
            }
            if (isset($row['ROW_COUNT'])) {
                return (int)$row['ROW_COUNT'];
            }
        }
        return is_numeric($row) ? (int)$row : 0;
    }

    private function tableExists($table)
    {
        return (bool)$this->executor->fetchAll("SHOW TABLES LIKE '" . $table . "'", []);
    }

    private function columns($table)
    {
        $columns = [];
        foreach ($this->executor->fetchAll('SHOW COLUMNS FROM `' . $table . '`', []) as $row) {
            $field = isset($row['Field']) ? $row['Field'] : (isset($row['field']) ? $row['field'] : '');
            if ($field !== '') {
                $columns[(string)$field] = true;
            }
        }
        return $columns;
    }

    private function indexColumns($table, $indexName)
    {
        $columns = [];
        foreach ($this->executor->fetchAll('SHOW INDEX FROM `' . $table . '`', []) as $row) {
            $name = isset($row['Key_name']) ? $row['Key_name'] : (isset($row['key_name']) ? $row['key_name'] : '');
            if ($name !== $indexName) {
                continue;
            }
            $position = isset($row['Seq_in_index']) ? (int)$row['Seq_in_index'] : (isset($row['seq_in_index']) ? (int)$row['seq_in_index'] : 0);
            $column = isset($row['Column_name']) ? $row['Column_name'] : (isset($row['column_name']) ? $row['column_name'] : '');
            if ($position > 0 && $column !== '') {
                $columns[$position] = (string)$column;
            }
        }
        ksort($columns);
        return array_values($columns);
    }
}
