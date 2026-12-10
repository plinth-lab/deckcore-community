<?php

namespace Plinth\DeckCore\Core\Host;

use Plinth\DeckCore\Core\AI\AiGatewayService;
use Plinth\DeckCore\Core\Access\AccessCatalog;
use Plinth\DeckCore\Core\Access\AccessDecisionService;
use Plinth\DeckCore\Core\Access\DatabaseAccessPolicyRepository;
use Plinth\DeckCore\Core\Access\PermissionInspectorService;
use Plinth\DeckCore\Core\Analytics\AiQueryPlanner;
use Plinth\DeckCore\Core\Analytics\BiQueryExecutor;
use Plinth\DeckCore\Core\Analytics\DatabaseBiDashboardRepository;
use Plinth\DeckCore\Core\Analytics\SemanticCatalog;
use Plinth\DeckCore\Core\Analytics\OpenAiCompatibleLlmProvider;
use Plinth\DeckCore\Core\Audit\AuditLogger;
use Plinth\DeckCore\Core\Audit\DatabaseAuditRepository;
use Plinth\DeckCore\Core\Auth\AuthManager;
use Plinth\DeckCore\Core\Auth\AuthLoginPolicyResolver;
use Plinth\DeckCore\Core\Auth\CompositeAuthAdapter;
use Plinth\DeckCore\Core\Auth\EnterpriseOAuthAdapter;
use Plinth\DeckCore\Core\Auth\OidcAuthAdapter;
use Plinth\DeckCore\Core\Auth\PhpSessionStore;
use Plinth\DeckCore\Core\Auth\AuthAdapterInterface;
use Plinth\DeckCore\Core\Auth\CurrentSubject;
use Plinth\DeckCore\Core\Auth\DatabaseUserRepository;
use Plinth\DeckCore\Core\Auth\LocalAccountAuthAdapter;
use Plinth\DeckCore\Core\Auth\SessionStoreInterface;
use Plinth\DeckCore\Core\Database\ConnectionInterface;
use Plinth\DeckCore\Core\Database\DatabaseCapabilities;
use Plinth\DeckCore\Core\Database\DeckCoreMigrator;
use Plinth\DeckCore\Core\Database\SqlDialect;
use Plinth\DeckCore\Core\Federation\DatabaseFederationNodeRepository;
use Plinth\DeckCore\Core\Federation\FederationHubService;
use Plinth\DeckCore\Core\Http\AiGatewayHandler;
use Plinth\DeckCore\Core\Http\ApprovalWorkflowHandler;
use Plinth\DeckCore\Core\Http\FederationHandler;
use Plinth\DeckCore\Core\Http\AccessHandler;
use Plinth\DeckCore\Core\Http\AuditHandler;
use Plinth\DeckCore\Core\Http\AuthHandler;
use Plinth\DeckCore\Core\Http\UserAdminHandler;
use Plinth\DeckCore\Core\Http\TenantHandler;
use Plinth\DeckCore\Core\Http\BiDashboardHandler;
use Plinth\DeckCore\Core\Http\DeckCoreKernel;
use Plinth\DeckCore\Core\Http\HttpDispatcher;
use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;
use Plinth\DeckCore\Core\Http\ScheduledReportHandler;
use Plinth\DeckCore\Core\License\LicenseManager;
use Plinth\DeckCore\Core\Report\ScheduledReportService;
use Plinth\DeckCore\Core\Tenant\DatabaseTenantRepository;
use Plinth\DeckCore\Core\Tenant\TenantResolver;
use Plinth\DeckCore\Core\Workflow\ApprovalWorkflowService;

/**
 * Zero-framework, 15-minute turnkey starter kit assembling DeckCore's
 * multi-DB migrator, standalone auth, RBAC kernel, and HTTP dispatcher.
 *
 * Framework-specific starters (Laravel\DeckCoreStarter, ThinkPHP8\DeckCoreStarter)
 * wrap this class to wire host bridges and HTTP adapters with minimal boilerplate.
 */
class DeckCoreStarterKit
{
    /** @var ConnectionInterface */
    private $db;
    /** @var DatabaseCapabilities */
    private $capabilities;
    /** @var SqlDialect */
    private $dialect;
    /** @var DeckCoreMigrator */
    private $migrator;
    /** @var DatabaseUserRepository */
    private $users;
    /** @var AuthAdapterInterface */
    private $authAdapter;
    /** @var AuthLoginPolicyResolver|null */
    private $loginPolicy;
    /** @var AccessCatalog */
    private $catalog;
    /** @var DatabaseAccessPolicyRepository */
    private $accessRepo;
    /** @var AccessDecisionService */
    private $decision;
    /** @var PermissionInspectorService */
    private $inspector;
    /** @var DatabaseAuditRepository */
    private $auditRepo;
    /** @var AuditLogger */
    private $auditLogger;
    /** @var SemanticCatalog */
    private $biCatalog;

    /** @var AiQueryPlanner */
    private $biPlanner;

    /** @var BiQueryExecutor */
    private $biExecutor;

