<?php

/**
 * Plinth DeckCore Community Edition — Zero-Config SQLite Quickstart
 *
 * Run locally with:
 *   php -S 127.0.0.1:8088 examples/sqlite-quickstart/index.php
 */

declare(strict_types=1);

spl_autoload_register(function ($class) {
    $prefix = 'Plinth\\DeckCore\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        $file = dirname(__DIR__, 2) . '/packages/php/src/'
            . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use Plinth\DeckCore\Core\Database\PdoConnection;
use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Host\DeckCoreStarterKit;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;
use Plinth\DeckCore\Core\Page\PageFilterBuilder;
use Plinth\DeckCore\Core\Page\PageTableBuilder;

$storageDir = __DIR__ . '/storage';
if (!is_dir($storageDir)) {
    mkdir($storageDir, 0775, true);
}

$pdo = new \PDO('sqlite:' . $storageDir . '/community.sqlite');
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$db = new PdoConnection($pdo);
$starter = new DeckCoreStarterKit($db, [
    'autoMigrate' => true,
    'nodeKey' => 'community-demo',
]);

$starter->kernel()->dispatcher()->add(['GET'], '/api/demo/orders/schema', function () {
    $schema = DeckCore::page('demo-orders', '示例订单列表')
        ->listApi('/api/demo/orders/list')
        ->filters(function (PageFilterBuilder $f) {
            $f->dateRange('stat_date', '日期范围')->width(240);
            $f->text('keyword', '关键词')->hint('订单号 / 客户')->width(200);
        })
        ->table('id', function (PageTableBuilder $t) {
            $t->text('order_no', '订单号')->fixedLeft()->copyable();
            $t->text('customer', '客户');
            $t->money('amount', '金额 ($)')->alignRight();
            $t->text('stat_date', '日期');
        })
        ->description('DeckCore Community MIT 开源内核零前端代码示例页面。')
        ->toArray();

    return ResponseSpec::json(['ret' => 1, 'code' => 0, 'msg' => 'ok', 'content' => ['schema' => $schema]]);
});

$starter->kernel()->dispatcher()->add(['GET'], '/api/demo/orders/list', function () {
    $rows = [
        ['id' => 1, 'order_no' => 'ORD-1001', 'customer' => 'Acme Studio', 'amount' => 199.00, 'stat_date' => date('Y-m-d')],
        ['id' => 2, 'order_no' => 'ORD-1002', 'customer' => 'Nordic Games', 'amount' => 499.00, 'stat_date' => date('Y-m-d')],
    ];
    return ResponseSpec::json(['ret' => 1, 'code' => 0, 'msg' => 'ok', 'content' => ['rows' => $rows, 'total' => count($rows)]]);
});

if (PHP_SAPI === 'cli') {
    $res = $starter->handle(new RequestContext('GET', '/api/demo/orders/schema'));
    echo "DeckCore Community Quickstart OK (HTTP " . $res->status() . ")\n";
    exit($res->status() === 200 ? 0 : 1);
}

$request = RequestContext::fromGlobals();
$response = $starter->handle($request);
$response->sendSapi();
