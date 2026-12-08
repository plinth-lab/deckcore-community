<?php

namespace Plinth\DeckCore\Core\Storage;

use Plinth\DeckCore\Core\Event\EventDispatcher;
use Plinth\DeckCore\Core\Event\SchemaUpdatedEvent;
use Plinth\DeckCore\Core\Response\ResponseEnvelope;
use Plinth\DeckCore\Core\Validation\SchemaValidator;

/** Validates and manages stored custom schemas; generated business schemas are not overwritten here. */
class SchemaEndpoint
{
    private $schemaRepo;
    private $schemaValidator;
    private $eventDispatcher;

    public function __construct(
        SchemaRepositoryInterface $schemaRepo,
        SchemaValidator $schemaValidator,
        EventDispatcher $eventDispatcher
    ) {
        $this->schemaRepo = $schemaRepo;
        $this->schemaValidator = $schemaValidator;
        $this->eventDispatcher = $eventDispatcher;
    }

    /** Validate and persist one custom schema owned by the requesting module. */
    public function save(array $request)
    {
        $configKey = isset($request['config_key']) ? (string)$request['config_key'] : '';
        $schema = isset($request['schema']) && is_array($request['schema']) ? $request['schema'] : [];

        if (empty($configKey)) {
            return ResponseEnvelope::error('缺少 config_key 参数')->toArray();
        }

        $validationResult = $this->schemaValidator->validate($schema);
        if (!$validationResult->isValid()) {
            return ResponseEnvelope::error('Schema 配置验证失败', [
                'errorType' => 'validation_error',
                'errors' => $validationResult->getErrors(),
            ])->toArray();
        }

        try {
            $oldSchema = $this->schemaRepo->findByKey($configKey);
            $this->schemaRepo->save($configKey, $schema);

            $featureKey = isset($schema['feature_key']) ? $schema['feature_key'] : $configKey;
            $this->eventDispatcher->dispatch(
                new SchemaUpdatedEvent($featureKey, $configKey, $oldSchema, $schema)
            );

            return ResponseEnvelope::success([
                'config_key' => $configKey,
                'saved' => true,
            ])->toArray();
        } catch (\Exception $e) {
            return ResponseEnvelope::error('保存失败: ' . $e->getMessage(), [
                'errorType' => 'internal_error',
            ])->toArray();
        }
    }

    /** Validate a schema without changing stored state. */
    public function validate(array $request)
    {
        $schema = isset($request['schema']) && is_array($request['schema']) ? $request['schema'] : [];

        if (empty($schema)) {
            return ResponseEnvelope::error('缺少 schema 参数')->toArray();
        }

        $validationResult = $this->schemaValidator->validate($schema);
        return ResponseEnvelope::success($validationResult->toArray())->toArray();
    }

    /** Load one stored schema by stable key. */
    public function get(array $request)
    {
        $configKey = isset($request['config_key']) ? (string)$request['config_key'] : '';

        if (empty($configKey)) {
            return ResponseEnvelope::error('缺少 config_key 参数')->toArray();
        }

        $schema = $this->schemaRepo->findByKey($configKey);
        if (empty($schema)) {
            return ResponseEnvelope::error('配置不存在', [
                'errorType' => 'not_found',
            ])->toArray();
        }

        return ResponseEnvelope::success($schema)->toArray();
    }

    /** Delete one stored custom schema after key validation. */
    public function delete(array $request)
    {
        $configKey = isset($request['config_key']) ? (string)$request['config_key'] : '';

        if (empty($configKey)) {
            return ResponseEnvelope::error('缺少 config_key 参数')->toArray();
        }

        try {
            $this->schemaRepo->delete($configKey);
            return ResponseEnvelope::success([
                'config_key' => $configKey,
                'deleted' => true,
            ])->toArray();
        } catch (\Exception $e) {
            return ResponseEnvelope::error('删除失败: ' . $e->getMessage())->toArray();
        }
    }

    /** List stored schemas within the requested owner-module scope. */
    public function listSchemas(array $request)
    {
        $ownerModule = isset($request['owner_module']) ? (string)$request['owner_module'] : '';
        $page = isset($request['page']) ? (int)$request['page'] : 1;
        $pageSize = isset($request['page_size']) ? (int)$request['page_size'] : 50;

        try {
            $result = $this->schemaRepo->list($ownerModule, $page, $pageSize);
            return ResponseEnvelope::success($result)->toArray();
        } catch (\Exception $e) {
            return ResponseEnvelope::error('查询失败: ' . $e->getMessage())->toArray();
        }
    }
}