    /** @var DatabaseBiDashboardRepository */
    private $biRepo;

    /** @var DatabaseTenantRepository */
    private $tenantRepo;

    /** @var TenantResolver */
    private $tenantResolver;

    /** @var DeckCoreKernel */
    private $kernel;
    private $federationRepo;
    private $federationHub;
    /** @var string */
    private $nodeKey;
    /** @var LicenseManager|null */
    private $licenseManager;
    /** @var string */
    private $licenseFile;
    /** @var string */
    private $licenseInstanceId;

    /**
     * @param ConnectionInterface $db
     * @param array $options Optional keys:
     *   - nodeKey (string, default 'default')
     *   - tablePrefix (string, default '')
     *   - capabilityConfig (array: driver/engine, version, overrides)
     *   - writeGuardOptions (array): trustedOrigins, requireCsrfToken and enforceFormCsrf
     *   - auditRetention (array): minRetentionDays and legalHoldUntil; clear holds before bulk pruning
     *   - sessionStore (SessionStoreInterface|null)
     *   - catalog (AccessCatalog|null)
     *   - autoMigrate (bool, default false)
     *   - mountStandardHost (bool, default true)
     *   - mountFederationApi (bool, default true)
     *   - mountAccessApi (bool, default true)
     *   - mountUserAdminApi (bool, default true)
     *   - mountAuditApi (bool, default true)
     *   - userAdminAuthorizer (callable|null)
     *   - authAdapter (AuthAdapterInterface|callable): instance or factory ($users, $sessionStore, $routeAuthorizer)
     *   - loginPolicy (AuthLoginPolicyResolver|array|null): ordered login methods by host
     *   - authProviders (array): local => true|LocalAccountAuthAdapter, feishu/oidc => array|OidcAuthAdapter,
     *     wecom/dingtalk => array|EnterpriseOAuthAdapter, external => AuthAdapterInterface;
     *     used only when authAdapter is absent
     *   - defaultProvider (string, default first authProviders key)
     *   - federationAuthorizer (callable|null): (user, path, method, scope, nodeKey), must return true
     *   - authHandlerOptions (array): loginPath, feishuAppId, federationSpoke
     *   - federationSpoke (array): overrides authHandlerOptions.federationSpoke
     *   - standardHostOptions (array): auth defaults to an AuthHandler sharing sessionStore
     *   - registerAuthManager (bool, default true)
     *   - legacyFallbackAuthorizer (callable|null)
     *   - manageAuthorizer (callable|null)
     *   - authOptions (array)
     *   - biCatalog (SemanticCatalog|null, default new SemanticCatalog())
     *   - biLlmProvider (callable|null, default null): receives one planner payload array
     *   - biLlmConfig (array): OpenAI-compatible config, used only when biLlmProvider is absent
     *   - biQueryConnection (ConnectionInterface|null, default $db): preferably read-only
     *   - biPlannerOptions (array, default []): defaultLimit, maxLimit, maxRepairAttempts
     *   - biExecutorOptions (array, default []): defaultLimit, maxLimit, allowRawSql
     *   - biAuthorizer (callable|null, default null): ($subject, $capability, $request, $node)
     *     must return true to allow; null delegates to the C2 decision service
     *   - mountBiApi (bool, default true): explicitly false disables the fourteen BI routes
     *   - tenantResolverOptions (array, default []): host/subdomain/header selector and membership options
     *   - tenantAuthorizer (callable|null, default null): ($subject, $capability, $authorityNode, $request)
     *     must return true to allow platform management; null delegates to the C2 decision service
     *   - mountTenantApi (bool, default true): explicitly false disables the eight tenant routes
     *   - aiGatewayService (AiGatewayService|null): supplied service enables the AI gateway routes
     *   - mountAiGatewayApi (bool, default true when aiGatewayService is supplied)
     *   - approvalWorkflowService (ApprovalWorkflowService|null): supplied service enables approval routes
     *   - mountApprovalWorkflowApi (bool, default true when approvalWorkflowService is supplied)
     *   - scheduledReportService (ScheduledReportService|null): supplied service enables report routes
     *   - mountScheduledReportApi (bool, default true when scheduledReportService is supplied)
     *   - licensePublicKey (string|null): Ed25519 public key used by offline commercial license checks
     *   - licenseFile (string|null): DC1 license file exposed to CopilotHandler-compatible token sources
     *   - licenseInstanceId (string|null): trusted runtime instance ID bound into the default license context
     */
    public function __construct(ConnectionInterface $db, array $options = [])
    {
        $this->db = $db;
        $this->nodeKey = isset($options['nodeKey']) && trim((string)$options['nodeKey']) !== ''
            ? trim((string)$options['nodeKey'])
            : 'default';
        $prefix = array_key_exists('tablePrefix', $options)
            ? trim((string)$options['tablePrefix'])
            : DeckCoreMigrator::DEFAULT_TABLE_PREFIX;
        if ($prefix !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,23}$/', $prefix) !== 1) {
            throw new \InvalidArgumentException('Invalid DeckCoreStarterKit tablePrefix (max 24 chars).');
        }

