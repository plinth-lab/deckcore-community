<?php

namespace Plinth\DeckCore\Core\Migration;

use Plinth\DeckCore\Core\Storage\SqlExecutorInterface;

/**
 * Provisions audit and idempotency tables on one selected write connection.
 */
class ModuleRuntimeSchemaInstaller
{
    private $executor;

    public function __construct(SqlExecutorInterface $executor)
    {
        $this->executor = $executor;
    }

    public function install($driver)
    {
        $statements = ModuleRuntimeSchemaCatalog::statements($driver);
        foreach ($statements as $statement) {
            $this->executor->execute($statement, []);
        }
        return count($statements);
    }
}
