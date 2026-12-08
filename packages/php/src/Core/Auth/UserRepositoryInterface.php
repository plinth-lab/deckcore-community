<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * Persistence contract for DeckCore's standalone & SSO user directory.
 */
interface UserRepositoryInterface
{
    /**
     * Find a user record by unique username.
     *
     * @param string $username
     * @return array|null
     */
    public function findByUsername($username);

    /**
     * Find a user record by primary ID.
     *
     * @param int|string $id
     * @return array|null
     */
    public function findById($id);

    /**
     * Find a user record bound to an external SSO provider + subject identifier.
     *
     * @param string $provider
     * @param string $subject
     * @return array|null
     */
    public function findByExternalIdentity($provider, $subject);

    /**
     * Create a new user account and return the persisted record.
     *
     * @param array $data Keys: username, nickname, email, password (or password_hash), status, roles,
     * external_provider, external_subject, meta
     * @return array
     */
    public function createUser(array $data);

    /**
     * Update a user's password hash.
     *
     * @param int|string $id
     * @param string $passwordHash Already hashed via password_hash().
     * @return void
     */
    public function updatePasswordHash($id, $passwordHash);

    /**
     * Record last successful login timestamp.
     *
     * @param int|string $id
     * @param string $timestamp
     * @return void
     */
    public function touchLastLogin($id, $timestamp);

    /**
     * Find or provision (JIT) a user for an external SSO identity and return the normalized record.
     *
     * @param string $provider
     * @param string $subject
     * @param array $profile Keys: username, nickname, email, roles, meta
     * @return array
     */
    public function upsertExternalUser($provider, $subject, array $profile = []);
    /**
     * List public accounts with bounded pagination.
     *
     * @param array $filters Keyword, status, page and pageSize.
     * @return array{items:array,total:int,page:int,pageSize:int}
     * @throws \InvalidArgumentException When filters are invalid.
     */
    public function listUsers(array $filters = []);

    /**
     * Update mutable profile fields and return the public account.
     *
     * @param int|string $userId
     * @param array $profile Nickname, email, roles and meta.
     * @return array
     * @throws \Plinth\DeckCore\Core\Exception\DeckCoreApiException When the user does not exist.
     */
    public function updateProfile($userId, array $profile);

    /**
     * Change an account password after checking its current credential.
     *
     * @param int|string $userId
     * @param string $currentPassword
     * @param string $newPassword
     * @return bool
     * @throws \Plinth\DeckCore\Core\Exception\DeckCoreApiException On missing user or invalid credentials.
     * @throws \InvalidArgumentException When the new password is invalid.
     */
    public function changePassword($userId, $currentPassword, $newPassword);

    /**
     * Reset a password through an authorized administration flow.
     *
     * @param int|string $userId
     * @param string $newPassword
     * @return bool
     * @throws \Plinth\DeckCore\Core\Exception\DeckCoreApiException When the user does not exist.
     * @throws \InvalidArgumentException When the new password is invalid.
     */
    public function resetPassword($userId, $newPassword);

    /**
     * Enable or disable an existing account.
     *
     * @param int|string $id
     * @param bool $active
     * @return void
     */
    public function setStatus($id, $active);
}
