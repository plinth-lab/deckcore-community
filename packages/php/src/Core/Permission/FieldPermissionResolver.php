<?php

namespace Plinth\DeckCore\Core\Permission;

/** Resolves wildcard and field-specific rules with explicit deny precedence. */
class FieldPermissionResolver
{
    private $repository;
    private $defaults;

    public function __construct(FieldPermissionRepositoryInterface $repository, array $defaults = [])
    {
        $this->repository = $repository;
        $this->defaults = array_replace([
            'view' => true,
            'edit' => false,
            'export' => false,
        ], $defaults);
    }

    public function resolveField($featureKey, $scopeKey, $fieldKey, array $subject)
    {
        // Default closed for mutating/export operations; a missing rule must not leak sensitive data.
        $decision = [
            'view' => (bool)$this->defaults['view'],
            'edit' => (bool)$this->defaults['edit'],
            'export' => (bool)$this->defaults['export'],
            'mask' => 'none',
            'rules' => [],
        ];
        $explicitlyDenied = [
            'view' => false,
            'edit' => false,
            'export' => false,
        ];

        foreach ($this->repository->listRules($featureKey, $scopeKey, $subject) as $rule) {
            if (!$this->appliesToField($rule, $fieldKey)) {
                continue;
            }
            $operation = isset($rule['operation']) ? (string)$rule['operation'] : '';
            if (!in_array($operation, ['view', 'edit', 'export'], true)) {
                continue;
            }

            $effect = isset($rule['effect']) ? (string)$rule['effect'] : 'allow';
            $decision['rules'][] = [
                'fieldKey' => isset($rule['fieldKey']) ? (string)$rule['fieldKey'] : '*',
                'operation' => $operation,
                'effect' => $effect,
            ];

            if ($effect === 'deny') {
                $decision[$operation] = false;
                $explicitlyDenied[$operation] = true;
                $mask = isset($rule['maskStrategy']) ? (string)$rule['maskStrategy'] : '';
                if ($mask !== '' && $mask !== 'none') {
                    $decision['mask'] = $mask;
                }
                continue;
            }

            if ($effect === 'allow' && !$explicitlyDenied[$operation]) {
                $decision[$operation] = true;
            }
        }

        if ($decision['view'] === false) {
            $decision['edit'] = false;
            $decision['export'] = false;
        }

        return $decision;
    }

    public function resolveFields($featureKey, $scopeKey, array $fieldKeys, array $subject)
    {
        $resolved = [];
        foreach ($fieldKeys as $fieldKey) {
            $fieldKey = (string)$fieldKey;
            $resolved[$scopeKey . '.' . $fieldKey] = $this->resolveField($featureKey, $scopeKey, $fieldKey, $subject);
        }

        return $resolved;
    }

    private function appliesToField(array $rule, $fieldKey)
    {
        $ruleFieldKey = isset($rule['fieldKey']) ? (string)$rule['fieldKey'] : '*';
        return $ruleFieldKey === '*' || $ruleFieldKey === (string)$fieldKey;
    }
}
