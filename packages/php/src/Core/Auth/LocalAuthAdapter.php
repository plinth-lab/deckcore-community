<?php

namespace Plinth\DeckCore\Core\Auth;

/** In-process adapter for demos/tests; production hosts should supply their real identity system. */
class LocalAuthAdapter implements AuthAdapterInterface
{
    private $user;

    public function __construct(array $user = [])
    {
        $this->user = array_merge([
            'id' => 'local',
            'username' => 'local',
            'nickname' => '本地用户',
        ], $user);
    }

    public function status()
    {
        return [
            'authenticated' => true,
            'provider' => 'local',
            'user' => $this->user,
        ];
    }

    public function challenge($returnUrl)
    {
        return ['provider' => 'local', 'loginUrl' => (string)$returnUrl];
    }

    public function complete(array $callback)
    {
        return $this->status();
    }

    public function authorize($path, $method = 'GET')
    {
        return true;
    }
}
