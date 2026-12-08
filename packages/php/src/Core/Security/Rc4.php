<?php

namespace Plinth\DeckCore\Core\Security;

/** Legacy RC4 compatibility helper; it must not be used for new credential protection. */
class Rc4
{
    public static function makeKey($key)
    {
        $key = (string)$key;
        $keyLength = strlen($key);
        if ($keyLength < 1 || $keyLength > 256) {
            throw new \InvalidArgumentException('key length must >= 1 and <= 256');
        }

        $state = [];
        $keyBytes = [];
        for ($index = 0; $index < 256; $index++) {
            $state[$index] = $index;
            $keyBytes[$index] = ord($key[$index % $keyLength]);
        }
        for ($index = 0, $swapIndex = 0; $index < 256; $index++) {
            $swapIndex = ($swapIndex + $state[$index] + $keyBytes[$index]) & 0xff;
            $temporary = $state[$swapIndex];
            $state[$swapIndex] = $state[$index];
            $state[$index] = $temporary;
        }
        return $state;
    }

    public static function encrypt($data, array $state)
    {
        $data = (string)$data;
        $encrypted = [];
        $x = 0;
        $y = 0;
        for ($index = 0, $length = strlen($data); $index < $length; $index++) {
            $x = ($x + 1) & 0xff;
            $y = ($y + $state[$x]) & 0xff;
            $temporary = $state[$y];
            $state[$y] = $state[$x];
            $state[$x] = $temporary;
            $keyByte = $state[($state[$x] + $state[$y]) & 0xff];
            $encrypted[] = chr($keyByte ^ ord($data[$index]));
        }
        return implode('', $encrypted);
    }

    public static function decrypt($data, array $state)
    {
        return self::encrypt($data, $state);
    }
}
