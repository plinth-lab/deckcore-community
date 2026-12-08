<?php

namespace Plinth\DeckCore\Core\Auth;

use Plinth\DeckCore\Core\Audit\AuditLogger;
use Plinth\DeckCore\Core\Database\ConnectionInterface;

/** Transactional password lifecycle. Tokens/OTP are hashed; delivery simulation is opt-in. */
class PasswordResetService
{
    /** @var ConnectionInterface */
    private $db;

    /** @var DatabaseUserRepository */
    private $users;

    /** @var AuditLogger */
    private $audit;

    public function __construct(ConnectionInterface $db, DatabaseUserRepository $users, AuditLogger $audit)
    {
        $this->db = $db;
        $this->users = $users;
        $this->audit = $audit;
    }

    /** Verify the previous credential and revoke every previous password session atomically. */
    public function changePassword($username, $oldPassword, $newPassword)
    {
        $this->strength($newPassword);
        return $this->db->transaction(function () use ($username, $oldPassword, $newPassword) {
            $user = $this->requireUser($username);
            $this->users->changePassword($user['id'], $oldPassword, $newPassword);
            $this->finish($user, false, 'auth.password.change', $username);
            return ['mustChangePassword' => false, 'loginUrl' => '/deckcore/auth/login'];
        });
    }

    /** Issue a ten-minute token plus a bound-channel OTP; production delivery belongs to the host. */
    public function requestReset($username, $channel = 'email', $simulation = false)
    {
        $user = $this->users->findByUsername($username);
        $token = bin2hex(random_bytes(32));
        $otp = (string) random_int(100000, 999999);
        $result = ['requestId' => $token, 'expiresIn' => 600, 'message' => '如账号已绑定该验证方式，请查收验证码'];
        if ($user === null || (int) $user['status'] !== 1) {
            return $result;
        }
        $bound = ($channel === 'email' && $user['email'] !== '')
            || ($channel === 'feishu' && $user['external_provider'] === 'feishu' && $user['external_subject'] !== '')
            || ($channel === 'totp' && !empty($user['meta']['totp_bound']));
        if (!$bound) {
            return $result;
        }
        $this->db->transaction(function () use ($user, $token, $otp, $channel) {
            $meta = $user['meta'];
            $meta['password_reset'] = [
                'token_hash' => hash('sha256', $token),
                'otp_hash' => hash('sha256', $otp),
                'expires_at' => time() + 600,
                'channel' => $channel,
                'attempts' => 0,
            ];
            $this->writeMeta($user, $meta);
            $this->record('auth.reset.request', $user['username'], $user, $meta);
        });
        if ($simulation) {
            $result['demoOtp'] = $otp;
            $result['simulation'] = true;
        }
        return $result;
    }

    /** Atomically consume a single-use token. Five incorrect OTP attempts invalidate the request. */
    public function confirmReset($username, $token, $otp, $newPassword)
    {
        $this->strength($newPassword);
        $result = $this->db->transaction(function () use ($username, $token, $otp, $newPassword) {
            $user = $this->requireUser($username);
            $reset = isset($user['meta']['password_reset']) ? $user['meta']['password_reset'] : [];
            if (empty($reset) || $reset['expires_at'] < time() || (int) $user['status'] !== 1
                || !hash_equals($reset['token_hash'], hash('sha256', (string) $token))
            ) {
                return false;
            }
            $meta = $user['meta'];
            if (!empty($reset['otp_hash']) && !hash_equals($reset['otp_hash'], hash('sha256', (string) $otp))) {
                $meta['password_reset']['attempts']++;
                if ($meta['password_reset']['attempts'] >= 5) {
                    unset($meta['password_reset']);
                }
                $this->writeMeta($user, $meta);
                return false;
            }
            // Claim the metadata with CAS before writing the password; concurrent confirms cannot both win.
            unset($meta['password_reset']);
            $meta['must_change_password'] = false;
            $meta['session_revision'] = (int) ($meta['session_revision'] ?? 0) + 1;
            unset($meta['temporary_password_expires_at']);
            $this->writeMeta($user, $meta);
            $this->users->resetPassword($user['id'], $newPassword);
            $this->record('auth.reset.confirm', $username, $user, $meta);
            return true;
        });
        if (!$result) {
            throw new \InvalidArgumentException('验证码或重置凭证无效、已使用或已过期');
        }
        return ['mustChangePassword' => false, 'loginUrl' => '/deckcore/auth/login'];
    }

