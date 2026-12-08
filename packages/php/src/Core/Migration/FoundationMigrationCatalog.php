<?php

namespace Plinth\DeckCore\Core\Migration;

/** Lists the portable foundation-schema migrations bundled with DeckCore. */
class FoundationMigrationCatalog
{
    public static function migrations()
    {
        $directory = dirname(__DIR__, 3) . '/sql/mysql';
        $foundationFile = $directory . '/foundation.sql';
        $fieldConfigFile = $directory . '/field_config_20260802.sql';
        $fieldConfigUpgradeFile = $directory . '/field_config_20261030.sql';
        $fieldConfigMasterSyncFile = $directory . '/field_config_20261101.sql';
        $fieldConfigNormalizationFile = $directory . '/field_config_20261102.sql';
        $fieldConfigLifecycleFile = $directory . '/field_config_20261102_lifecycle.sql';
        $fieldConfigLoginOptionsFile = $directory . '/field_config_20261102_login_options.sql';
        $fieldConfigAppRequiredFile = $directory . '/field_config_20261102_app_required.sql';
        $fieldConfigSectionKeyFile = $directory . '/field_config_20261112_section_key.sql';
        foreach ([$foundationFile, $fieldConfigFile, $fieldConfigUpgradeFile, $fieldConfigMasterSyncFile, $fieldConfigNormalizationFile, $fieldConfigLifecycleFile, $fieldConfigLoginOptionsFile, $fieldConfigAppRequiredFile, $fieldConfigSectionKeyFile] as $file) {
            if (!is_file($file)) {
                throw new \RuntimeException('DeckCore migration SQL is missing: ' . $file);
            }
        }

        return [
            new Migration(
                '202607120001',
                'Install DeckCore foundation schema v1',
                SqlStatementParser::split((string)file_get_contents($foundationFile))
            ),
            new Migration(
                '202607120002',
                'Install DeckCore business module runtime',
                ModuleRuntimeSchemaCatalog::statements('mysql')
            ),
            new Migration(
                '202608020001',
                'Install DeckCore production field metadata schema',
                SqlStatementParser::split((string)file_get_contents($fieldConfigFile))
            ),
            new Migration(
                '202610300001',
                'Upgrade DeckCore field configuration scopes',
                SqlStatementParser::split((string)file_get_contents($fieldConfigUpgradeFile))
            ),
            new Migration(
                '202611010001',
                'Restore current child application field configuration',
                SqlStatementParser::split((string)file_get_contents($fieldConfigMasterSyncFile))
            ),
            new Migration(
                '202611020001',
                'Normalize child application platform field ordering',
                SqlStatementParser::split((string)file_get_contents($fieldConfigNormalizationFile))
            ),
            new Migration(
                '202611020002',
                'Move child application lifecycle options into field metadata',
                SqlStatementParser::split((string)file_get_contents($fieldConfigLifecycleFile))
            ),
            new Migration(
                '202611020003',
                'Move child application login option rules into field metadata',
                SqlStatementParser::split((string)file_get_contents($fieldConfigLoginOptionsFile))
            ),
            new Migration(
                '202611020004',
                'Move child application lifecycle required rules into field metadata',
                SqlStatementParser::split((string)file_get_contents($fieldConfigAppRequiredFile))
            ),
            new Migration(
                '202611120001',
                'Drop obsolete standalone form layout storage',
                ['DROP TABLE IF EXISTS `flowdesk_form_layout`']
            ),
            new Migration(
                '202611120002',
                'Use UTF-8 group keys for field metadata',
                SqlStatementParser::split((string)file_get_contents($fieldConfigSectionKeyFile))
            ),
            new Migration(
                '202611120003',
                'Remove obsolete standalone field metadata tables',
                [
                    'DROP TABLE IF EXISTS `flowdesk_option_relation`',
                    'DROP TABLE IF EXISTS `flowdesk_option_item`',
                    'DROP TABLE IF EXISTS `flowdesk_option_dict`',
                    'DROP TABLE IF EXISTS `flowdesk_field_definition`',
                    'DROP TABLE IF EXISTS `flowdesk_field_group`',
                    'DROP TABLE IF EXISTS `flowdesk_field_scope`',
                ]
            ),
        ];
    }
}
