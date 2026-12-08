<?php

namespace Plinth\DeckCore\Core\Preference;

/** 在写入偏好存储前校验账号表格偏好，阻止未知字段和越界显示参数进入持久层。 */
class TablePreferenceService
{
    private $store;

    public function __construct(PreferenceStoreInterface $store)
    {
        $this->store = $store;
    }

    public function get(array $scope)
    {
        return $this->store->get($this->normalizeScope($scope));
    }

    public function save(array $scope, array $payload)
    {
        $scope = $this->normalizeScope($scope);
        $expectedRevision = $this->expectedRevision($payload);
        if ($expectedRevision === null) {
            $expectedRevision = 0;
        }
        $payload = $this->normalizePayload($scope['type'], $payload);
        return $this->store->save($scope, $payload, $expectedRevision);
    }

    public function reset(array $scope)
    {
        $this->store->reset($this->normalizeScope($scope));
    }

    private function normalizeScope(array $scope)
    {
        $normalized = [
            'aucUsername' => isset($scope['aucUsername']) ? trim((string)$scope['aucUsername']) : '',
            'pageKey' => isset($scope['pageKey']) ? trim((string)$scope['pageKey']) : '',
            'tableKey' => isset($scope['tableKey']) ? trim((string)$scope['tableKey']) : 'main',
            'type' => isset($scope['type']) ? trim((string)$scope['type']) : '',
        ];
        foreach (['aucUsername' => 120, 'pageKey' => 160, 'tableKey' => 120] as $field => $maxLength) {
            $value = $normalized[$field];
            if ($value === '' || strlen($value) > $maxLength || preg_match('/^[A-Za-z0-9_.:@-]+$/', $value) !== 1) {
                throw new \InvalidArgumentException('DeckCore preference scope is invalid: ' . $field);
            }
        }
        if (!in_array($normalized['type'], ['table', 'featureDescription', 'personalNote', 'pinnedMenus'], true)) {
            throw new \InvalidArgumentException('DeckCore preference type is not supported.');
        }
        return $normalized;
    }

