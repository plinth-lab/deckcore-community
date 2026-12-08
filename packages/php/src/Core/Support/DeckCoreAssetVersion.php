<?php

namespace Plinth\DeckCore\Core\Support;

/** Resolves the build version appended to runtime assets for deterministic cache refreshes. */
final class DeckCoreAssetVersion
{
    public static function resolve($assetDirectory)
    {
        $assetDirectory = rtrim((string)$assetDirectory, '/\\');
        $manifestVersion = self::manifestVersion($assetDirectory . '/version.json');
        if ($manifestVersion !== '') {
            return $manifestVersion;
        }

        $latestMtime = 0;
        foreach (['flowdesk.css', 'flowdesk.es.js', 'flowdesk.umd.js'] as $assetFile) {
            $file = $assetDirectory . '/' . $assetFile;
            if (!is_file($file)) {
                continue;
            }
            $mtime = @filemtime($file);
            if ($mtime !== false) {
                $latestMtime = max($latestMtime, (int)$mtime);
            }
        }

        return $latestMtime > 0 ? (string)$latestMtime : '0';
    }

    private static function manifestVersion($manifestFile)
    {
        if (!is_file($manifestFile)) {
            return '';
        }

        $manifest = json_decode((string)@file_get_contents($manifestFile), true);
        if (!is_array($manifest) || !isset($manifest['version']) || !is_string($manifest['version'])) {
            return '';
        }

        $version = trim($manifest['version']);
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $version) === 1 ? $version : '';
    }
}
