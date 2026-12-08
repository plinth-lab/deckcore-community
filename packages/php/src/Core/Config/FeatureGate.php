<?php

namespace Plinth\DeckCore\Core\Config;

use Plinth\DeckCore\Core\Preference\PreferenceStoreInterface;
use Plinth\DeckCore\Core\Permission\FieldPermissionRepositoryInterface;
use Plinth\DeckCore\Core\DataScope\DataScopeRepositoryInterface;

/** Evaluates explicit feature flags; an absent flag is never treated as implicitly enabled. */
class FeatureGate
{
    private $config;

    public function __construct(DeckCoreConfig $config)
    {
        $this->config = $config;
    }

    public function isEnabled($feature)
    {
        if ($feature === 'backendTablePreferences') {
            return $this->tablePreferencesEnabled()
                && $this->config->get('features.tablePreferences.driver') === 'backend'
                && $this->config->get('features.tablePreferences.store') instanceof PreferenceStoreInterface;
        }

        if ($feature === 'tablePreferences') {
            return $this->tablePreferencesEnabled();
        }

        if ($feature === 'fieldPermissions') {
            return (bool)$this->config->get('features.fieldPermissions.enabled', false)
                && $this->config->get('features.fieldPermissions.repository') instanceof FieldPermissionRepositoryInterface;
        }

        if ($feature === 'dataScope') {
            return (bool)$this->config->get('features.dataScope.enabled', false)
                && $this->config->get('features.dataScope.repository') instanceof DataScopeRepositoryInterface;
        }

        return (bool)$this->config->get('features.' . $feature . '.enabled', false);
    }

    private function tablePreferencesEnabled()
    {
        if (!$this->config->get('features.tablePreferences.enabled', false)) {
            return false;
        }

        $driver = $this->config->get('features.tablePreferences.driver', 'frontend');
        if ($driver === 'frontend') {
            return true;
        }

        if ($driver === 'backend') {
            return $this->config->get('features.tablePreferences.store') instanceof PreferenceStoreInterface;
        }

        return false;
    }
}