        $licensePublicKey = array_key_exists('licensePublicKey', $options) ? $options['licensePublicKey'] : '';
        $this->licenseFile = array_key_exists('licenseFile', $options) ? $options['licenseFile'] : '';
        $this->licenseInstanceId = array_key_exists('licenseInstanceId', $options)
            ? $options['licenseInstanceId']
            : '';
        if ((!is_string($licensePublicKey) && $licensePublicKey !== null)
            || (!is_string($this->licenseFile) && $this->licenseFile !== null)
            || (!is_string($this->licenseInstanceId) && $this->licenseInstanceId !== null)
        ) {
            throw new \InvalidArgumentException('License options must be strings or null.');
        }
        $licensePublicKey = trim((string) $licensePublicKey);
        $this->licenseFile = trim((string) $this->licenseFile);
        $this->licenseInstanceId = trim((string) $this->licenseInstanceId);
        if ($licensePublicKey === '' && ($this->licenseFile !== '' || $this->licenseInstanceId !== '')) {
            throw new \InvalidArgumentException(
                'licensePublicKey is required when licenseFile or licenseInstanceId is configured.'
            );
        }
        $this->licenseManager = null;
        if ($licensePublicKey !== '') {
            $licenseContext = [];
            if ($this->licenseInstanceId !== '') {
                $licenseContext['instance_id'] = $this->licenseInstanceId;
            }
            $this->licenseManager = new LicenseManager($licensePublicKey, $licenseContext);
        }

        $capConfig = isset($options['capabilityConfig']) && is_array($options['capabilityConfig'])
            ? $options['capabilityConfig']
            : [];
        $this->capabilities = DatabaseCapabilities::detect($db, $capConfig);
        $this->dialect = new SqlDialect($this->capabilities);
        $this->migrator = new DeckCoreMigrator($db, $this->capabilities, [
            'tablePrefix' => $prefix,
        ]);

        if (!empty($options['autoMigrate'])) {
            $this->migrator->migrate();
        }

        $this->users = new DatabaseUserRepository($db, $prefix . 'user');
        $this->catalog = (isset($options['catalog']) && $options['catalog'] instanceof AccessCatalog)
            ? $options['catalog']
            : new AccessCatalog();
        $this->accessRepo = new DatabaseAccessPolicyRepository(
            $db,
            $prefix . 'role_policy',
            $prefix . 'subject_access'
        );
        $legacyFallback = isset($options['legacyFallbackAuthorizer'])
            && is_callable($options['legacyFallbackAuthorizer'])
            ? $options['legacyFallbackAuthorizer']
            : null;
        $this->decision = new AccessDecisionService($this->accessRepo, $this->catalog, $legacyFallback);
        if (class_exists(DatabaseFederationNodeRepository::class) && class_exists(FederationHubService::class)) {
            $this->federationRepo = new DatabaseFederationNodeRepository($db, $prefix . 'federation_node');
            $this->federationHub = new FederationHubService($this->federationRepo, $this->decision);
        }
        $this->inspector = new PermissionInspectorService($this->accessRepo, $this->catalog, $this->decision);
        $this->auditRepo = new DatabaseAuditRepository($db, $prefix . 'audit_log');
        $this->auditLogger = new AuditLogger($this->auditRepo, null, null, $this->nodeKey);
        if (class_exists(DatabaseTenantRepository::class) && class_exists(TenantResolver::class)) {
            $tenantResolverOptions = isset($options['tenantResolverOptions']) && is_array($options['tenantResolverOptions'])
                ? $options['tenantResolverOptions']
                : [];
            $this->tenantRepo = new DatabaseTenantRepository(
                $db,
                $prefix . 'tenant',
                $prefix . 'tenant_member'
            );
            $this->tenantResolver = new TenantResolver($this->tenantRepo, $tenantResolverOptions);
        }

        if (class_exists(SemanticCatalog::class) && class_exists(DatabaseBiDashboardRepository::class)) {
            $this->biCatalog = isset($options['biCatalog']) && $options['biCatalog'] instanceof SemanticCatalog
                ? $options['biCatalog']
                : new SemanticCatalog();
            $biLlmProvider = isset($options['biLlmProvider']) && is_callable($options['biLlmProvider'])
                ? $options['biLlmProvider']
                : null;
            if (!array_key_exists('biLlmProvider', $options) && !empty($options['biLlmConfig'])
                && is_array($options['biLlmConfig']) && class_exists(OpenAiCompatibleLlmProvider::class)) {
                $biLlmProvider = new OpenAiCompatibleLlmProvider($options['biLlmConfig']);
            }
            $biQueryDb = isset($options['biQueryConnection'])
                && $options['biQueryConnection'] instanceof ConnectionInterface
                ? $options['biQueryConnection']
                : $this->db;
            $biPlannerOptions = isset($options['biPlannerOptions']) && is_array($options['biPlannerOptions'])
                ? $options['biPlannerOptions']
                : [];
            $biExecutorOptions = isset($options['biExecutorOptions']) && is_array($options['biExecutorOptions'])
                ? $options['biExecutorOptions']
                : [];
            $this->biRepo = new DatabaseBiDashboardRepository(
                $db,
                $prefix . 'bi_dataset',
                $prefix . 'bi_dashboard',
                $prefix . 'bi_share'
            );
            $biCapabilities = $biQueryDb === $this->db
                ? $this->capabilities
                : DatabaseCapabilities::detect($biQueryDb);
            $this->biPlanner = new AiQueryPlanner(
                $this->biCatalog,
                $biLlmProvider,
                $biPlannerOptions,
                $biCapabilities
            );
            $this->biExecutor = new BiQueryExecutor(
                $biQueryDb,
                $this->biCatalog,
                $this->biPlanner,
                $biExecutorOptions
            );
        }

