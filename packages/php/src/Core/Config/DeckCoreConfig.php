<?php

namespace Plinth\DeckCore\Core\Config;

/** Read-only dotted-path configuration wrapper shared by framework services. */
class DeckCoreConfig
{
    private $config = [];

    public static function make(array $config = [])
    {
        return new self($config);
    }

    public function __construct(array $config = [])
    {
        $this->config = array_replace_recursive($this->defaults(), $config);
    }

    public function get($path, $default = null)
    {
        $segments = explode('.', $path);
        $value = $this->config;

        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    public function all()
    {
        return $this->config;
    }

    private function defaults()
    {
        return [
            'features' => [
                'fieldPermissions' => [
                    'enabled' => false,
                    'repository' => null,
                ],
                'dataScope' => [
                    'enabled' => false,
                    'repository' => null,
                ],
                'tablePreferences' => [
                    'enabled' => false,
                    'driver' => 'frontend',
                    'store' => null,
                ],
            ],
        ];
    }
}
