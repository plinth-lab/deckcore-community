<?php

namespace Plinth\DeckCore\Core\Response;

/** Safely JSON-encodes server data for embedding inside an HTML script context. */
class ScriptJson
{
    public static function encode($value)
    {
        $json = json_encode(
            $value,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT
        );
        if ($json === false) {
            throw new \RuntimeException('DeckCore bootstrap JSON encoding failed: ' . json_last_error_msg());
        }
        return $json;
    }
}
