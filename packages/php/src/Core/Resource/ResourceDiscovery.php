<?php

namespace Plinth\DeckCore\Core\Resource;

/**
 * Discovers resource Controllers from a host application directory.
 *
 * The application owns schema and business actions; the host only supplies a
 * directory and base Controller contract. This keeps resource registration
 * out of hand-maintained module lists while still allowing migration tests to
 * call the compatibility Registry API. An internal variant may declare
 * `public static function discoverResource() { return false; }` to opt out;
 * the opt-out applies only to that class, not to its concrete subclasses.
 */
class ResourceDiscovery
{
    /**
     * @param string $directory Controller directory.
     * @param string $namespace Controller namespace prefix.
     * @param string $baseClass Required base class.
     * @return string[] Concrete resource Controller class names.
     */
    public static function controllers($directory, $namespace, $baseClass)
    {
        $directory = rtrim((string)$directory, '/\\');
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files, SORT_STRING);

        $classes = [];
        foreach ($files as $file) {
            foreach (self::classesInFile($file, $directory, $namespace) as $class) {
                if (!class_exists($class) || $class === $baseClass) {
                    continue;
                }
                $reflection = new \ReflectionClass($class);
                if ($reflection->isAbstract() || !$reflection->isSubclassOf($baseClass)) {
                    continue;
                }
                if (!self::declaresResourceDefinition($reflection) || self::excluded($reflection)) {
                    continue;
                }
                $classes[$class] = true;
            }
        }

        return array_keys($classes);
    }

    /**
     * Compile discovered Controllers into validated resource definitions.
     *
     * The application host should only describe where its resources live. The
     * discovery layer owns invocation and return-type validation so each host
     * does not grow a second, slightly different Registry implementation.
     *
     * @param string $directory Controller directory.
     * @param string $namespace Controller namespace prefix.
     * @param string $baseClass Required base Controller.
     * @return ResourceDefinition[]
     */
    public static function definitions($directory, $namespace, $baseClass)
    {
        $definitions = [];
        foreach (self::controllers($directory, $namespace, $baseClass) as $controller) {
            $definition = call_user_func([$controller, 'resourceDefinition']);
            if (!$definition instanceof ResourceDefinition) {
                throw new \InvalidArgumentException(
                    'DeckCore resource Controller must return ResourceDefinition: ' . $controller
                );
            }
            $definitions[] = $definition;
        }
        return $definitions;
    }

    private static function declaresResourceDefinition(\ReflectionClass $reflection)
    {
        if (!$reflection->hasMethod('resourceDefinition')) {
            return false;
        }
        return $reflection->getMethod('resourceDefinition')->getDeclaringClass()->getName() === $reflection->getName();
    }

    private static function excluded(\ReflectionClass $reflection)
    {
        if (!$reflection->hasMethod('discoverResource')) {
            return false;
        }
        $method = $reflection->getMethod('discoverResource');
        if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
            return false;
        }
        if (!$method->isPublic() || !$method->isStatic() || $method->getNumberOfRequiredParameters() !== 0) {
            throw new \InvalidArgumentException('discoverResource must be public static and accept no required arguments: ' . $reflection->getName());
        }
        return $method->invoke(null) === false;
    }

    private static function classesInFile($file, $directory, $namespace)
    {
        $source = file_get_contents($file);
        if ($source === false) {
            return [];
        }
        $tokens = token_get_all($source);
        $fileNamespace = trim((string)$namespace, '\\');
        $hasNamespace = false;
        $classes = [];
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            if (!is_array($tokens[$index]) || $tokens[$index][0] !== T_NAMESPACE) {
                continue;
            }
            $name = self::namespaceFromTokens($tokens, $index + 1);
            if ($name !== '') {
                $fileNamespace = $name;
                $hasNamespace = true;
            }
            break;
        }

        $relative = substr($file, strlen($directory) + 1);
        $relativeNamespace = str_replace(['/', '\\'], '\\', dirname($relative));
        if (!$hasNamespace && $relativeNamespace !== '.' && $relativeNamespace !== '') {
            $fileNamespace = trim($fileNamespace . '\\' . $relativeNamespace, '\\');
        }

        for ($index = 0; $index < $count; $index++) {
            if (!is_array($tokens[$index]) || $tokens[$index][0] !== T_CLASS) {
                continue;
            }
            for ($cursor = $index + 1; $cursor < $count; $cursor++) {
                $token = $tokens[$cursor];
                if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                // ::class and anonymous classes have no declared name here.
                if (is_array($token) && $token[0] === T_STRING) {
                    $classes[] = trim($fileNamespace . '\\' . $token[1], '\\');
                }
                break;
            }
        }
        return $classes;
    }

    /** PHP 7 splits qualified names into separate tokens; PHP 8 can combine them. */
    private static function namespaceFromTokens(array $tokens, $start)
    {
        $name = '';
        for ($cursor = $start, $count = count($tokens); $cursor < $count; $cursor++) {
            $token = $tokens[$cursor];
            if (is_array($token) && (in_array($token[0], self::nameTokenTypes(), true) || $token[0] === T_NS_SEPARATOR)) {
                $name .= $token[1];
            } elseif ($token === '\\') {
                $name .= $token;
            } elseif (!is_array($token) || $token[0] !== T_WHITESPACE) {
                break;
            }
        }
        return trim($name, '\\');
    }

    private static function nameTokenTypes()
    {
        $types = [T_STRING];
        foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED'] as $name) {
            if (defined($name)) {
                $types[] = constant($name);
            }
        }
        return $types;
    }
}
