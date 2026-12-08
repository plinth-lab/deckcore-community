<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * In-memory array-backed session store for stateless runtimes and tests.
 */
class ArraySessionStore implements SessionStoreInterface
{
    /** @var array */
    private $data;
    /** @var int */
    private $regeneratedCount = 0;

    public function __construct(array $initial = [])
    {
        $this->data = $initial;
    }

    public function get($key, $default = null)
    {
        $key = (string)$key;
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function set($key, $value)
    {
        $this->data[(string)$key] = $value;
    }

    public function remove($key)
    {
        unset($this->data[(string)$key]);
    }

    public function regenerateId()
    {
        $this->regeneratedCount++;
    }

    public function all()
    {
        return $this->data;
    }

    public function regeneratedCount()
    {
        return $this->regeneratedCount;
    }
}
