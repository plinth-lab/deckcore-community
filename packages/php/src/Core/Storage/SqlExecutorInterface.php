<?php

namespace Plinth\DeckCore\Core\Storage;

/** Minimal parameterized SQL boundary used by Core without depending on a host ORM. */
interface SqlExecutorInterface
{
    public function fetchOne($sql, array $bindings);

    public function fetchAll($sql, array $bindings);

    public function execute($sql, array $bindings);
}