        $sessionStore = (isset($options['sessionStore']) && $options['sessionStore'] instanceof SessionStoreInterface)
            ? $options['sessionStore']
            : new PhpSessionStore();
        $loginPolicy = $options['loginPolicy'] ?? null;
        if (is_array($loginPolicy)) {
            $loginPolicy = new AuthLoginPolicyResolver($loginPolicy);
        }
        if ($loginPolicy !== null && !$loginPolicy instanceof AuthLoginPolicyResolver) {
            throw new \InvalidArgumentException('loginPolicy must be an AuthLoginPolicyResolver, array or null.');
        }
        $this->loginPolicy = $loginPolicy;
        $authHandlerOptions = $options['authHandlerOptions'] ?? [];
        if (!is_array($authHandlerOptions)) {
            throw new \InvalidArgumentException('authHandlerOptions must be an array.');
        }
        if (array_key_exists('federationSpoke', $options)) {
            $authHandlerOptions['federationSpoke'] = $options['federationSpoke'];
        }
        $decision = $this->decision;
        $nodeKey = $this->nodeKey;
        $routeAuthorizer = function (array $user, $path, $method) use ($decision, $nodeKey) {
            $subjectKey = isset($user['username']) ? (string)$user['username'] : '';
            if ($subjectKey === '') {
                return false;
            }
            return $decision->authorizeRoute($subjectKey, (string)$path, (string)$method, $nodeKey);
        };
        $authOptions = isset($options['authOptions']) && is_array($options['authOptions'])
            ? $options['authOptions']
            : [];
        $authAdapter = array_key_exists('authAdapter', $options) ? $options['authAdapter'] : null;
        if (!array_key_exists('authAdapter', $options) && !empty($options['authProviders'])) {
            if (!is_array($options['authProviders'])) {
                throw new \InvalidArgumentException('authProviders must be an array.');
            }
            // One store keeps provider selection, callback state and federation identity in the same session.
            $sessionStore = $sessionStore !== null ? $sessionStore : new PhpSessionStore();
            $providers = $this->buildAuthProviders(
                $options['authProviders'],
                $sessionStore,
                $routeAuthorizer,
                $authOptions
            );
            $authAdapter = new CompositeAuthAdapter(
                $providers,
                $sessionStore,
                $options['defaultProvider'] ?? '',
                $this->users,
                $options['federationAuthorizer'] ?? null
            );
        }
        if ($authAdapter === null) {
            $authAdapter = new LocalAccountAuthAdapter($this->users, $sessionStore, $routeAuthorizer, $authOptions);
        } elseif (!$authAdapter instanceof AuthAdapterInterface && is_callable($authAdapter)) {
            $authAdapter = $authAdapter($this->users, $sessionStore, $routeAuthorizer);
        }
        if (!$authAdapter instanceof AuthAdapterInterface) {
            throw new \InvalidArgumentException(
                'authAdapter must be an AuthAdapterInterface or a factory returning one.'
            );
        }
        $this->authAdapter = $authAdapter;

        if (!array_key_exists('registerAuthManager', $options) || !empty($options['registerAuthManager'])) {
            AuthManager::setAdapter($this->authAdapter);
        }

        $this->kernel = new DeckCoreKernel();

