<?php

namespace Plinth\DeckCore\Core\Support;

/** Sanitizes business rich text before persistence; frontend cleanup is not trusted. */
class HtmlSanitizer
{
    private static $allowedTags = [
        'p' => true,
        'br' => true,
        'strong' => true,
        'b' => true,
        'em' => true,
        'i' => true,
        'u' => true,
        's' => true,
        'ul' => true,
        'ol' => true,
        'li' => true,
        'blockquote' => true,
        'pre' => true,
        'code' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'a' => true,
        'span' => true,
    ];

    private static $dropTags = [
        'script' => true,
        'style' => true,
        'iframe' => true,
        'object' => true,
        'embed' => true,
        'svg' => true,
        'math' => true,
        'form' => true,
        'input' => true,
        'button' => true,
    ];

    public static function sanitize($html)
    {
        $html = trim((string)$html);
        if ($html === '') {
            return '';
        }
        if (!class_exists('DOMDocument')) {
            return self::fallback($html);
        }

        $document = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="flowdesk-rich-text-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return self::fallback($html);
        }

        $root = $document->getElementById('flowdesk-rich-text-root');
        if (!$root) {
            return self::fallback($html);
        }
        self::cleanChildren($root);

        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }
        return trim($result);
    }

    private static function cleanChildren(\DOMNode $parent)
    {
        $child = $parent->firstChild;
        while ($child) {
            $next = $child->nextSibling;
            if ($child instanceof \DOMComment) {
                $parent->removeChild($child);
                $child = $next;
                continue;
            }
            if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);
                if (isset(self::$dropTags[$tag])) {
                    $parent->removeChild($child);
                    $child = $next;
                    continue;
                }
                if (!isset(self::$allowedTags[$tag])) {
                    self::cleanChildren($child);
                    while ($child->firstChild) {
                        $parent->insertBefore($child->firstChild, $child);
                    }
                    $parent->removeChild($child);
                    $child = $next;
                    continue;
                }
                self::cleanAttributes($child, $tag);
                self::cleanChildren($child);
            }
            $child = $next;
        }
    }

    private static function cleanAttributes(\DOMElement $element, $tag)
    {
        $names = [];
        foreach ($element->attributes as $attribute) {
            $names[] = $attribute->name;
        }
        foreach ($names as $name) {
            $value = $element->getAttribute($name);
            if ($tag === 'a' && $name === 'href' && self::safeHref($value)) {
                continue;
            }
            if ($tag === 'a' && $name === 'title') {
                continue;
            }
            if ($name === 'class' && self::safeQuillClasses($value)) {
                continue;
            }
            $element->removeAttribute($name);
        }
        if ($tag === 'a' && $element->hasAttribute('href')) {
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private static function safeHref($href)
    {
        $href = trim(html_entity_decode((string)$href, ENT_QUOTES, 'UTF-8'));
        if ($href === '') {
            return false;
        }
        if ($href[0] === '#' || $href[0] === '/') {
            return true;
        }
        return preg_match('/^(https?:|mailto:)/i', $href) === 1;
    }

    private static function safeQuillClasses($classes)
    {
        $classes = preg_split('/\s+/', trim((string)$classes));
        if (!$classes) {
            return false;
        }
        foreach ($classes as $class) {
            if (preg_match('/^ql-(align|direction|indent|font|size)-[a-z0-9_-]+$/i', $class) !== 1) {
                return false;
            }
        }
        return true;
    }

    private static function fallback($html)
    {
        $html = preg_replace('/<(script|style|iframe|object|embed|svg|math|form|input|button)\b[^>]*>.*?<\/\1\s*>/is', '', (string)$html);
        $html = strip_tags($html, '<p><br><strong><b><em><i><u><s><ul><ol><li><blockquote><pre><code><h1><h2><h3><a><span>');
        $html = preg_replace('/\s+(on[a-z0-9_-]+|style|target|srcdoc|rel)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = preg_replace_callback('/\s+href\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', function ($matches) {
            $href = '';
            foreach ([1, 2, 3] as $index) {
                if (isset($matches[$index]) && $matches[$index] !== '') {
                    $href = html_entity_decode($matches[$index], ENT_QUOTES, 'UTF-8');
                    break;
                }
            }
            if (!self::safeHref($href)) {
                return '';
            }
            return ' href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"';
        }, $html);
        $html = preg_replace_callback('/<a\b([^>]*)>/i', function ($matches) {
            $attributes = isset($matches[1]) ? $matches[1] : '';
            if (stripos($attributes, 'href=') === false) {
                return '<a' . $attributes . '>';
            }
            return '<a' . $attributes . ' rel="noopener noreferrer">';
        }, $html);
        return trim($html);
    }
}