    /** Issue a fifteen-minute one-time temporary credential or bearer reset link, with high-risk audit. */
    public function adminReset($username, $actor, $mode = 'temporary')
    {
        if (!in_array($mode, ['temporary', 'link'], true)) {
            throw new \InvalidArgumentException('Unknown reset mode');
        }
        return $this->db->transaction(function () use ($username, $actor, $mode) {
            $user = $this->requireUser($username);
            $secret = bin2hex(random_bytes(24));
            $meta = $user['meta'];
            unset($meta['password_reset'], $meta['temporary_password_expires_at']);
            $meta['must_change_password'] = true;
            $meta['session_revision'] = (int) ($meta['session_revision'] ?? 0) + 1;
            $result = ['expiresIn' => 900, 'mustChangePassword' => true];
            if ($mode === 'link') {
                $meta['password_reset'] = [
                    'token_hash' => hash('sha256', $secret),
                    'otp_hash' => '',
                    'expires_at' => time() + 900,
                    'attempts' => 0,
                ];
                $result['resetToken'] = $secret;
                $result['resetUrl'] = '/deckcore/auth/login?resetToken=' . $secret . '&username=' . rawurlencode($username);
                // Rotate the stored hash as well so pre-reset password sessions cannot survive an issued link.
                $this->users->resetPassword($user['id'], 'Revoked' . bin2hex(random_bytes(24)));
            } else {
                $secret = 'Tmp9' . substr($secret, 0, 16);
                $this->users->resetPassword($user['id'], $secret);
                $meta['temporary_password_expires_at'] = time() + 900;
                $result['temporaryPassword'] = $secret;
            }
            $this->writeMeta($user, $meta);
            $this->record('auth.admin.reset.high-risk', $actor, $user, $meta);
            return $result;
        });
    }

    private function requireUser($username)
    {
        $user = $this->users->findByUsername($username);
        if ($user === null) {
            throw new \InvalidArgumentException('账号不存在');
        }
        return $user;
    }

    private function strength($password)
    {
        if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72
            || !preg_match('/[a-zA-Z]/', $password) || !preg_match('/[0-9]/', $password)
        ) {
            throw new \InvalidArgumentException('密码须为 8–72 字节且包含字母和数字');
        }
    }

    private function finish(array $user, $mustChange, $action, $actor)
    {
        $meta = $user['meta'];
        unset($meta['password_reset'], $meta['temporary_password_expires_at']);
        $meta['must_change_password'] = $mustChange;
        $meta['session_revision'] = (int) ($meta['session_revision'] ?? 0) + 1;
        $this->writeMeta($user, $meta);
        $this->record($action, $actor, $user, $meta);
    }

    private function writeMeta(array $user, array $meta)
    {
        $raw = $this->db->table('deckcore_user')->where('id', $user['id'])->find();
        // Compare against the original snapshot, not a freshly read metadata value.
        if ($raw === null || json_decode($raw['meta_json'], true) !== $user['meta']) {
            throw new \RuntimeException('账号已变更，请重试');
        }
        $changed = $this->db->table('deckcore_user')->where('id', $user['id'])
            ->where('meta_json', $raw['meta_json'])->update([
                'meta_json' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'uptime' => date('Y-m-d H:i:s'),
            ]);
        if (!$changed) {
            throw new \RuntimeException('账号已变更，请重试');
        }
    }

    private function record($action, $actor, array $user, array $after)
    {
        $this->audit->record([
            'category' => 'security',
            'action' => $action,
            'operator_key' => $actor,
            'target_type' => 'user',
            'target_id' => $user['username'],
            'before' => ['must_change_password' => !empty($user['meta']['must_change_password'])],
            'after' => [
                'must_change_password' => !empty($after['must_change_password']),
                'session_revision' => $after['session_revision'] ?? 0,
            ],
        ]);
    }
}
