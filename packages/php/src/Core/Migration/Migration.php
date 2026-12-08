<?php

namespace Plinth\DeckCore\Core\Migration;

/** Immutable migration unit with a checksum used to detect changed applied SQL. */
class Migration
{
    private $id;
    private $description;
    private $statements;

    public function __construct($id, $description, array $statements)
    {
        $id = (string)$id;
        if (!preg_match('/^[0-9]{12,20}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid DeckCore migration id: ' . $id);
        }
        $normalized = [];
        foreach ($statements as $statement) {
            $statement = trim((string)$statement);
            if ($statement !== '') {
                $normalized[] = $statement;
            }
        }
        if (!$normalized) {
            throw new \InvalidArgumentException('DeckCore migration has no statements: ' . $id);
        }

        $this->id = $id;
        $this->description = trim((string)$description);
        $this->statements = $normalized;
    }

    public function id()
    {
        return $this->id;
    }

    public function description()
    {
        return $this->description;
    }

    public function statements()
    {
        return $this->statements;
    }

    public function checksum()
    {
        return hash('sha256', implode(";\n", $this->statements));
    }
}