        if (!array_key_exists('mountStandardHost', $options) || !empty($options['mountStandardHost'])) {
            $stdHostOpts = isset($options['standardHostOptions']) && is_array($options['standardHostOptions'])
                ? $options['standardHostOptions']
                : [];
            if (!array_key_exists('auth', $stdHostOpts)) {
                $authHandlerOptions['writeGuardOptions'] = $options['writeGuardOptions'] ?? [];
                $stdHostOpts['auth'] = new AuthHandler($sessionStore, $this->loginPolicy, $authHandlerOptions);
            }
            $this->kernel->mountStandardHost($stdHostOpts);
        }
        if (!array_key_exists('mountAccessApi', $options) || !empty($options['mountAccessApi'])) {
            $this->catalog->registerCapabilityGroup('access', '权限管理', ['access:view', 'access:manage']);
            $manageAuthorizer = isset($options['manageAuthorizer']) && is_callable($options['manageAuthorizer'])
                ? $options['manageAuthorizer']
                : null;
            $this->kernel->mount(new AccessHandler(
                $this->accessRepo,
                $this->catalog,
                $this->decision,
                $this->inspector,
                $manageAuthorizer,
                null,
                $this->auditLogger,
                $this->nodeKey,
                $sessionStore,
                $options['writeGuardOptions'] ?? [],
                $this->db
            ));
        }
        if (!array_key_exists('mountUserAdminApi', $options) || !empty($options['mountUserAdminApi'])) {
            $this->catalog->registerCapabilityGroup('users', '账号管理', ['users:manage']);
            $userAdminAuthorizer = isset($options['userAdminAuthorizer'])
                && is_callable($options['userAdminAuthorizer'])
                ? $options['userAdminAuthorizer']
                : null;
            $this->kernel->mount(new UserAdminHandler(
                $this->users,
                $this->decision,
                $this->auditLogger,
                $userAdminAuthorizer,
                null,
                $this->nodeKey,
                $sessionStore,
                $options['writeGuardOptions'] ?? []
            ));
        }
        if (
            $this->federationRepo !== null
            && $this->federationHub !== null
            && class_exists(FederationHandler::class)
            && (!array_key_exists('mountFederationApi', $options) || !empty($options['mountFederationApi']))
        ) {
            $this->catalog->registerCapabilityGroup('federation', '联邦管理', ['federation:manage']);
            $this->kernel->mount(new FederationHandler(
                $this->federationRepo,
                $this->federationHub,
                $this->decision,
                null,
                $this->nodeKey,
                $this->auditLogger,
                $sessionStore,
                $options['writeGuardOptions'] ?? []
            ));
        }
        if (
            $this->biRepo !== null
            && $this->biCatalog !== null
            && $this->biExecutor !== null
            && class_exists(BiDashboardHandler::class)
            && (!array_key_exists('mountBiApi', $options) || $options['mountBiApi'] !== false)
        ) {
            $this->catalog->registerCapabilityGroup('bi', '数据分析', ['bi:view', 'bi:query', 'bi:manage', 'bi:share']);
            $biAuthorizer = isset($options['biAuthorizer']) && is_callable($options['biAuthorizer'])
                ? $options['biAuthorizer']
                : null;
            $this->kernel->mount(new BiDashboardHandler(
                $this->biRepo,
                $this->biCatalog,
                $this->biExecutor,
                $this->decision,
                $this->auditLogger,
                $biAuthorizer,
                null,
                $this->nodeKey,
                $this->db,
                $sessionStore,
                $options['writeGuardOptions'] ?? []
            ));
        }
        if (
            $this->tenantRepo !== null
            && $this->tenantResolver !== null
            && class_exists(TenantHandler::class)
            && (!array_key_exists('mountTenantApi', $options) || $options['mountTenantApi'] !== false)
        ) {
            // Capability groups contain fully qualified names; the handler checks tenant:manage.
            $this->catalog->registerCapabilityGroup('tenant', '租户管理', ['tenant:manage']);
            $tenantAuthorizer = isset($options['tenantAuthorizer']) && is_callable($options['tenantAuthorizer'])
                ? $options['tenantAuthorizer']
                : null;
            $this->kernel->mount(new TenantHandler(
                $this->tenantRepo,
                $this->tenantResolver,
                $this->decision,
                $this->auditLogger,
                $tenantAuthorizer,
                null,
                $this->nodeKey,
                $sessionStore,
                $options['writeGuardOptions'] ?? []
            ));
        }
        if (!array_key_exists('mountAuditApi', $options) || !empty($options['mountAuditApi'])) {
            $this->catalog->registerCapabilityGroup('audit', '审计中心', ['audit:view', 'audit:export', 'audit:purge']);
            $auditAuthorizer = isset($options['auditAuthorizer']) && is_callable($options['auditAuthorizer'])
                ? $options['auditAuthorizer']
                : null;
            $this->kernel->mount(new AuditHandler(
                $this->auditRepo,
                $this->decision,
                $auditAuthorizer,
                null,
                $this->nodeKey,
                $sessionStore,
                $options['writeGuardOptions'] ?? [],
                $options['auditRetention'] ?? []
            ));
        }

        $aiGatewayService = array_key_exists('aiGatewayService', $options)
            ? $options['aiGatewayService']
            : null;
        if ($aiGatewayService !== null && !$aiGatewayService instanceof AiGatewayService) {
            throw new \InvalidArgumentException('aiGatewayService must be an AiGatewayService or null.');
        }
        if ($aiGatewayService instanceof AiGatewayService
            && (!array_key_exists('mountAiGatewayApi', $options)
                || $options['mountAiGatewayApi'] !== false)
        ) {
            $this->kernel->mount(new AiGatewayHandler(
                $aiGatewayService,
                $sessionStore,
                $options['writeGuardOptions'] ?? []
            ));
        }

