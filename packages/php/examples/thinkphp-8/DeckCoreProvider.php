<?php

namespace app;

use think\Service;
use think\facade\Db;
use think\facade\Route;
use think\facade\Config;
use Plinth\DeckCore\ThinkPHP8\Http\ThinkPHP8HttpAdapter;

use Plinth\DeckCore\Core\Auth\PhpSessionStore;
use Plinth\DeckCore\Core\Database\DeckCoreMigrator;
use Plinth\DeckCore\Core\Database\PdoConnection;
use Plinth\DeckCore\Core\Exception\DeckCoreApiException;
use Plinth\DeckCore\Core\Host\DeckCoreInstaller;
use Plinth\DeckCore\Core\Host\DeckCoreStarterKit;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;
use Plinth\DeckCore\Core\Http\WriteOriginGuard;
use Plinth\DeckCore\Core\Support\InputGuard;
use Plinth\DeckCore\Core\Tenant\DatabaseTenantRepository;
use Plinth\DeckCore\Core\Tenant\TenantContext;
use Plinth\DeckCore\Core\Tenant\TenantScopedResourceFactory;

/**
 * Copy into app/DeckCoreProvider.php and register in app/service.php.
 * Owns native DeckCore sessions, explicit installation and two tenant-scoped example pages.
 * Use ordinary PHP-FPM; TenantContext/native PHP sessions must not interleave across coroutines.
 */
class DeckCoreProvider extends Service
{
    /**
     * Register the CLI entry and thin native HTTP adapter routes.
     *
     * @return void
     */
    public function boot(): void
    {
        $provider = $this;
        $dispatch = function () use ($provider) {
            $request = ThinkPHP8HttpAdapter::fromRequest($provider->app->request);
            return ThinkPHP8HttpAdapter::toResponse($provider->handle($request));
        };
        // Standalone service routes use the package's native sessions and CSRF guard.
        $this->registerRoutes(function () use ($dispatch) {
            Route::any('flowdesk', $dispatch);
            foreach (['flowdesk', 'api/flowdesk', 'flowdesk-example'] as $prefix) {
                Route::any($prefix . '/<path>', $dispatch)->pattern(['path' => '.*']);
            }
        });
        $this->commands(['flowdesk:install' => DeckCoreInstallCommand::class]);
    }

    /** @return PdoConnection Host PDO connection shared with the deployment command. */
    private function connection(): PdoConnection
    {
        // getPdo() returns false before the first ORM query; connect() opens the PDO explicitly.
        return new PdoConnection(Db::connect()->connect());
    }

    /** @return string Host public distribution directory. */
    private function assetsDestination(): string
    {
        return $this->app->getRootPath() . 'public/static/flowdesk';
    }

    /** @return array Login providers/policy configured identically for runtime and doctor. */
    private function starterOptions(): array
    {
        return array_replace([
            'authProviders' => ['local' => true],
            'loginPolicy' => ['defaultMethods' => ['local']],
        ], Config::get('flowdesk', []));
    }

    /**
     * Install schema, sample tenant and scoped admin, then publish a matching distribution.
     *
     * @param string $username Bootstrap administrator.
     * @param string $password Initial password; only used when creating the account.
     * @param string $assetsDir Complete frontend distribution directory.
     * @return array Installation summary.
     */
    public function install(string $username, string $password, string $assetsDir): array
    {
        $db = $this->connection();
        $installer = new DeckCoreInstaller();
        $migration = $installer->migrate($db);
        if (!$migration['ok']) {
            throw new \RuntimeException($migration['error']);
        }
        $migrator = new DeckCoreMigrator($db);
        $migrator->registerMigration('100_example_orders', function ($caps, $dialect) {
            $id = $caps->isSqlite() ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
                : ($caps->isPostgres() ? 'BIGSERIAL PRIMARY KEY' : 'BIGINT AUTO_INCREMENT PRIMARY KEY');
            $table = $dialect->quoteIdentifier('example_orders');
            $suffix = $caps->isMySqlFamily() ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
            return ['CREATE TABLE IF NOT EXISTS ' . $table . ' ('
                . 'id ' . $id . ', tenant_id VARCHAR(48) NOT NULL, '
                . 'title VARCHAR(160) NOT NULL, amount_cents INTEGER NOT NULL)' . $suffix];
        });
        $migrator->migrate();
        $tenants = new DatabaseTenantRepository($db);
        if ($tenants->findTenant('demo') === null) {
            $tenants->saveTenant(['tenant_id' => 'demo', 'name' => 'Demo workspace', 'status' => 1]);
        }
        $admin = $installer->bootstrapAdmin($db, $username, $password);
        $installer->bootstrapAdmin($db, $username, $password, ['nodeKey' => 't:demo:default']);
        $tenants->assignMember('demo', $username, 'admin', 'example_install');
        $assets = $installer->publishAssets($assetsDir, $this->assetsDestination(), true);
        $options = $this->starterOptions();
        return [
            'admin' => $admin,
            'assets' => $assets,
            'doctor' => $installer->doctor([
                'db' => $db,
                'assetsDir' => $this->assetsDestination(),
                'loginPolicy' => $options['loginPolicy'],
                'providers' => $options['authProviders'],
            ]),
        ];
    }

