<?php

namespace Plinth\DeckCore\Core\Migration;

/** Splits SQL files while preserving delimiters inside quoted strings and comments. */
class SqlStatementParser
{
    public static function split($sql)
    {
        $sql = preg_replace('/^\s*--.*$/m', '', (string)$sql);
        $statements = [];
        $current = '';
        $quote = null;
        $escaped = false;
        $length = strlen($sql);

        for ($index = 0; $index < $length; $index++) {
            $char = $sql[$index];
            $current .= $char;
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($char === '\\') {
                $escaped = true;
                continue;
            }
            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '\'' || $char === '"') {
                $quote = $char;
                continue;
            }
            if ($char === ';') {
                $statement = trim(substr($current, 0, -1));
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $current = '';
            }
        }

        $tail = trim($current);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }
}
