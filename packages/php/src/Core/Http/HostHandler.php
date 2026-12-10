<?php

namespace Plinth\DeckCore\Core\Http;

use Plinth\DeckCore\Core\AdminRuntime;
use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Response\ResponseEnvelope;
use Plinth\DeckCore\Core\Response\ScriptJson;
use Plinth\DeckCore\Core\Runtime\HostRuntime;
use Plinth\DeckCore\Core\Support\DeckCoreAssetVersion;
use Plinth\DeckCore\Core\Support\SearchShareStore;

/**
 * Framework-agnostic HTTP handler for the DeckCore admin shell, bootstrap payload,
 * and short-lived search share endpoints.
 */
class HostHandler
{
    const SEARCH_SHARE_MAX_REQUEST_BYTES = 65536;

    /** @var AdminRuntime|null */
    private $runtime;
    /** @var SearchShareStore|null */
    private $shareStore;
    /** @var string */
    private $assetDirectory;
    /** @var callable|null */
    private $htmlRenderer;
    /** @var string */
    private $assetUrlPrefix;
    /** @var string */
    private $publicDirectory;
    /** @var string */
    private $shellPrefix = '/flowdesk';

    /**
     * @param AdminRuntime|null $runtime
     * @param SearchShareStore|null $shareStore
     * @param string $assetDirectory Explicit asset directory, or empty for automatic resolution.
     * @param callable|null $htmlRenderer
     * @param string $assetUrlPrefix Explicit browser prefix, or empty to infer deckcore/flowdesk.
     * @param string $publicDirectory Host public/document-root directory used for asset detection.
     */
    public function __construct(
        ?AdminRuntime $runtime = null,
        ?SearchShareStore $shareStore = null,
        $assetDirectory = '',
        ?callable $htmlRenderer = null,
        $assetUrlPrefix = '',
        $publicDirectory = ''
    ) {
        $this->runtime = $runtime;
        $this->shareStore = $shareStore;
        $this->assetDirectory = (string)$assetDirectory;
        $this->htmlRenderer = $htmlRenderer;
        $this->assetUrlPrefix = trim((string)$assetUrlPrefix);
        $this->publicDirectory = trim((string)$publicDirectory);
    }

    /**
     * Register host shell & admin API routes onto a framework-agnostic HttpDispatcher.
     *
     * @param HttpDispatcher $dispatcher
     * @param string $shellPrefix
     * @param string $apiPrefix
     * @return void
     */
    public function registerRoutes(HttpDispatcher $dispatcher, $shellPrefix = '/flowdesk', $apiPrefix = '/api/flowdesk/admin')
    {
        $shell = '/' . trim((string)$shellPrefix, '/');
        if ($shell === '/') {
            $shell = '';
        }
        $this->shellPrefix = $shell;
        $api = rtrim((string)$apiPrefix, '/');
        $self = $this;

        $dispatcher->add('GET', $shell === '' ? '/' : $shell, function (RequestContext $req) use ($self) {
            return $self->dispatch('index', $req);
        });
        $dispatcher->add('GET', $shell . '/admin/index', function (RequestContext $req) use ($self) {
            return $self->dispatch('index', $req);
        });
        $dispatcher->add('GET', $shell . '/legacy/index', function (RequestContext $req) use ($self) {
            return $self->dispatch('legacy', $req);
        });
        $dispatcher->add('GET', $shell . '/:module/:resource/:entry', function (RequestContext $req) use ($self) {
            return $self->dispatch('entry', $req);
        });

        $dispatcher->add('GET', $api . '/bootstrap', function (RequestContext $req) use ($self) {
            return $self->dispatch('bootstrap', $req);
        });
        $dispatcher->add('POST', $api . '/shareSearch', function (RequestContext $req) use ($self) {
            return $self->dispatch('saveSearchShare', $req);
        });
        $dispatcher->add('GET', $api . '/shareSearch', function (RequestContext $req) use ($self) {
            return $self->dispatch('loadSearchShare', $req);
        });
    }

    public function dispatch($action, RequestContext $request)
    {
        $action = (string)$action;
        if ($action === 'index') {
            return $this->index($request);
        }
        if ($action === 'entry') {
            return $this->entry($request);
        }
        if ($action === 'legacy') {
            return $this->legacy($request);
        }
        if ($action === 'bootstrap') {
            return $this->bootstrap($request);
        }
        if ($action === 'saveSearchShare') {
            return $this->saveSearchShare($request);
        }
        if ($action === 'loadSearchShare') {
            return $this->loadSearchShare($request);
        }
        return ResponseSpec::json(['ret' => 0, 'msg' => 'Unknown host action: ' . $action, 'content' => null], 404);
    }