        $approvalWorkflowService = array_key_exists('approvalWorkflowService', $options)
            ? $options['approvalWorkflowService']
            : null;
        if ($approvalWorkflowService !== null && !$approvalWorkflowService instanceof ApprovalWorkflowService) {
            throw new \InvalidArgumentException(
                'approvalWorkflowService must be an ApprovalWorkflowService or null.'
            );
        }
        if ($approvalWorkflowService instanceof ApprovalWorkflowService
            && (!array_key_exists('mountApprovalWorkflowApi', $options)
                || $options['mountApprovalWorkflowApi'] !== false)
        ) {
            $this->kernel->mount(new ApprovalWorkflowHandler(
                $approvalWorkflowService,
                $sessionStore,
                $options['writeGuardOptions'] ?? []
            ));
        }

        $scheduledReportService = array_key_exists('scheduledReportService', $options)
            ? $options['scheduledReportService']
            : null;
        if ($scheduledReportService !== null && !$scheduledReportService instanceof ScheduledReportService) {
            throw new \InvalidArgumentException(
                'scheduledReportService must be a ScheduledReportService or null.'
            );
        }
        if ($scheduledReportService instanceof ScheduledReportService
            && (!array_key_exists('mountScheduledReportApi', $options)
                || $options['mountScheduledReportApi'] !== false)
        ) {
            $this->kernel->mount(new ScheduledReportHandler(
                $scheduledReportService,
                $sessionStore,
                $options['writeGuardOptions'] ?? []
            ));
        }
    }

    /**
     * Run built-in migrations idempotently and return migration report.
     *
     * @param array $only
     * @return array
     */
    public function migrate(array $only = [])
    {
        return $this->migrator->migrate($only);
    }

    /**
     * One-click idempotent bootstrap for an initial super-admin role and account.
     *
     * Verifies that the resulting account actually holds effective super-admin privileges.
     * If an existing role/user/access conflicts (e.g. disabled role or non-admin binding),
     * throws RuntimeException unless $profile['repairExisting'] is explicitly true.
     *
     * @param string $username
     * @param string $password Plaintext password (only used when creating a new user)
     * @param array $profile Optional keys: nickname, email, roleKey, roleName, repairExisting (bool)
     * @return array{user:array,role:array,access:array,createdUser:bool}
     */
    public function bootstrapAdmin($username, $password, array $profile = [])
    {
        $username = trim((string)$username);
        if ($username === '') {
            throw new \InvalidArgumentException('bootstrapAdmin requires a non-empty username.');
        }
        $roleKey = isset($profile['roleKey']) && trim((string)$profile['roleKey']) !== ''
            ? trim((string)$profile['roleKey'])
            : 'super_admin';
        $roleName = isset($profile['roleName']) && trim((string)$profile['roleName']) !== ''
            ? trim((string)$profile['roleName'])
            : '超级管理员';
        $repair = !empty($profile['repairExisting']);
        $changes = [];

        $role = $this->accessRepo->findRole($roleKey, $this->nodeKey);
        if ($role === null) {
            $changes[] = 'role_created';
            $role = $this->accessRepo->saveRole([
                'role_key' => $roleKey,
                'role_name' => $roleName,
                'description' => 'DeckCore built-in super administrator',
                'permissions' => ['*'],
                'status' => 1,
                'updated_by' => 'system_bootstrap',
            ], $this->nodeKey);
        } elseif ((int)$role['status'] !== 1 || !in_array('*', $role['permissions'], true)) {
            if (!$repair) {
                throw new \RuntimeException(
                    'bootstrapAdmin conflict: role "' . $roleKey
                    . '" already exists but is disabled or lacks "*" permission (pass repairExisting=true to repair).'
                );
            }
            $changes[] = 'role_repaired';
            $mergedPerms = array_values(array_unique(array_merge($role['permissions'], ['*'])));
            $role = $this->accessRepo->saveRole([
                'role_key' => $roleKey,
                'role_name' => $role['role_name'] !== '' ? $role['role_name'] : $roleName,
                'description' => $role['description'],
                'permissions' => $mergedPerms,
                'status' => 1,
                'updated_by' => 'system_bootstrap',
            ], $this->nodeKey);
        }

        $createdUser = false;
        $user = $this->users->findByUsername($username);
        if ($user === null) {
            if ((string)$password === '') {
                throw new \InvalidArgumentException('bootstrapAdmin requires a non-empty password for a new account.');
            }
            $user = $this->users->createUser([
                'username' => $username,
                'nickname' => isset($profile['nickname']) && trim((string)$profile['nickname']) !== ''
                    ? trim((string)$profile['nickname'])
                    : $username,
                'email' => isset($profile['email']) ? trim((string)$profile['email']) : '',
                'password' => (string)$password,
                'status' => 1,
                'roles' => [$roleKey],
            ]);
            $createdUser = true;
            $changes[] = 'user_created';
        } elseif ((int)(isset($user['status']) ? $user['status'] : 0) !== 1) {
            throw new \RuntimeException('bootstrapAdmin conflict: existing user "' . $username . '" is disabled.');
        }

        $access = $this->accessRepo->findSubjectAccess($username, $this->nodeKey);
        if ($access === null) {
            $changes[] = 'access_created';
            $access = $this->accessRepo->saveSubjectAccess($username, [
                'auth_mode' => 'flowdesk',
                'roles' => [$roleKey],
                'extra_grants' => [],
                'extra_denies' => [],
                'data_scope' => [],
                'updated_by' => 'system_bootstrap',
            ], $this->nodeKey);
        } elseif (!$this->decision->can($username, 'access:manage', $this->nodeKey)) {
            if (!$repair) {
                throw new \RuntimeException(
                    'bootstrapAdmin conflict: existing access binding for "' . $username
                    . '" does not grant access:manage (pass repairExisting=true to merge).'
                );
            }
            $changes[] = 'access_repaired';
            $mergedRoles = array_values(array_unique(array_merge($access['roles'], [$roleKey])));
            $filteredDenies = [];
            foreach ($access['extra_denies'] as $d) {
                if ($d !== '*' && $d !== 'access:*' && $d !== 'access:manage' && $d !== '*:manage') {
                    $filteredDenies[] = $d;
                }
            }
            $access = $this->accessRepo->saveSubjectAccess($username, [
                'auth_mode' => 'flowdesk',
                'roles' => $mergedRoles,
                'extra_grants' => $access['extra_grants'],
                'extra_denies' => $filteredDenies,
                'data_scope' => $access['data_scope'],
                'updated_by' => 'system_bootstrap',
            ], $this->nodeKey);
        }

        if ($changes !== []) {
            // Bootstrap may run after only the auth/access migrations; an absent audit table
            // must not leave a usable admin account reported as a failed initialization.
            try {
                $this->auditLogger->recordSuccess('auth', 'bootstrap_admin', [
                    'operator_key' => 'system_bootstrap',
                    'target_type' => 'user',
                    'target_id' => $username,
                    'meta' => ['role_key' => $roleKey, 'changes' => $changes],
                ]);
            } catch (\Throwable $e) {
                // This one-time recovery path is fail-safe; normal API audit failures propagate.
            }
        }

        return [
            'user' => $user,
            'role' => $role,
            'access' => $access,
            'createdUser' => $createdUser,
        ];
    }

    /**
     * Dispatch a framework-agnostic RequestContext through DeckCoreKernel,
     * scoping AuthManager to this starter instance for the duration of the request.
     *
     * @param RequestContext $request
     * @return ResponseSpec
     */
    public function handle(RequestContext $request)
    {
        $prevAdapter = AuthManager::getAdapter();
        AuthManager::setAdapter($this->authAdapter);
        try {
            return $this->kernel->handle($request);
        } finally {
            if ($prevAdapter !== null) {
                AuthManager::setAdapter($prevAdapter);
            } else {
                AuthManager::clear();
            }
        }
    }

    /**
     * Return the shared dispatcher so hosts can register business routes directly.
     *
     * @return HttpDispatcher
     */
    public function dispatcher(): HttpDispatcher
    {
        return $this->kernel()->dispatcher();
    }

    /** @return ConnectionInterface */
    public function db()
    {
        return $this->db;
    }

    /** @return DatabaseCapabilities */
    public function capabilities()
    {
        return $this->capabilities;
    }

    /** @return SqlDialect */
    public function dialect()
    {
        return $this->dialect;
    }

    /** @return DeckCoreMigrator */
    public function migrator()
    {
        return $this->migrator;
    }

    /** @return DatabaseUserRepository */
    public function users()
    {
        return $this->users;
    }

    /** @return AuthAdapterInterface */
    public function authAdapter()
    {
        return $this->authAdapter;
    }

    /**
     * Return the configured offline commercial-license enforcer.
     *
     * Hosts and optional commercial handlers such as CopilotHandler receive this exact instance so
     * license verification, module gates, and instance binding share one security boundary.
     *
     * @return LicenseManager|null Null when no public key was configured.
     */
    public function licenseManager()
    {
        return $this->licenseManager;
    }

    /**
     * Build a CopilotHandler-compatible token source for the configured license file.
     *
     * The callback fails closed by returning null for a missing, unreadable, empty, or oversized file.
     * It reads the token at request time so operators can rotate a license without rebuilding the kit.
     *
     * @return callable|null Null when no license file was configured.
     */
    public function licenseTokenSource()
    {
        if ($this->licenseFile === '') {
            return null;
        }
        $licenseFile = $this->licenseFile;

        return function ($request = null) use ($licenseFile) {
            if (!is_file($licenseFile) || !is_readable($licenseFile)) {
                return null;
            }
            $token = @file_get_contents(
                $licenseFile,
                false,
                null,
                0,
                LicenseManager::MAX_TOKEN_BYTES + 1
            );
            if (!is_string($token) || strlen($token) > LicenseManager::MAX_TOKEN_BYTES) {
                return null;
            }
            $token = trim($token);
            return $token === '' ? null : $token;
        };
    }

    /**
     * Assemble named providers with the starter's directory and route authorization boundary.
     *
     * @param array $configs Provider instances or built-in configuration arrays.
     * @param SessionStoreInterface $sessionStore Shared host session.
     * @param callable $routeAuthorizer Local C2 route decision callback.
     * @param array $authOptions Local password/session options.
     * @return array<string,AuthAdapterInterface> Validated providers in registration order.
     * @throws \InvalidArgumentException When a provider configuration is unsupported.
     */
    private function buildAuthProviders(
        array $configs,
        SessionStoreInterface $sessionStore,
        callable $routeAuthorizer,
        array $authOptions
    ) {
        $providers = [];
        foreach ($configs as $name => $config) {
            if ($name === 'local' && $config === true) {
                $config = new LocalAccountAuthAdapter($this->users, $sessionStore, $routeAuthorizer, $authOptions);
            } elseif ($name === 'feishu' && is_array($config)) {
                $config = OidcAuthAdapter::feishu($config, $sessionStore, $this->users, $routeAuthorizer);
            } elseif ($name === 'oidc' && is_array($config)) {
                $config = new OidcAuthAdapter($config, $sessionStore, $this->users, $routeAuthorizer);
            } elseif (in_array($name, ['wecom', 'dingtalk'], true) && is_array($config)) {
                $httpClient = isset($config['httpClient']) && is_callable($config['httpClient'])
                    ? $config['httpClient']
                    : null;
                $clock = isset($config['clock']) && is_callable($config['clock']) ? $config['clock'] : null;
                unset($config['httpClient'], $config['clock']);
                $config['provider'] = $name;
                if (!array_key_exists('authorizer', $config)) {
                    $config['authorizer'] = $routeAuthorizer;
                }
                $config = new EnterpriseOAuthAdapter($config, $sessionStore, $httpClient, $clock);
            }
            $valid = ($name === 'local' && $config instanceof LocalAccountAuthAdapter)
                || (in_array($name, ['feishu', 'oidc'], true) && $config instanceof OidcAuthAdapter)
                || (in_array($name, ['wecom', 'dingtalk'], true) && $config instanceof EnterpriseOAuthAdapter)
                || ($name === 'external' && $config instanceof AuthAdapterInterface);
            if (!$valid) {
                throw new \InvalidArgumentException('Unsupported authentication provider configuration.');
            }
            $providers[$name] = $config;
        }
        return $providers;
    }

    /**
     * Return the optional host login policy shared with the default AuthHandler.
     *
     * @return AuthLoginPolicyResolver|null Null preserves the legacy unrestricted login behavior.
     */
    public function loginPolicy(): ?AuthLoginPolicyResolver
    {
        return $this->loginPolicy;
    }

    /** @return AccessCatalog */
    public function catalog()
    {
        return $this->catalog;
    }

    /** @return DatabaseAccessPolicyRepository */
    public function accessRepository()
    {
        return $this->accessRepo;
    }

    /** @return AccessDecisionService */
    public function decision()
    {
        return $this->decision;
    }

    /** @return PermissionInspectorService */
    public function inspector()
    {
        return $this->inspector;
    }

    /** @return DatabaseAuditRepository */
    public function auditRepository()
    {
        return $this->auditRepo;
    }

    /** @return AuditLogger */
    public function auditLogger()
    {
        return $this->auditLogger;
    }

    /** @return DatabaseFederationNodeRepository */
    public function federationRepository()
    {
        return $this->federationRepo;
    }

    /** @return FederationHubService */
    public function federationHub()
    {
        return $this->federationHub;
    }

    /**
     * Return the code-defined BI semantic catalog.
     *
     * @return SemanticCatalog
     */
    public function biCatalog(): SemanticCatalog
    {
        return $this->biCatalog;
    }

    /**
     * Return the BI planner with the configured model provider and repair budget.
     *
     * @return AiQueryPlanner
     */
    public function biPlanner(): AiQueryPlanner
    {
        return $this->biPlanner;
    }

    /**
     * Return the executor using the configured analytics connection and limits.
     *
     * @return BiQueryExecutor
     */
    public function biExecutor(): BiQueryExecutor
    {
        return $this->biExecutor;
    }

    /**
     * Return BI persistence on the primary connection and prefixed tables.
     *
     * @return DatabaseBiDashboardRepository
     */
    public function biRepository(): DatabaseBiDashboardRepository
    {
        return $this->biRepo;
    }

    /**
     * Return tenant and membership persistence on the primary connection and prefixed tables.
     *
     * @return DatabaseTenantRepository
     */
    public function tenantRepository(): DatabaseTenantRepository
    {
        return $this->tenantRepo;
    }

    /**
     * Return the configured resolver; hosts install its middleware after authentication.
     *
     * @return TenantResolver
     */
    public function tenantResolver(): TenantResolver
    {
        return $this->tenantResolver;
    }

    /** @return DeckCoreKernel */
    public function kernel()
    {
        return $this->kernel;
    }
}
