#!/usr/bin/env php
<?php

/**
 * Vendor-only offline Ed25519 key generation, license issuance and diagnostics.
 * Never distribute the vendor private key; use --private-key=- or @file to avoid process-list exposure.
 * Exit codes: 0 success, 1 rejected license, 2 usage/configuration/crypto failure.
 */

use Plinth\DeckCore\Core\License\Ed25519Codec;
use Plinth\DeckCore\Core\License\LicenseManager;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

// Keep machine-readable stdout intact even if a crypto backend emits a runtime warning.
ini_set('display_errors', 'stderr');

spl_autoload_register(function ($class) {
    $prefix = 'Plinth\\DeckCore\\';
    if (strpos($class, $prefix) === 0) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

/**
 * Parse only documented long options; reject duplicates and typos rather than silently mis-issue a license.
 *
 * @param array $arguments Arguments following the command.
 * @param array $allowed Allowed option names.
 * @return array
 */
function licenseOptions(array $arguments, array $allowed)
{
    $options = [];
    for ($i = 0; $i < count($arguments); $i++) {
        $parts = explode('=', $arguments[$i], 2);
        $name = substr($parts[0], 2);
        if (substr($parts[0], 0, 2) !== '--' || !in_array($name, $allowed, true)
            || array_key_exists($name, $options)
        ) {
            throw new InvalidArgumentException('Unknown or repeated option. See --help.');
        }
        if ($name === 'perpetual') {
            if (count($parts) !== 1) {
                throw new InvalidArgumentException('--perpetual is a flag without a value.');
            }
            $options[$name] = true;
            continue;
        }
        $value = isset($parts[1]) ? $parts[1] : ($arguments[++$i] ?? '');
        if ($value === '' || strpos($value, '--') === 0) {
            throw new InvalidArgumentException('Option --' . $name . ' requires a value.');
        }
        $options[$name] = $value;
    }
    return $options;
}

/**
 * @param array $options Parsed options.
 * @param string $name Required option.
 * @return string
 */
function licenseRequired(array $options, $name)
{
    if (!isset($options[$name]) || trim($options[$name]) === '') {
        throw new InvalidArgumentException('Missing --' . $name . '.');
    }
    return trim($options[$name]);
}

/**
 * Read a base64url/hex key directly, from @file, or from stdin (-).
 *
 * @param string $value Key input specifier.
 * @return string
 */
function licenseKeyInput($value)
{
    if ($value === '-' || substr($value, 0, 1) === '@') {
        $path = $value === '-' ? 'php://stdin' : substr($value, 1);
        // Bound reads so a mistaken path cannot allocate an arbitrary amount of memory.
        $value = @file_get_contents($path, false, null, 0, 4097);
        if (!is_string($value) || strlen($value) > 4096 || trim($value) === '') {
            throw new InvalidArgumentException('Key input is unreadable, empty or too large.');
        }
    }
    return trim($value);
}

/**
 * @param string $value Decimal integer string.
 * @param int $minimum Inclusive lower bound.
 * @return int
 */
function licenseInteger($value, $minimum)
{
    if (!preg_match('/^(0|[1-9][0-9]*)$/D', $value)) {
        throw new InvalidArgumentException('Numeric options require decimal integers.');
    }
    $number = filter_var($value, FILTER_VALIDATE_INT);
    if ($number === false || $number < $minimum) {
        throw new InvalidArgumentException('Numeric option is outside its supported range.');
    }
    return $number;
}

/**
 * @param string $days Decimal day count.
 * @param int $now Issue time.
 * @param int $minimum Minimum day count.
 * @return int
 */
function licenseDeadline($days, $now, $minimum)
{
    $number = licenseInteger($days, $minimum);
    if ($number > (int) floor((PHP_INT_MAX - $now) / 86400)) {
        throw new InvalidArgumentException('Day count would overflow the timestamp.');
    }
    return $now + $number * 86400;
}

/**
 * Reject empty list items so a mistyped domain list cannot silently become an unbound license.
 *
 * @param string $value Comma-separated values.
 * @return array
 */
function licenseList($value)
{
    $items = array_map('trim', explode(',', $value));
    if (in_array('', $items, true)) {
        throw new InvalidArgumentException('List options must contain non-empty comma-separated values.');
    }
    return $items;
}

/**
 * @param array $options Parsed vendor options.
 * @return string Signed DC1 license.
 */
function licenseIssue(array $options)
{
    $tier = licenseRequired($options, 'tier');
    if (!in_array($tier, ['pro', 'enterprise'], true)) {
        throw new InvalidArgumentException('--tier must be pro or enterprise.');
    }
    $perpetual = isset($options['perpetual']);
    if ($perpetual === isset($options['exp-days'])) {
        throw new InvalidArgumentException('Choose exactly one of --perpetual or --exp-days.');
    }
    $now = time();
    $claims = [
        'id' => 'LIC-' . bin2hex(random_bytes(16)),
        'tier' => $tier,
        'subject' => licenseRequired($options, 'customer'),
        'iat' => $now,
        'perpetual' => $perpetual,
        'exp' => $perpetual ? null : licenseDeadline($options['exp-days'], $now, 1),
        'updates_until' => licenseDeadline($options['updates-days'] ?? '365', $now, 0),
        'domains' => isset($options['domains']) ? licenseList($options['domains']) : [],
        'modules' => isset($options['modules']) ? licenseList($options['modules']) : [],
        'instance_ids' => isset($options['instance-ids']) ? licenseList($options['instance-ids']) : [],
    ];
    if (isset($options['max-seats'])) {
        $claims['max_seats'] = licenseInteger($options['max-seats'], 1);
    }
    $token = LicenseManager::issue($claims, licenseKeyInput(licenseRequired($options, 'private-key')));
    // Do not emit a token that the verifier would reject, e.g. an excessively large customer/list value.
    if (strlen($token) > LicenseManager::MAX_TOKEN_BYTES) {
        throw new InvalidArgumentException('Issued license would exceed the supported token size.');
    }
    return $token;
}

/**
 * Dispatch vendor operations. Diagnostics never echo key material on failure.
 *
 * @param array $arguments CLI arguments without script name.
 * @return int Process exit code.
 */
function licenseMain(array $arguments)
{
    $command = array_shift($arguments);
    if ($command === null || $command === '--help' || $command === 'help') {
        echo <<<'HELP'
DeckCore vendor offline license CLI (PHP 7.2+)
  keygen
  issue --private-key=KEY --tier=pro|enterprise --customer=NAME
        (--perpetual | --exp-days=N) [--updates-days=365]
        [--domains=a.com,*.b.com] [--modules=copilot,bi]
        [--instance-ids=prod-01,prod-02] [--max-seats=N]
  verify --public-key=KEY --license=DC1... [--domain=HOST]
        [--instance-id=ID] [--active-seats=N]

Keys use base64url (unpadded base64), hex, @file or - (stdin).
Keep private keys offline; prefer --private-key=- or @file over a literal key.
keygen writes secret JSON to stdout: redirect only to a protected offline file.
Omitted --modules grants no commercial modules; list every entitlement explicitly.
verify exits 1 for rejected licenses, 2 for usage/configuration failures.
Missing active-seats skips seat counting; supply a trusted server-side count.
HELP;
        echo "\n";
        return 0;
    }
    if ($command === 'keygen') {
        licenseOptions($arguments, []);
        $pair = Ed25519Codec::generateKeyPair();
        fwrite(STDERR, "私钥仅供厂商离线妥善保管，严禁随产品分发或提交版本库。\n");
        echo json_encode([
            'private_seed_b64' => $pair['private_seed_b64'],
            'public_key_b64' => $pair['public_key_b64'],
        ], JSON_PRETTY_PRINT) . "\n";
        return 0;
    }
    if ($command === 'issue') {
        $options = licenseOptions($arguments, [
            'private-key', 'tier', 'perpetual', 'exp-days', 'updates-days',
            'domains', 'modules', 'instance-ids', 'max-seats', 'customer',
        ]);
        echo licenseIssue($options) . "\n";
        return 0;
    }
    if ($command === 'verify') {
        $options = licenseOptions(
            $arguments,
            ['public-key', 'license', 'domain', 'instance-id', 'active-seats']
        );
        $manager = new LicenseManager(licenseKeyInput(licenseRequired($options, 'public-key')));
        $context = [];
        if (isset($options['domain'])) {
            $context['domain'] = $options['domain'];
        }
        if (isset($options['instance-id'])) {
            $context['instance_id'] = trim($options['instance-id']);
        }
        if (isset($options['active-seats'])) {
            $context['active_seats'] = licenseInteger($options['active-seats'], 0);
        }
        $status = $manager->verify(licenseRequired($options, 'license'), $context);
        echo json_encode($status->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        return $status->isValid() ? 0 : 1;
    }
    throw new InvalidArgumentException('Unknown command. See --help.');
}

try {
    exit(licenseMain(array_slice($argv, 1)));
} catch (Throwable $error) {
    // Codec errors contain no key values; keep that boundary if future backends are added.
    fwrite(STDERR, 'License CLI error: ' . $error->getMessage() . "\n");
    exit(2);
}
