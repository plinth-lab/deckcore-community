<?php

namespace Plinth\DeckCore\Core\Support;

/** Reads the production asset manifest and rejects paths outside the DeckCore public bundle. */
class DeckCoreAssetManifest
{
    public static function load($assetDirectory)
    {
        $assetDirectory = rtrim((string)$assetDirectory, DIRECTORY_SEPARATOR);
        $file = $assetDirectory . DIRECTORY_SEPARATOR . 'assets-manifest.json';
        if (!is_file($file)) {
            throw new \RuntimeException('DeckCore asset manifest is missing: assets-manifest.json');
        }
        $manifest = json_decode((string)file_get_contents($file), true);
        if (!is_array($manifest) || json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException('DeckCore asset manifest is invalid JSON');
        }
        self::validateContract($manifest);

        foreach (self::assetDescriptors($manifest) as $descriptor) {
            $path = $descriptor['file'];
            if (!self::isSafeRelativePath($path)) {
                throw new \RuntimeException('DeckCore asset manifest contains unsafe path: ' . $path);
            }
            $assetFile = $assetDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (!is_file($assetFile)) {
                throw new \RuntimeException('DeckCore asset manifest file is missing: ' . $path);
            }
            if (filesize($assetFile) !== $descriptor['size'] || hash_file('sha256', $assetFile) !== $descriptor['sha256']) {
                throw new \RuntimeException('DeckCore asset integrity check failed: ' . $path);
            }
        }

        return $manifest;
    }

    private static function validateContract(array $manifest)
    {
        if (!isset($manifest['contractVersion']) || (int)$manifest['contractVersion'] !== 1) {
            throw new \RuntimeException('Unsupported DeckCore asset contract version');
        }
        if (!isset($manifest['schemaVersion']) || $manifest['schemaVersion'] !== 'flowdesk.page.v1') {
            throw new \RuntimeException('Unsupported DeckCore schema version in asset manifest');
        }
        if (!isset($manifest['entry']) || !is_array($manifest['entry'])) {
            throw new \RuntimeException('DeckCore asset manifest entry is required');
        }
        if (isset($manifest['moduleEntry']) && !is_array($manifest['moduleEntry'])) {
            throw new \RuntimeException('DeckCore asset manifest module entry must be an asset descriptor');
        }
        foreach (['styles', 'vendors', 'pages'] as $key) {
            if (!isset($manifest[$key]) || !is_array($manifest[$key])) {
                throw new \RuntimeException('DeckCore asset manifest field must be an array: ' . $key);
            }
        }
    }

    private static function assetDescriptors(array $manifest)
    {
        $descriptors = [self::normalizeDescriptor($manifest['entry'])];
        if (isset($manifest['moduleEntry'])) {
            $descriptors[] = self::normalizeDescriptor($manifest['moduleEntry']);
        }
        foreach (['styles', 'vendors', 'chunks'] as $key) {
            if (!isset($manifest[$key])) {
                continue;
            }
            foreach ($manifest[$key] as $descriptor) {
                $descriptors[] = self::normalizeDescriptor($descriptor);
            }
        }
        foreach ($manifest['pages'] as $descriptor) {
            $descriptors[] = self::normalizeDescriptor($descriptor);
        }

        $unique = [];
        foreach ($descriptors as $descriptor) {
            $unique[$descriptor['file']] = $descriptor;
        }
        return array_values($unique);
    }

    private static function normalizeDescriptor($descriptor)
    {
        if (!is_array($descriptor)
            || !isset($descriptor['file'], $descriptor['size'], $descriptor['sha256'])
            || !is_string($descriptor['file'])
            || $descriptor['file'] === ''
            || !is_numeric($descriptor['size'])
            || (int)$descriptor['size'] < 0
            || !is_string($descriptor['sha256'])
            || preg_match('/^[a-f0-9]{64}$/D', $descriptor['sha256']) !== 1
        ) {
            throw new \RuntimeException('DeckCore asset manifest contains an invalid asset descriptor');
        }

        return [
            'file' => $descriptor['file'],
            'size' => (int)$descriptor['size'],
            'sha256' => $descriptor['sha256'],
        ];
    }

    private static function isSafeRelativePath($path)
    {
        return preg_match('#^(?!/)(?!.*(?:^|/)\.\.(?:/|$))[A-Za-z0-9._/-]+$#D', (string)$path) === 1;
    }
}
