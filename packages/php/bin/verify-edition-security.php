<?php

/** Behavioral release checks for edition classification and production federation secret boundaries. */

declare(strict_types=1);

use Plinth\DeckCore\Core\Database\PdoConnection;
use Plinth\DeckCore\Core\Federation\FederationSecretPolicy;
use Plinth\DeckCore\Core\Federation\FederationTokenSigner;
use Plinth\DeckCore\Core\Federation\SpokeFederationBridge;
use Plinth\DeckCore\Core\Host\DeckCoreInstaller;
use Plinth\DeckCore\Core\Host\DeckCoreStarterKit;
use Plinth\DeckCore\Core\Http\HttpDispatcher;
use Plinth\DeckCore\Core\Http\RequestContext;

spl_autoload_register(function ($class) {
    $prefix = 'Plinth\\DeckCore\\';
    if (strpos($class, $prefix) === 0) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

/** @return void Fail the command immediately on a broken behavioral contract. */
function editionCheck($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['editionChecks']++;
}

/** @return void Verify rejection is a configuration error with actionable guidance. */
function editionReject(callable $action)
{
    try {
        $action();
    } catch (InvalidArgumentException $error) {
        editionCheck(strpos($error->getMessage(), 'DECKCORE_') !== false, 'Missing configuration guidance');
        return;
    }
    throw new RuntimeException('Unsafe federation configuration was accepted');
}

/** @return array Create a real migrated SQLite connection and starter for each initialization test. */
function editionDatabase()
{
    $db = new PdoConnection(new PDO('sqlite::memory:'));
    $result = (new DeckCoreInstaller())->migrate($db);
    editionCheck(!empty($result['ok']), 'Core migration failed');
    return [$db, new DeckCoreStarterKit($db)];
}

$editionChecks = 0;
$savedEnv = [];
foreach (['DECKCORE_FEDERATION_SECRET', 'DECKCORE_DEMO_AUTOLOGIN', 'DECKCORE_ALLOW_DEMO_SECRETS'] as $name) {
    $savedEnv[$name] = getenv($name);
    putenv($name);
}

try {
    ob_start();
    require __DIR__ . '/build-edition-manifest.php';
    ob_end_clean();
    foreach ($output['community']['files'] as $file) {
        editionCheck(
            !preg_match('~DataExport|DeckCoreCopilotDrawer|DeckCoreDocEditor|WorkspacePortalPage|components/chat/~i', $file['path']),
            'Commercial source in Community: ' . $file['path']
        );
    }
    foreach ([
        'packages/php/src/DataExport/DataExportHandler.php',
        'packages/vue-runtime/src/components/schema/DeckCoreCopilotDrawer.vue',
        'packages/vue-runtime/src/components/schema/DeckCoreCopilotDrawer.css',
        'packages/vue-runtime/src/components/schema/DeckCoreDocEditor.vue',
        'packages/vue-runtime/src/components/schema/DeckCoreDocEditor.css',
        'packages/vue-runtime/src/custom-pages/WorkspacePortalPage.vue',
        'packages/vue-runtime/src/custom-pages/WorkspacePortalPage.css',
        'packages/php/src/Core/NewCommercial/Service.php',
        'packages/php/src/Core/Http/UnknownCommercialHandler.php',
        'packages/vue-runtime/src/components/schema/UnknownCommercial.vue',
    ] as $unknown) {
        editionCheck(classifyPath($unknown) === 'pro', 'Unknown source must fail closed into Pro');
    }
    editionCheck(
        classifyPath('packages/php/src/Core/Federation/SpokeFederationBridge.php') === 'pro',
        'Spoke bridge must be available in Pro'
    );
    editionCheck(
        classifyPath('packages/php/src/Core/Federation/FederationHubService.php') === 'enterprise',
        'Hub management must remain Enterprise'
    );

    $signer = new FederationTokenSigner();
    foreach (['', '   ', FederationSecretPolicy::DEMO_SECRET, ' change-me '] as $unsafe) {
        editionReject(function () use ($unsafe) {
            FederationSecretPolicy::assertUsable($unsafe);
        });
        editionReject(function () use ($signer, $unsafe) {
            $signer->signPayload('{}', time(), $unsafe);
        });
    }
    list($db, $starter) = editionDatabase();
    editionReject(function () use ($db, $starter) {
        new SpokeFederationBridge($db, $starter);
    });
    editionCheck(count($db->query('SELECT * FROM spoke_federation_config')) === 0, 'Unsafe key was persisted');

    // Each demo flag must independently allow examples, but neither permits an empty key.
    foreach (['DECKCORE_DEMO_AUTOLOGIN', 'DECKCORE_ALLOW_DEMO_SECRETS'] as $flag) {
        putenv($flag . '=1');
        editionCheck(
            FederationSecretPolicy::assertUsable(FederationSecretPolicy::DEMO_SECRET) === FederationSecretPolicy::DEMO_SECRET,
            'Explicit demo mode must work'
        );
        editionReject(function () {
            FederationSecretPolicy::assertUsable('');
        });
        putenv($flag);
    }
    putenv('DECKCORE_ALLOW_DEMO_SECRETS=true');
    editionReject(function () {
        FederationSecretPolicy::assertUsable(FederationSecretPolicy::DEMO_SECRET);
    });
    putenv('DECKCORE_ALLOW_DEMO_SECRETS=1');
    list($demoDb, $demoStarter) = editionDatabase();
    $bridge = new SpokeFederationBridge($demoDb, $demoStarter, 'test', '/api/test', null, [
        'defaultSecret' => FederationSecretPolicy::DEMO_SECRET,
    ]);
    $token = $signer->signToken('test', 'admin', FederationSecretPolicy::DEMO_SECRET);
    $timestamp = time();
    $signature = $signer->signPayload('', $timestamp, FederationSecretPolicy::DEMO_SECRET);
    $dispatcher = new HttpDispatcher();
    $bridge->mountRoutes(
        $dispatcher,
        function () {
            return null;
        },
        function () {
            return 'admin';
        },
        function () {
            return [];
        }
    );
    $request = new RequestContext('GET', '/api/deckcore/federation/internal/catalog', [], [], [
        'x-deckcore-fed-node' => 'test',
        'x-deckcore-fed-timestamp' => (string)$timestamp,
        'x-deckcore-fed-signature' => $signer->signPayload('', $timestamp, FederationSecretPolicy::DEMO_SECRET),
    ]);
    editionCheck($dispatcher->dispatch($request)->status() === 200, 'Demo HMAC request failed');
    putenv('DECKCORE_ALLOW_DEMO_SECRETS');
    editionCheck($dispatcher->dispatch($request)->status() === 403, 'Stored demo key accepted by HMAC verification');
    $exchange = $bridge->exchangeSsoTicket($token);
    editionCheck(!$exchange['ok'] && strpos($exchange['error'], 'demo key') !== false, 'Stored demo SSO key accepted');
    editionReject(function () use ($demoDb, $demoStarter) {
        new SpokeFederationBridge($demoDb, $demoStarter);
    });
    editionReject(function () use ($signer, $token) {
        $signer->verifyToken($token, FederationSecretPolicy::DEMO_SECRET);
    });
    editionReject(function () use ($signer, $signature) {
        $signer->verifyPayload('', time(), $signature, FederationSecretPolicy::DEMO_SECRET);
    });

    $saveConfig = function ($secret) use ($dispatcher) {
        return $dispatcher->dispatch(new RequestContext('POST', '/api/test/rbac/sync/save', [], [
            'hub_base_url' => 'https://hub.example.test',
            'shared_secret' => $secret,
            'auto_sync_to_hub' => 0,
        ]));
    };
    editionCheck($saveConfig('')->status() === 422, 'Blank edit retained an unsafe stored key');
    editionCheck($saveConfig('private-rotated-key')->status() === 200, 'Could not replace the stored demo key');
    editionCheck($saveConfig(FederationSecretPolicy::DEMO_SECRET)->status() === 422, 'Configuration accepted a demo key');
    editionCheck(
        $demoDb->query('SELECT shared_secret FROM spoke_federation_config')[0]['shared_secret'] === 'private-rotated-key',
        'Rejected edit changed the stored key'
    );
    editionCheck($saveConfig('')->status() === 200, 'Blank edit must preserve a safe stored key');

    // A production key works without any demo opt-in, even if it contains intentional surrounding bytes.
    $custom = ' private-test-key-2026 ';
    putenv('DECKCORE_FEDERATION_SECRET=' . $custom);
    list($db, $starter) = editionDatabase();
    new SpokeFederationBridge($db, $starter);
    editionCheck($db->query('SELECT shared_secret FROM spoke_federation_config')[0]['shared_secret'] === $custom, 'Key bytes changed');
    $token = $signer->signToken('test', 'admin', $custom);
    editionCheck($signer->verifyToken($token, $custom)['subject_key'] === 'admin', 'Custom production SSO key failed');
    $signature = $signer->signPayload('{}', $timestamp, $custom);
    editionCheck($signer->verifyPayload('{}', $timestamp, $signature, $custom), 'Custom production HMAC key failed');
    echo 'Edition/security checks passed: ' . $editionChecks . "\n";
} finally {
    foreach ($savedEnv as $name => $value) {
        putenv($value === false ? $name : $name . '=' . $value);
    }
}
