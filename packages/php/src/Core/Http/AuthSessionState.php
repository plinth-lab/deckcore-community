<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\Auth\AuthCallbackState;
use Plinth\DeckCore\Core\Auth\SessionStoreInterface;

/** Own bounded login callback state and its host-store, native-session or explicit-array persistence. */
final class AuthSessionState
{
    /** @var SessionStoreInterface|null */
    private $sessionStore;
    /** @var array|null */
    private $sessionOverride = null;
    /** @var bool */
    private $useSessionOverride = false;
    /** @var array */
    private $storedState = [];

    /**
     * @param SessionStoreInterface|null $sessionStore
     */
    public function __construct(?SessionStoreInterface $sessionStore = null)
    {
        $this->sessionStore = $sessionStore;
    }

    /**
     * Bind caller-owned state for standalone integrations and tests.
     *
     * @param array $session
     * @return void
     */
    public function useSessionArray(array &$session)
    {
        $this->sessionOverride = &$session;
        $this->useSessionOverride = true;
    }

    /**
     * @return bool Whether the native session cookie is not owned by this state store.
     */
    public function usesExternalSession()
    {
        return $this->useSessionOverride || $this->sessionStore !== null;
    }

    /**
     * @param string $mode
     * @param string $returnUrl
     * @param string $provider
     * @return string
     * @throws \Throwable When state generation or persistence fails.
     */
    public function issueCallbackState($mode, $returnUrl, $provider)
    {
        $session = &$this->sessionRef();
        $state = AuthCallbackState::issue($session, $mode, $returnUrl);
        $key = '_flowdesk_auth_callback_provider';
        $providers = isset($session[$key]) && is_array($session[$key]) ? $session[$key] : [];
        $providers[$state] = $provider;
        // Match the callback state's bounded pending window, including concurrent login tabs.
        $session[$key] = array_slice($providers, -AuthCallbackState::MAX_PENDING, null, true);
        $this->persistState();
        return $state;
    }

    /**
     * @param string $token
     * @return array|null
     * @throws \Throwable When session persistence fails.
     */
    public function consumeCallbackState($token)
    {
        $session = &$this->sessionRef();
        $key = '_flowdesk_auth_callback_provider';
        $providers = isset($session[$key]) && is_array($session[$key]) ? $session[$key] : [];
        $provider = isset($providers[$token]) ? $providers[$token] : '';
        unset($providers[$token]);
        $session[$key] = $providers;
        $state = AuthCallbackState::consume($session, $token);
        $this->persistState();
        if ($state !== null) {
            $state['provider'] = $provider;
        }
        return $state;
    }

    /**
     * @return array Login state owned by the explicit override, host store, or native session.
     */
    public function &sessionRef()
    {
        if ($this->useSessionOverride) {
            return $this->sessionOverride;
        }
        if ($this->sessionStore !== null) {
            $state = $this->sessionStore->get('_flowdesk_auth_handler_state', []);
            $this->storedState = is_array($state) ? $state : [];
            return $this->storedState;
        }
        // Resume the cookie-backed session before consuming state from a previous request.
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        return $_SESSION;
    }

    /** @return void */
    public function persistState()
    {
        if (!$this->useSessionOverride && $this->sessionStore !== null) {
            $this->sessionStore->set('_flowdesk_auth_handler_state', $this->storedState);
        }
    }
}