    /**
     * Forward normalized native requests and always restore process tenant state.
     *
     * @param RequestContext $request Framework-neutral request.
     * @return ResponseSpec Native adapter response descriptor.
     */
    public function handle(RequestContext $request): ResponseSpec
    {
        $previous = TenantContext::current();
        TenantContext::clear();
        try {
            $db = $this->connection();
            $session = new PhpSessionStore();
            $options = $this->starterOptions();
            $options['sessionStore'] = $session;
            // Request-local construction avoids leaking adapters or tenant configuration between workers.
            $options['registerAuthManager'] = false;
            $starter = new DeckCoreStarterKit($db, $options);
            if (strpos($request->path(), '/flowdesk-example/') !== 0) {
                return $starter->handle($request);
            }
            $status = $starter->authAdapter()->status();
            if (empty($status['authenticated'])) {
                return ResponseSpec::redirect('/flowdesk/auth/login?mode=page&return='
                    . rawurlencode($request->path()));
            }
            if (!preg_match('~^/flowdesk-example/([a-z0-9_-]+)/(items|revenue)$~D', $request->path(), $match)) {
                return ResponseSpec::error('Page not found.', 1, null, 404);
            }
            $tenantId = TenantContext::validateTenantId($match[1]);
            $subject = $status['user']['username'] ?? '';
            // The URL chooses a workspace; active membership is the authority for entering it.
            if (!(new DatabaseTenantRepository($db))->isMember($tenantId, $subject)) {
                throw new DeckCoreApiException('TENANT_ACCESS_DENIED', 'Active workspace membership required.', 403);
            }
            $factory = new TenantScopedResourceFactory($db, new TenantContext());
            return $factory->runInTenant($tenantId, function () use (
                $factory,
                $starter,
                $subject,
                $request,
                $session,
                $match
            ) {
                $capability = $request->isPost() ? 'orders:write' : 'orders:read';
                if (!$starter->decision()->can($subject, $capability, $factory->scopedNodeKey('default'))) {
                    throw new DeckCoreApiException('FORBIDDEN', 'Workspace permission required.', 403);
                }
                if (!in_array($request->method(), ['GET', 'POST'], true)) {
                    return ResponseSpec::error('Method not allowed.', 1, null, 405);
                }
                if ($request->isPost()) {
                    // Always require a valid session token, including requests with fake machine headers.
                    if (!WriteOriginGuard::validateToken($request, $session)) {
                        throw new DeckCoreApiException('CSRF', 'Refresh the page and retry.', 403);
                    }
                    WriteOriginGuard::assertWriteAllowed($request, $session, ['requireCsrfToken' => true]);
                }
                return $match[2] === 'revenue'
                    ? $this->report($factory, $request)
                    : $this->crud($factory, $request, WriteOriginGuard::issueToken($session));
            });
        } catch (DeckCoreApiException $error) {
            return ResponseSpec::error($error->getMessage(), 1, null, $error->httpStatus());
        } catch (\InvalidArgumentException $error) {
            return ResponseSpec::error($error->getMessage(), 1, null, 400);
        } finally {
            TenantContext::clear();
            if ($previous !== null) {
                TenantContext::setCurrent($previous['tenantId'], $previous['meta']);
            }
        }
    }

