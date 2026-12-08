<?php

namespace Plinth\DeckCore\Core\DataScope;

use Plinth\DeckCore\Core\Support\OptionItems;

/** Static or lazily resolved account catalog supporting account aliases and initial scope defaults. */
class StaticDataScopeAccountProvider implements DataScopeAccountProviderInterface, DataScopeAccountDefaultScopeProviderInterface
{
    /** @var array|null */
    private $options = null;
    /** @var callable|null */
    private $optionsResolver = null;
    /** @var array */
    private $accountMap;
    /** @var array|null */
    private $defaultScopes = null;
    /** @var callable|null */
    private $defaultScopesResolver = null;

    /**
     * @param array|callable $options Normalized options or lazy resolver returning account options.
     * @param array $accountMap
     * @param array|callable $defaultScopes Default scopes or lazy resolver returning default scopes.
     */
    public function __construct($options = [], array $accountMap = [], $defaultScopes = [])
    {
        if (is_callable($options)) {
            $this->optionsResolver = $options;
        } else {
            $this->options = OptionItems::normalize(is_array($options) ? $options : []);
        }
        $this->accountMap = $accountMap;
        if (is_callable($defaultScopes)) {
            $this->defaultScopesResolver = $defaultScopes;
        } else {
            $this->defaultScopes = is_array($defaultScopes) ? $defaultScopes : [];
        }
    }

    public function options(array $params = [])
    {
        return $this->resolveOptions();
    }

    public function permissionAccount($account)
    {
        $account = trim((string)$account);
        if ($account === '') {
            return '';
        }
        return isset($this->accountMap[$account]) ? trim((string)$this->accountMap[$account]) : $account;
    }

    public function assertExists($account)
    {
        $account = trim((string)$account);
        if ($account === '') {
            throw new \InvalidArgumentException('请选择账号');
        }
        $options = $this->resolveOptions();
        if (!$options) {
            return;
        }
        foreach ($options as $option) {
            if (isset($option['value']) && (string)$option['value'] === $account) {
                return;
            }
        }
        throw new \InvalidArgumentException('账号不存在或不可配置权限');
    }

    public function defaultScopeValues($account, array $fieldKeys)
    {
        $account = trim((string)$account);
        $defaultScopes = $this->resolveDefaultScopes();
        $values = isset($defaultScopes[$account]) && is_array($defaultScopes[$account])
            ? $defaultScopes[$account]
            : [];
        $result = [];
        foreach ($fieldKeys as $fieldKey) {
            $fieldKey = (string)$fieldKey;
            if (array_key_exists($fieldKey, $values)) {
                $result[$fieldKey] = $values[$fieldKey];
            }
        }
        return $result;
    }

    /** @return array */
    private function resolveOptions()
    {
        if ($this->options === null) {
            $raw = $this->optionsResolver !== null ? call_user_func($this->optionsResolver) : [];
            $this->options = OptionItems::normalize(is_array($raw) ? $raw : []);
        }
        return $this->options;
    }

    /** @return array */
    private function resolveDefaultScopes()
    {
        if ($this->defaultScopes === null) {
            $raw = $this->defaultScopesResolver !== null ? call_user_func($this->defaultScopesResolver) : [];
            $this->defaultScopes = is_array($raw) ? $raw : [];
        }
        return $this->defaultScopes;
    }
}
