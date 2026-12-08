<?php

namespace Plinth\DeckCore\Core\Preference;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Response\ResponseEnvelope;

/** Framework-neutral preference endpoint logic with subject and table-scope validation. */
class PreferenceEndpoint
{
    const SHARED_FEATURE_DOC_OWNER = '__flowdesk_shared__';

    private static $instance;

    public static function instance()
    {
        if (!self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /** Load preferences for the authenticated account or shared feature doc scope. */
    public function load($aucUsername, array $request, $isAdmin = false)
    {
        if (!$this->enabled()) {
            return $this->featureDisabled();
        }

        $scope = $this->scope($aucUsername, $request);
        $canEdit = $scope['type'] === 'featureDescription' ? (bool)$isAdmin : true;
        try {
            $preference = DeckCore::get()->tablePreferences()->get($scope);
        } catch (\Throwable $exception) {
            return ResponseEnvelope::success([
                'preference' => [],
                'scope' => $scope,
                'canEdit' => $canEdit,
                'degraded' => true,
                'errorType' => 'storage_error',
            ], '表格偏好存储不可用，已使用默认设置')->toArray();
        }

        return ResponseEnvelope::success([
            'preference' => $preference,
            'scope' => $scope,
            'canEdit' => $canEdit,
        ])->toArray();
    }

    /** Validate and save preferences without allowing unauthorized writes to shared docs. */
    public function save($aucUsername, array $request, $isAdmin = false)
    {
        if (!$this->enabled()) {
            return $this->featureDisabled();
        }

        $scope = $this->scope($aucUsername, $request);
        if ($scope['type'] === 'featureDescription' && !$isAdmin) {
            return ResponseEnvelope::failure(
                'FORBIDDEN',
                '仅管理员可编辑通用说明',
                ['canEdit' => false],
                false
            )->toArray();
        }
        $payload = isset($request['payload']) && is_array($request['payload']) ? $request['payload'] : [];
        if ($scope['type'] === 'featureDescription' && (string)$aucUsername !== '') {
            $payload['updatedBy'] = (string)$aucUsername;
        }
        try {
            $preference = DeckCore::get()->tablePreferences()->save($scope, $payload);
        } catch (PreferenceRevisionConflictException $exception) {
            return ResponseEnvelope::failure(
                'PREFERENCE_REVISION_CONFLICT',
                '文档已在其他页面更新，请刷新后重试',
                [],
                true
            )->toArray();
        } catch (\Throwable $exception) {
            return $this->storageError('表格偏好保存失败');
        }

        return ResponseEnvelope::success([
            'scope' => $scope,
            'preference' => is_array($preference) ? $preference : $payload,
            'canEdit' => true,
        ])->toArray();
    }

    /** Reset only the authenticated account's selected table preference. */
    public function reset($aucUsername, array $request)
    {
        if (!$this->enabled()) {
            return $this->featureDisabled();
        }

        $scope = $this->scope($aucUsername, $request);
        try {
            DeckCore::get()->tablePreferences()->reset($scope);
        } catch (\Throwable $exception) {
            return $this->storageError('表格偏好重置失败');
        }

        return ResponseEnvelope::success([
            'scope' => $scope,
        ])->toArray();
    }

    private function enabled()
    {
        return DeckCore::get()->featureGate()->isEnabled('backendTablePreferences');
    }

    private function featureDisabled()
    {
        return ResponseEnvelope::error('表格偏好后端缓存未启用', [
            'errorType' => 'feature_disabled',
        ])->toArray();
    }

    private function storageError($message)
    {
        return ResponseEnvelope::error($message, [
            'errorType' => 'storage_error',
        ])->toArray();
    }

    private function scope($aucUsername, array $request)
    {
        $type = isset($request['type']) ? (string)$request['type'] : '';
        $owner = $type === 'featureDescription' ? self::SHARED_FEATURE_DOC_OWNER : (string)$aucUsername;
        return [
            'aucUsername' => $owner,
            'pageKey' => isset($request['pageKey']) ? (string)$request['pageKey'] : '',
            'tableKey' => isset($request['tableKey']) ? (string)$request['tableKey'] : 'main',
            'type' => $type,
        ];
    }
}