    /**
     * Render and mutate the complete tenant-scoped orders page.
     *
     * @param TenantScopedResourceFactory $factory Authorized workspace CRUD boundary.
     * @param RequestContext $request Current GET or POST.
     * @param string $token Session CSRF token.
     * @return ResponseSpec HTML page or POST/redirect/GET response.
     */
    private function crud(TenantScopedResourceFactory $factory, RequestContext $request, string $token): ResponseSpec
    {
        $path = $request->path();
        if ($request->isPost()) {
            $action = $request->post('action', '');
            if (!in_array($action, ['create', 'update', 'delete'], true)) {
                throw new \InvalidArgumentException('Choose create, update or delete.');
            }
            $id = $action === 'create' ? null : InputGuard::parsePositiveInt($request->post('id'), 'id');
            if ($id !== null && $factory->findById('example_orders', $id) === null) {
                return ResponseSpec::error('Order no longer exists; refresh the list.', 1, null, 404);
            }
            if ($action === 'delete') {
                $factory->deleteById('example_orders', $id);
            } else {
                $title = InputGuard::requireOptionalString($request->post('title'), 'title');
                if ($title === '' || strlen($title) > 160) {
                    throw new \InvalidArgumentException('Order title requires 1 to 160 bytes.');
                }
                $amount = $request->post('amount_cents');
                $amount = $amount === '0' ? 0 : InputGuard::parsePositiveInt($amount, 'amount_cents', 100000000);
                $row = ['title' => $title, 'amount_cents' => $amount];
                if ($action === 'create') {
                    $factory->insert('example_orders', $row);
                } else {
                    $factory->updateById('example_orders', $id, $row);
                }
            }
            return ResponseSpec::redirect($path . '?saved=1', 303);
        }
        $page = InputGuard::parsePositiveInt($request->query('page', '1'), 'page', 1000000);
        $rows = $factory->select('example_orders', [], [
            'orderBy' => ['id' => 'DESC'], 'limit' => 51, 'offset' => ($page - 1) * 50,
        ]);
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $csrf = self::escape($token);
        $edit = ['id' => '', 'title' => '', 'amount_cents' => '0'];
        if ($request->query('edit') !== null) {
            $edit = $factory->findById('example_orders', InputGuard::parsePositiveInt($request->query('edit'), 'edit'));
            if ($edit === null) {
                return ResponseSpec::error('Order not found.', 1, null, 404);
            }
        }
        $reportPath = self::escape(str_replace('/items', '/revenue', $path));
        $content = $request->query('saved') === '1' ? '<p role="status">Order saved.</p>' : '';
        $content .= <<<HTML
<p>
    <a href="{$reportPath}">Open revenue report</a>
</p>
<table>
    <caption>Workspace orders</caption>
    <thead>
        <tr>
            <th>ID</th>
            <th>Title</th>
            <th>Cents</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>

HTML;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $title = self::escape($row['title']);
            $amount = (int) $row['amount_cents'];
            $content .= <<<HTML
        <tr>
            <td>{$id}</td>
            <td>{$title}</td>
            <td>{$amount}</td>
            <td>
                <a href="?edit={$id}">Edit</a>
                <form method="post">
                    <input type="hidden" name="_csrf" value="{$csrf}">
                    <input type="hidden" name="id" value="{$id}">
                    <button name="action" value="delete">Delete order {$id}</button>
                </form>
            </td>
        </tr>

HTML;
        }
        $content .= "    </tbody>\n</table>\n";
        if ($rows === []) {
            $content .= '<p>No orders on this page. Create an order below or return to page 1.</p>';
        }
        if ($page > 1) {
            $content .= '<a href="?page=' . ($page - 1) . '">Previous page</a> ';
        }
        if ($more) {
            $content .= '<a href="?page=' . ($page + 1) . '">Next page</a>';
        }
        $action = $edit['id'] === '' ? 'create' : 'update';
        $heading = $action === 'create' ? 'New order' : 'Edit order';
        $editId = self::escape($edit['id']);
        $editTitle = self::escape($edit['title']);
        $editAmount = (int) $edit['amount_cents'];
        $cancelPath = self::escape($path);
        $content .= <<<HTML
<h2>{$heading}</h2>
<form method="post">
    <input type="hidden" name="_csrf" value="{$csrf}">
    <input type="hidden" name="id" value="{$editId}">
    <label>
        Title
        <input name="title" required value="{$editTitle}">
    </label>
    <label>
        Amount (cents)
        <input
            type="number"
            name="amount_cents"
            min="0"
            max="100000000"
            required
            value="{$editAmount}"
        >
    </label>
    <button name="action" value="{$action}">Save order</button>
    <a href="{$cancelPath}">Cancel edit</a>
</form>
HTML;
        return $this->page('Orders', $content);
    }

    /**
     * Sum all scoped rows in bounded pages; never issue an unscoped reporting query.
     *
     * @param TenantScopedResourceFactory $factory Authorized workspace CRUD boundary.
     * @param RequestContext $request Current report request.
     * @return ResponseSpec Report HTML with explicit empty state and integer currency units.
     */
    private function report(TenantScopedResourceFactory $factory, RequestContext $request): ResponseSpec
    {
        if ($request->method() !== 'GET') {
            return ResponseSpec::error('Report is read-only.', 1, null, 405);
        }
        $count = 0;
        $total = 0;
        do {
            $rows = $factory->select('example_orders', [], [
                'columns' => ['id', 'amount_cents'], 'orderBy' => ['id' => 'ASC'], 'limit' => 1000, 'offset' => $count,
            ]);
            foreach ($rows as $row) {
                $total += (int) $row['amount_cents'];
            }
            $count += count($rows);
        } while (count($rows) === 1000);
        $backPath = self::escape(str_replace('/revenue', '/items', $request->path()));
        $content = <<<HTML
<p>
    <a href="{$backPath}">Back to orders</a>
</p>
<dl>
    <dt>Orders</dt>
    <dd>{$count}</dd>
    <dt>Total revenue (cents)</dt>
    <dd>{$total}</dd>
</dl>
HTML;
        if ($count === 0) {
            $content .= '<p>Create an order to populate this workspace report.</p>';
        }
        return $this->page('Revenue report', $content);
    }

    /**
     * @param string $title Plain page title.
     * @param string $content Already escaped HTML body.
     * @return ResponseSpec Accessible server-rendered page requiring no custom frontend build.
     */
    private function page(string $title, string $content): ResponseSpec
    {
        $title = self::escape($title);
        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{$title}</title>
    <style>
        body {
            font: 1rem/1.6 system-ui, sans-serif;
            max-width: 70rem;
            margin: 2rem auto;
            padding: 0 1rem;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th, td {
            padding: 0.5rem;
            text-align: left;
            border-bottom: 1px solid GrayText;
        }

        label {
            display: block;
            margin: 1rem 0;
        }

        input, button {
            font: inherit;
            max-width: 100%;
        }
    </style>
</head>
<body>
    <nav><a href="/flowdesk">DeckCore home</a></nav>
    <h1>{$title}</h1>
    {$content}
</body>
</html>
HTML;
        return ResponseSpec::html($html)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @param mixed $value Plain display value.
     * @return string UTF-8 HTML escaped text.
     */
    private static function escape($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

/** Explicit deployment entry; loaded together with the registered service provider. */
class DeckCoreInstallCommand extends \think\console\Command
{
    /** @return void */
    protected function configure()
    {
        $this->setName('flowdesk:install')->setDescription('Install DeckCore and the tenant CRUD/report sample');
    }

    /**
     * @param \think\console\Input $input Console input.
     * @param \think\console\Output $output Console output.
     * @return int Process result.
     */
    protected function execute(\think\console\Input $input, \think\console\Output $output)
    {
        $provider = new DeckCoreProvider(app());
        $result = $provider->install(
            getenv('FLOWDESK_ADMIN_USER') ?: 'admin',
            getenv('FLOWDESK_ADMIN_PASS') ?: '',
            getenv('FLOWDESK_ASSETS_SRC') ?: ''
        );
        $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $result['doctor']['ok'] ? 0 : 1;
    }
}
