<?php

/**
 * Reusable DeckCore CRUD base controller pairing one resource model with its
 * PageSchema definition and standard HTTP actions.
 *
 * Compatible with PHP 7.2 ~ 8.5.
 */

declare(strict_types=1);

namespace Plinth\DeckCore\Core\Crud;

use Plinth\DeckCore\Core\Database\ConnectionInterface;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;

abstract class BaseCrudController
{
    /** @var string|null Concrete BaseCrudModel subclass name */
    protected $modelClass;

    /** @var BaseCrudModel|null */
    protected $crudModel;

    /**
     * Accept a bound model, a database connection, or null (for schema-only calls).
     *
     * @param BaseCrudModel|ConnectionInterface|null $model
     */
    public function __construct($model = null)
    {
        if ($model instanceof ConnectionInterface) {
            $class = $this->modelClass;
            if (!is_string($class) || $class === '') {
                throw new \LogicException('Controller must declare $modelClass to construct from a connection');
            }
            $model = new $class($model);
        }
        if ($model !== null && !($model instanceof BaseCrudModel)) {
            throw new \InvalidArgumentException('Expected a BaseCrudModel instance or ConnectionInterface');
        }
        $this->crudModel = $model;
    }

    /**
     * Declare the page's filters, columns, forms, actions, and permissions.
     *
     * @return array<string,mixed>
     */
    abstract public function schema();

    /**
     * Return the connected model bound to this controller.
     *
     * @return BaseCrudModel
     */
    public function model()
    {
        if ($this->crudModel === null) {
            throw new \LogicException('A connected model is required for CRUD actions');
        }
        return $this->crudModel;
    }

    /**
     * Execute the page's declared filters via SearchConditionBuilder and return
     * the standard paginated DeckCore list envelope.
     *
     * @param RequestContext $req
     * @return ResponseSpec
     */
    public function listAction(RequestContext $req)
    {
        $schema = $this->schema();
        $result = $this->model()->listRows($schema['filters'] ?? [], $req);
        return $this->model()->listResponse($result['rows'], $result['total'], $result['page'], $result['size']);
    }

    /**
     * Load a single record by the model's configured primary key through its
     * scope-enforced and redacted public projection.
     *
     * @param RequestContext $req
     * @return ResponseSpec
     */
    public function recordAction(RequestContext $req)
    {
        $all = $req->all();
        $pk = $this->model()->primaryKey();
        $id = array_key_exists($pk, $all) ? $all[$pk] : ($all['id'] ?? null);
        if ($id === null || $id === '' || (is_numeric($id) && (int)$id <= 0 && (string)$id === '0')) {
            return $this->model()->errorResponse('记录不存在', 404);
        }
        $row = $this->model()->findPublicById($id, $all);
        if ($row === null) {
            return $this->model()->errorResponse('记录不存在', 404);
        }
        return ResponseSpec::json(['ret' => 1, 'msg' => 'ok', 'content' => ['row' => $row]]);
    }

    /**
     * Save a record through the model's validation and transaction lifecycle.
     *
     * @param RequestContext $req
     * @param string $actor
     * @return ResponseSpec
     */
    public function saveAction(RequestContext $req, $actor = 'admin')
    {
        return $this->model()->saveRecord($req, $actor);
    }

    /**
     * Delete a record through the model's integrity guard and audit lifecycle.
     *
     * @param RequestContext $req
     * @param string $actor
     * @return ResponseSpec
     */
    public function deleteAction(RequestContext $req, $actor = 'admin')
    {
        return $this->model()->deleteRecord($req, $actor);
    }
}