    public function index(RequestContext $request)
    {
        $activePath = $this->currentDeckCorePath($request);
        $tab = (string)$request->query('tab', $activePath === '' ? 'flow-app' : '');
        return $this->renderAdmin($this->runtime()->bootstrap($tab, $activePath));
    }

    public function entry(RequestContext $request)
    {
        $module = trim((string)$request->attribute('module', $request->input('module', '')), '/');
        $resource = trim((string)$request->attribute('resource', $request->input('resource', '')), '/');
        $entry = trim((string)$request->attribute('entry', $request->input('entry', 'index')), '/');
        $path = $this->shellPrefix . '/' . $module . '/' . $resource . '/' . ($entry === '' ? 'index' : $entry);
        return $this->renderAdmin($this->runtime()->bootstrap((string)$request->query('tab', ''), $path));
    }

    public function legacy(RequestContext $request)
    {
        return $this->renderAdmin($this->runtime()->bootstrap(
            (string)$request->query('tab', ''),
            (string)$request->query('url', '')
        ));
    }

    public function bootstrap(RequestContext $request)
    {
        return ApiEndpointExecutor::successJson($this->runtime()->bootstrap(
            (string)$request->input('tab', ''),
            (string)$request->input('path', '')
        ));
    }

    public function saveSearchShare(RequestContext $request)
    {
        try {
            $payload = $this->jsonPayload($request, self::SEARCH_SHARE_MAX_REQUEST_BYTES);
        } catch (\InvalidArgumentException $exception) {
            return $this->errorJson('搜索条件缓存请求过大');
        }
        $tabId = isset($payload['tabId']) ? trim((string)$payload['tabId']) : '';
        $route = isset($payload['route']) ? trim((string)$payload['route']) : '';
        if ($tabId === '' || strlen($tabId) > 160 || strlen($route) > 500) {
            return $this->errorJson('缺少 tabId');
        }
        try {
            $saved = $this->searchShareStore()->save($this->shareOwnerKey(), [
                'tabId' => $tabId,
                'route' => $route,
                'filters' => isset($payload['filters']) && is_array($payload['filters']) ? $payload['filters'] : [],
            ]);
        } catch (\Throwable $exception) {
            return $this->errorJson('搜索条件缓存写入失败');
        }
        return ApiEndpointExecutor::successJson($saved);
    }

    public function loadSearchShare(RequestContext $request)
    {
        $token = preg_replace('/[^a-zA-Z0-9]/', '', (string)$request->query('token', ''));
        if ($token === '') {
            return $this->errorJson('缺少分享标识');
        }
        $data = $this->searchShareStore()->load($token);
        if (!$data) {
            return $this->errorJson('分享已失效');
        }
        return ApiEndpointExecutor::successJson([
            'tabId' => isset($data['tabId']) ? (string)$data['tabId'] : '',
            'route' => isset($data['route']) ? (string)$data['route'] : '',
            'filters' => isset($data['filters']) && is_array($data['filters']) ? $data['filters'] : [],
            'expiresAt' => (int)$data['expiresAt'],
        ]);
    }