    private function normalizePayload($type, array $payload)
    {
        unset($payload['_meta']);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || strlen($encoded) > 262144) {
            throw new \InvalidArgumentException('DeckCore preference payload is too large.');
        }
        if ($type === 'pinnedMenus') {
            return $this->normalizePinnedMenus($payload);
        }
        return in_array($type, ['featureDescription', 'personalNote'], true)
            ? $this->normalizeFeatureDescription($payload)
            : $this->normalizeTablePreferences($payload);
    }

    private function normalizePinnedMenus(array $payload)
    {
        $this->assertAllowedKeys($payload, ['pinnedIds']);
        $raw = isset($payload['pinnedIds']) ? $payload['pinnedIds'] : [];
        if (!is_array($raw) || count($raw) > 50) {
            throw new \InvalidArgumentException('DeckCore pinned menus preference is invalid.');
        }
        $normalized = [];
        foreach ($raw as $id) {
            $value = trim((string)$id);
            if ($value === '' || strlen($value) > 160 || preg_match('/^[A-Za-z0-9_.\/:@-]+$/', $value) !== 1) {
                throw new \InvalidArgumentException('DeckCore pinned menu id is invalid.');
            }
            $normalized[$value] = true;
        }
        return [
            'pinnedIds' => array_slice(array_keys($normalized), 0, 30),
        ];
    }

    /** Treat revision as persistence metadata, never as user-controlled preference content. */
    private function expectedRevision(array $payload)
    {
        if (!isset($payload['_meta']) || !is_array($payload['_meta'])
            || !array_key_exists('revision', $payload['_meta'])) {
            return null;
        }
        $revision = $payload['_meta']['revision'];
        if (is_string($revision) && ctype_digit($revision)) {
            $revision = (int)$revision;
        }
        if (!is_int($revision) || $revision < 0) {
            throw new \InvalidArgumentException('DeckCore preference revision is invalid.');
        }
        return $revision;
    }

    private function normalizeFeatureDescription(array $payload)
    {
        $this->assertAllowedKeys($payload, ['html', 'updatedAt', 'updatedBy']);
        if (!isset($payload['html']) || !is_string($payload['html']) || strlen($payload['html']) > 262144) {
            throw new \InvalidArgumentException('DeckCore feature description is invalid.');
        }
        if (isset($payload['updatedAt']) && (!is_string($payload['updatedAt']) || strlen($payload['updatedAt']) > 40)) {
            throw new \InvalidArgumentException('DeckCore feature description timestamp is invalid.');
        }
        if (isset($payload['updatedBy']) && (!is_string($payload['updatedBy']) || strlen($payload['updatedBy']) > 120)) {
            throw new \InvalidArgumentException('DeckCore feature description author is invalid.');
        }
        return $payload;
    }

    private function normalizeTablePreferences(array $payload)
    {
        $this->assertAllowedKeys($payload, ['columns', 'cell', 'search']);
        if (isset($payload['columns'])) {
            if (!is_array($payload['columns'])) {
                throw new \InvalidArgumentException('DeckCore column preferences are invalid.');
            }
            $this->assertAllowedKeys($payload['columns'], ['visibleKeys', 'orderKeys', 'widths', 'freeze']);
            foreach (['visibleKeys', 'orderKeys'] as $field) {
                if (isset($payload['columns'][$field])) {
                    $payload['columns'][$field] = $this->normalizeKeys($payload['columns'][$field]);
                }
            }
            if (isset($payload['columns']['widths'])) {
                if (!is_array($payload['columns']['widths']) || count($payload['columns']['widths']) > 500) {
                    throw new \InvalidArgumentException('DeckCore column widths are invalid.');
                }
                foreach ($payload['columns']['widths'] as $key => $width) {
                    $this->assertPreferenceKey($key);
                    if (!is_numeric($width) || (float)$width < 40 || (float)$width > 2000) {
                        throw new \InvalidArgumentException('DeckCore column width is out of range.');
                    }
                    $payload['columns']['widths'][$key] = (int)$width;
                }
            }
            if (isset($payload['columns']['freeze'])) {
                // Schema 保留桌面业务默认值，用户偏好只记录当前功能页对左右冻结列数的显式覆盖。
                if (!is_array($payload['columns']['freeze'])) {
                    throw new \InvalidArgumentException('DeckCore column freeze preference is invalid.');
                }
                $this->assertAllowedKeys($payload['columns']['freeze'], ['left', 'right']);
                foreach (['left', 'right'] as $side) {
                    if (!array_key_exists($side, $payload['columns']['freeze'])) {
                        continue;
                    }
                    $count = $payload['columns']['freeze'][$side];
                    if (!is_int($count) || $count < 0 || $count > 500) {
                        throw new \InvalidArgumentException('DeckCore column freeze count is out of range.');
                    }
                }
            }
        }
        if (isset($payload['cell'])) {
            if (!is_array($payload['cell'])) {
                throw new \InvalidArgumentException('DeckCore cell preferences are invalid.');
            }
            $this->assertAllowedKeys($payload['cell'], ['copyEnabled']);
            if (isset($payload['cell']['copyEnabled']) && !is_bool($payload['cell']['copyEnabled'])) {
                throw new \InvalidArgumentException('DeckCore cell copy preference is invalid.');
            }
        }
        if (isset($payload['search'])) {
            $payload['search'] = $this->normalizeSearchPreferences($payload['search']);
        }
        return $payload;
    }

    private function normalizeSearchPreferences($search)
    {
        if (!is_array($search)) {
            throw new \InvalidArgumentException('DeckCore search preferences are invalid.');
        }
        $this->assertAllowedKeys($search, ['activePresetKey', 'presets']);
        if (isset($search['activePresetKey'])) {
            $this->assertPreferenceKey($search['activePresetKey']);
        }
        if (isset($search['presets'])) {
            if (!is_array($search['presets']) || count($search['presets']) > 10) {
                throw new \InvalidArgumentException('DeckCore search presets are invalid.');
            }
            foreach ($search['presets'] as $preset) {
                if (!is_array($preset)) {
                    throw new \InvalidArgumentException('DeckCore search preset is invalid.');
                }
                $this->assertAllowedKeys($preset, ['key', 'name', 'filters']);
                $this->assertPreferenceKey(isset($preset['key']) ? $preset['key'] : '');
                if (!isset($preset['name']) || !is_string($preset['name']) || trim($preset['name']) === '' || strlen($preset['name']) > 100) {
                    throw new \InvalidArgumentException('DeckCore search preset name is invalid.');
                }
                if (!isset($preset['filters']) || !is_array($preset['filters'])) {
                    throw new \InvalidArgumentException('DeckCore search preset filters are invalid.');
                }
            }
        }
        return $search;
    }

    private function normalizeKeys($keys)
    {
        if (!is_array($keys) || count($keys) > 500) {
            throw new \InvalidArgumentException('DeckCore preference keys are invalid.');
        }
        $normalized = [];
        foreach ($keys as $key) {
            $this->assertPreferenceKey($key);
            $normalized[(string)$key] = true;
        }
        return array_keys($normalized);
    }

    private function assertPreferenceKey($key)
    {
        $key = (string)$key;
        if ($key === '' || strlen($key) > 160 || preg_match('/^[A-Za-z0-9_.:@-]+$/', $key) !== 1) {
            throw new \InvalidArgumentException('DeckCore preference key is invalid.');
        }
    }

    private function assertAllowedKeys(array $payload, array $allowed)
    {
        if (array_diff(array_keys($payload), $allowed)) {
            throw new \InvalidArgumentException('DeckCore preference payload contains unsupported fields.');
        }
    }
}
