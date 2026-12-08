<?php

namespace Plinth\DeckCore\Core\Routing;

/**
 * Resolves an old GET menu entry to its migrated DeckCore page.
 *
 * Hosts decide how the new-admin preference is stored and how to return the
 * redirect response. The resolver never handles POST or unregistered paths.
 */
class LegacyEntryRedirector
{
    const COOKIE_NAME = 'flowdesk_new_admin';

    private $entryMap;

    /**
     * @param array $entryMap Old absolute page path keyed to DeckCore page path.
     */
    public function __construct(array $entryMap)
    {
        $this->entryMap = $entryMap;
    }

    /**
     * Return a DeckCore page target, or an empty string when the old request
     * must continue through its original TP5 Controller.
     *
     * @param string $requestUri Current request URI, optionally with query.
     * @param string $method HTTP request method.
     * @param bool $enabled Whether this browser selected the new admin.
     * @return string
     */
    public function targetFor($requestUri, $method, $enabled)
    {
        if (!$enabled || strtoupper((string)$method) !== 'GET') {
            return '';
        }

        $path = self::normalizePath($requestUri);
        if ($path === '') {
            return '';
        }

        $target = isset($this->entryMap[$path]) ? (string)$this->entryMap[$path] : '';
        return $target !== $path ? $target : '';
    }

    /** Normalize an absolute route or URI for entry ownership comparisons. */
    public static function normalizePath($path)
    {
        $path = parse_url((string)$path, PHP_URL_PATH);
        if (!is_string($path) || trim($path, '/') === '') {
            return '';
        }

        $path = '/' . trim($path, '/');
        if ($path === '/index.php') {
            return '';
        }
        if (strpos($path, '/index.php/') === 0) {
            $path = substr($path, strlen('/index.php'));
        }
        return $path;
    }
}