    public function renderAdmin(array $bootstrap)
    {
        $pageTitle = htmlspecialchars(
            isset($bootstrap['title']) && $bootstrap['title'] !== '' ? (string)$bootstrap['title'] : 'DeckCore',
            ENT_QUOTES,
            'UTF-8'
        );
        $assetVersion = htmlspecialchars(
            DeckCoreAssetVersion::resolve($this->flowDeskAssetDirectory()),
            ENT_QUOTES,
            'UTF-8'
        );
        $bootstrapJson = ScriptJson::encode($bootstrap);

        if ($this->htmlRenderer !== null) {
            $html = (string)call_user_func($this->htmlRenderer, $bootstrap, $pageTitle, $assetVersion, $bootstrapJson);
        } else {
            $html = $this->defaultAdminHtml($pageTitle, $assetVersion, $bootstrapJson);
        }

        return ResponseSpec::html($html, 200, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /** @var array<string,array{mtime:int,files:string[]}> */
    private static $initialChunkCache = [];

    private function defaultAdminHtml($pageTitle, $assetVersion, $bootstrapJson)
    {
        $assetBaseUrl = $this->resolveAssetUrlPrefix();
        $assetBaseUrlHtml = htmlspecialchars($assetBaseUrl, ENT_QUOTES, 'UTF-8');
        $assetEntryJson = ScriptJson::encode($assetBaseUrl . '/flowdesk.es.js?v=' . $assetVersion);
        $preloadTags = $this->initialModulePreloadTags($assetBaseUrl, $assetVersion);
        $bootShellStyles = $this->inlineBootShellStyles();
        $bootShellMarkup = $this->inlineBootShellMarkup();

        return "<!doctype html>\n"
            . "<html lang=\"zh-CN\">\n"
            . "<head>\n"
            . "    <meta charset=\"utf-8\">\n"
            . "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "    <title>{$pageTitle}</title>\n"
            . "    <link rel=\"icon\" href=\"data:,\">\n"
            . $preloadTags
            . "    <link rel=\"stylesheet\" href=\"{$assetBaseUrlHtml}/flowdesk.css?v={$assetVersion}\">\n"
            . $bootShellStyles
            . "</head>\n"
            . "<body>\n"
            . "<script id=\"flowdesk-bootstrap\" type=\"application/json\" data-asset-version=\"{$assetVersion}\">{$bootstrapJson}</script>\n"
            . "<div id=\"flowdesk-admin-root\">{$bootShellMarkup}</div>\n"
            . "<script type=\"module\">\n"
            . "    import { mount } from {$assetEntryJson};\n"
            . "    (function () {\n"
            . "        var root = document.getElementById('flowdesk-admin-root');\n"
            . "        var bootstrapScript = document.getElementById('flowdesk-bootstrap');\n"
            . "        if (!root || !bootstrapScript) {\n"
            . "            return;\n"
            . "        }\n"
            . "        var bootstrap = {};\n"
            . "        try {\n"
            . "            bootstrap = JSON.parse(bootstrapScript.textContent || '{}');\n"
            . "        } catch (error) {\n"
            . "            bootstrap = {};\n"
            . "        }\n"
            . "        window.__FLOWDESK_BOOTSTRAP__ = bootstrap;\n"
            . "        window.username = bootstrap && bootstrap.user && bootstrap.user.username ? bootstrap.user.username : '';\n"
            . "        mount({\n"
            . "            el: root,\n"
            . "            admin: true\n"
            . "        });\n"
            . "    })();\n"
            . "</script>\n"
            . "</body>\n"
            . "</html>\n";
    }

    /**
     * Emit modulepreload hints for the ES entry and its static initial chunks
     * so browsers download main-*.js in parallel with CSS instead of waiting for flowdesk.es.js.
     *
     * @param string $assetBaseUrl
     * @param string $assetVersion
     * @return string
     */
    private function initialModulePreloadTags($assetBaseUrl, $assetVersion)
    {
        $base = rtrim((string)$assetBaseUrl, '/');
        $safeBase = htmlspecialchars($base, ENT_QUOTES, 'UTF-8');
        $tags = "    <link rel=\"modulepreload\" href=\"{$safeBase}/flowdesk.es.js?v={$assetVersion}\">\n";
        foreach ($this->resolveInitialChunkFiles() as $chunkFile) {
            $safeHref = htmlspecialchars($base . '/' . ltrim($chunkFile, '/'), ENT_QUOTES, 'UTF-8');
            $tags .= "    <link rel=\"modulepreload\" href=\"{$safeHref}\">\n";
        }
        return $tags;
    }

    /**
     * Read initial static chunk filenames from assets-manifest.json with per-process mtime cache.
     *
     * @return string[]
     */
    private function resolveInitialChunkFiles()
    {
        $manifestPath = $this->flowDeskAssetDirectory() . '/assets-manifest.json';
        if (!is_file($manifestPath)) {
            return [];
        }
        $mtime = (int)@filemtime($manifestPath);
        if (isset(self::$initialChunkCache[$manifestPath]) && self::$initialChunkCache[$manifestPath]['mtime'] === $mtime) {
            return self::$initialChunkCache[$manifestPath]['files'];
        }
        $raw = @file_get_contents($manifestPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $files = [];
        if (is_array($decoded) && isset($decoded['initialChunks']) && is_array($decoded['initialChunks'])) {
            foreach ($decoded['initialChunks'] as $entry) {
                $file = is_array($entry) && isset($entry['file']) ? trim((string)$entry['file']) : '';
                if ($file !== '' && preg_match('#^chunks/[A-Za-z0-9._/-]+\.js$#', $file) === 1) {
                    $files[] = $file;
                }
            }
        }
        self::$initialChunkCache[$manifestPath] = [
            'mtime' => $mtime,
            'files' => $files,
        ];
        return $files;
    }

    /**
     * Minimal inline shell styles painted before external CSS/JS finish so refresh never flashes blank white.
     *
     * @return string
     */
    private function inlineBootShellStyles()
    {
        return "    <style>\n"
            . "        html, body { margin: 0; height: 100%; background: #f3f5f8; }\n"
            . "        .fd-boot-shell { display: flex; height: 100vh; width: 100vw; overflow: hidden; background: #f3f5f8; }\n"
            . "        .fd-boot-shell__side { width: 216px; flex: 0 0 216px; background: #1e2430; padding: 16px 14px; box-sizing: border-box; }\n"
            . "        .fd-boot-shell__brand { height: 28px; width: 120px; border-radius: 6px; background: rgba(255,255,255,0.12); margin-bottom: 20px; }\n"
            . "        .fd-boot-shell__nav { height: 14px; border-radius: 4px; background: rgba(255,255,255,0.08); margin: 14px 0; }\n"
            . "        .fd-boot-shell__main { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; }\n"
            . "        .fd-boot-shell__tabs { height: 42px; background: #ffffff; border-bottom: 1px solid #e6ebf2; display: flex; align-items: center; gap: 8px; padding: 0 14px; }\n"
            . "        .fd-boot-shell__tab { height: 24px; width: 88px; border-radius: 6px; background: #eef2f6; }\n"
            . "        .fd-boot-shell__body { flex: 1 1 auto; padding: 14px; display: flex; flex-direction: column; gap: 10px; }\n"
            . "        .fd-boot-shell__bar { height: 34px; border-radius: 6px; background: #ffffff; border: 1px solid #e8edf4; }\n"
            . "        .fd-boot-shell__card { flex: 1 1 auto; border-radius: 8px; background: #ffffff; border: 1px solid #e8edf4; padding: 14px; display: flex; flex-direction: column; gap: 12px; }\n"
            . "        .fd-boot-shell__row { height: 22px; border-radius: 4px; background: linear-gradient(90deg, #f1f5f9 25%, #e8eef5 50%, #f1f5f9 75%); background-size: 200% 100%; animation: fdBootShimmer 1.4s ease-in-out infinite; }\n"
            . "        @keyframes fdBootShimmer { 0% { background-position: 100% 0; } 100% { background-position: -100% 0; } }\n"
            . "        @media (max-width: 768px) { .fd-boot-shell__side { display: none; } }\n"
            . "    </style>\n";
    }

    /**
     * Static shell skeleton replaced automatically once Vue mounts into #flowdesk-admin-root.
     *
     * @return string
     */
    private function inlineBootShellMarkup()
    {
        return '<div class="fd-boot-shell" aria-busy="true" aria-label="工作台加载中">'
            . '<div class="fd-boot-shell__side">'
            . '<div class="fd-boot-shell__brand"></div>'
            . '<div class="fd-boot-shell__nav" style="width:78%"></div>'
            . '<div class="fd-boot-shell__nav" style="width:62%"></div>'
            . '<div class="fd-boot-shell__nav" style="width:86%"></div>'
            . '<div class="fd-boot-shell__nav" style="width:70%"></div>'
            . '</div>'
            . '<div class="fd-boot-shell__main">'
            . '<div class="fd-boot-shell__tabs">'
            . '<div class="fd-boot-shell__tab"></div>'
            . '<div class="fd-boot-shell__tab" style="width:72px"></div>'
            . '</div>'
            . '<div class="fd-boot-shell__body">'
            . '<div class="fd-boot-shell__bar"></div>'
            . '<div class="fd-boot-shell__card">'
            . '<div class="fd-boot-shell__row" style="width:96%"></div>'
            . '<div class="fd-boot-shell__row" style="width:92%"></div>'
            . '<div class="fd-boot-shell__row" style="width:98%"></div>'
            . '<div class="fd-boot-shell__row" style="width:88%"></div>'
            . '<div class="fd-boot-shell__row" style="width:94%"></div>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>';
    }

    private function runtime()
    {
        return $this->runtime !== null ? $this->runtime : new AdminRuntime();
    }

    /**
     * Resolve the published asset directory, preferring the current installer
     * target (public/static/deckcore) while retaining legacy FlowDesk installs.
     *
     * @return string
     */
    private function flowDeskAssetDirectory()
    {
        if ($this->assetDirectory !== '') {
            return rtrim($this->assetDirectory, '/\\');
        }
        $publicDirectory = $this->resolvePublicDirectory();
        if ($publicDirectory !== '' && is_dir($publicDirectory . '/static/deckcore')) {
            return $publicDirectory . '/static/deckcore';
        }
        return rtrim(HostRuntime::rootPath(), '/\\') . '/public/static/flowdesk';
    }

    /**
     * Resolve the browser-facing asset base URL. An explicit constructor/config
     * prefix always wins; otherwise the published directory determines the URL.
     *
     * @return string
     */
    private function resolveAssetUrlPrefix()
    {
        $configured = trim($this->assetUrlPrefix);
        if ($configured === '') {
            foreach (['assetUrlPrefix', 'deckcore.assetUrlPrefix', 'flowdesk.assetUrlPrefix'] as $key) {
                $value = HostRuntime::config($key, '');
                if (is_string($value) && trim($value) !== '') {
                    $configured = trim($value);
                    break;
                }
            }
        }
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $inferred = $this->assetUrlPrefixFromDirectory($this->flowDeskAssetDirectory());
        if ($inferred !== '') {
            return $inferred;
        }
        $publicDirectory = $this->resolvePublicDirectory();
        if ($publicDirectory !== '' && is_dir($publicDirectory . '/static/deckcore')) {
            return '/static/deckcore';
        }
        return '/static/flowdesk';
    }

    /**
     * Infer /static/deckcore or /static/flowdesk from a known published path.
     *
     * @param string $directory
     * @return string
     */
    private function assetUrlPrefixFromDirectory($directory)
    {
        $normalized = str_replace('\\', '/', rtrim((string)$directory, '/\\'));
        if (preg_match('#/static/deckcore$#', $normalized) === 1) {
            return '/static/deckcore';
        }
        if (preg_match('#/static/flowdesk$#', $normalized) === 1) {
            return '/static/flowdesk';
        }
        return '';
    }

    /**
     * Resolve the host public/document-root directory used for installer auto-detection.
     *
     * @return string
     */
    private function resolvePublicDirectory()
    {
        $candidates = [];
        if ($this->publicDirectory !== '') {
            $candidates[] = $this->publicDirectory;
        }
        foreach (['publicDir', 'documentRoot', 'deckcore.publicDir', 'flowdesk.publicDir'] as $key) {
            $value = HostRuntime::config($key, '');
            if (is_string($value) && trim($value) !== '') {
                $candidates[] = trim($value);
            }
        }
        if ($this->assetDirectory !== '') {
            $normalized = str_replace('\\', '/', rtrim($this->assetDirectory, '/\\'));
            if (preg_match('#^(.*)/static/(?:deckcore|flowdesk)$#', $normalized, $matches) === 1) {
                $candidates[] = $matches[1];
            }
        }
        $rootPath = rtrim(HostRuntime::rootPath(), '/\\');
        if ($rootPath !== '') {
            $candidates[] = $rootPath . '/public';
        }

        $seen = [];
        foreach ($candidates as $candidate) {
            $candidate = rtrim((string)$candidate, '/\\');
            if ($candidate === '' || isset($seen[$candidate])) {
                continue;
            }
            $seen[$candidate] = true;
            if (is_dir($candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    private function currentDeckCorePath(RequestContext $request)
    {
        $path = '/' . trim($request->path(), '/');
        $shell = $this->shellPrefix;
        $shellRoot = $shell === '' ? '/' : $shell;
        if (
            $path === $shellRoot
            || $path === $shell . '/admin/index'
            || $path === $shell . '/legacy/index'
        ) {
            return '';
        }
        if ($shell === '') {
            return $path;
        }
        return strpos($path, $shell . '/') === 0 ? $path : '';
    }

    private function jsonPayload(RequestContext $request, $maxBytes = 0)
    {
        $raw = $request->rawBody();
        if ((int)$maxBytes > 0 && strlen($raw) > (int)$maxBytes) {
            throw new \InvalidArgumentException('DeckCore JSON payload is too large.');
        }
        if ($request->hasJsonBody()) {
            return $request->json();
        }
        $payload = $request->post();
        if ((int)$maxBytes > 0) {
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded) || strlen($encoded) > (int)$maxBytes) {
                throw new \InvalidArgumentException('DeckCore JSON payload is too large.');
            }
        }
        return $payload;
    }

    private function errorJson($message)
    {
        return ResponseSpec::json(ResponseEnvelope::error((string)$message)->toArray());
    }

    private function searchShareStore()
    {
        if ($this->shareStore !== null) {
            return $this->shareStore;
        }
        $base = HostRuntime::runtimePath(sys_get_temp_dir());
        return new SearchShareStore(rtrim($base, '/\\') . '/flowdesk/search_share');
    }

    private function shareOwnerKey()
    {
        $subject = CurrentSubject::get();
        foreach (['subjectKey', 'aucUsername', 'userName', 'userId'] as $field) {
            if (isset($subject[$field]) && trim((string)$subject[$field]) !== '') {
                return hash('sha256', trim((string)$subject[$field]));
            }
        }
        throw new \RuntimeException('DeckCore authenticated subject is unavailable.');
    }
}
