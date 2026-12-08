<?php

namespace Plinth\DeckCore\Core\Resource;

use Plinth\DeckCore\Core\DeckCore;
use Plinth\DeckCore\Core\Page\PageSchema;
use Plinth\DeckCore\Core\Runtime\HostRuntime;

/**
 * TP5 资源的唯一地址声明。
 * 同一对象生成菜单、DeckCore API、Controller 路由和旧 AUC 权限映射，避免四处重复字符串。
 */
class ResourceDefinition
{
    private $id;
    private $name;
    private $icon;
    private $routeKey;
    private $groupId;
    private $groupName;
    private $groupIcon;
    private $sectionId = '';
    private $sectionName = '';
    private $sectionIcon = '';
    private $module = 'app';
    private $resource;
    private $legacyCompatibility;
    private $controller = '';
    private $routes = [];
    private $defaultsApplied = false;
    private $standardRouteMode = '';
    private $standardRouteExport = false;
    private $formSupportPermission = null;
    private $formSupportUpload = false;
    private $formSupportInlineEdit = false;
    private $formExtensionPermission = null;
    private $contentType = 'schema';
    private $customPageKey = '';
    private $submittedActions;
    private $featureModule = '';
    private $explicitFeatureKey = '';
    private $featureInUse;
    private $featurePermissionFields = [];
    private $fieldPolicy = '';
    private $dataScope = [];
    /** @var string */
    private $controllerBaseClass = '';
    /** @var string|null */
    private static $defaultControllerBaseClass = null;
    /** @var string|null */
    private static $fallbackDefaultControllerBaseClass = null;

    /**
     * 配置默认资源控制器基类，供自动推导标准 CRUD 路由时判定继承关系。
     *
     * @param string $baseClass 完整类名；传空字符串表示关闭默认判定。
     * @return void
     */
    public static function setDefaultControllerBaseClass($baseClass)
    {
        self::$defaultControllerBaseClass = ltrim(trim((string)$baseClass), '\\');
    }

    /**
     * 注册宿主适配层的兜底控制器基类；优先级低于显式静态设置与宿主配置。
     *
     * @param string $baseClass 完整类名。
     * @return void
     */
    public static function setFallbackDefaultControllerBaseClass($baseClass)
    {
        $normalized = ltrim(trim((string)$baseClass), '\\');
        self::$fallbackDefaultControllerBaseClass = $normalized !== '' ? $normalized : null;
    }

    /**
     * 获取当前生效的默认资源控制器基类；均未配置时返回 null。
     *
     * @return string|null
     */
    public static function defaultControllerBaseClass()
    {
        if (self::$defaultControllerBaseClass !== null) {
            return self::$defaultControllerBaseClass;
        }
        $configured = self::configuredDefaultControllerBaseClass();
        if ($configured !== null) {
            return $configured;
        }
        return self::$fallbackDefaultControllerBaseClass;
    }

    /**
     * 重置默认资源控制器基类设置（主要用于测试隔离）。
     *
     * @return void
     */
    public static function resetDefaultControllerBaseClass()
    {
        self::$defaultControllerBaseClass = null;
        self::$fallbackDefaultControllerBaseClass = null;
    }

    /**
     * 为当前资源定义指定独立控制器基类，覆盖全局默认设置。
     *
     * @param string $baseClass
     * @return $this
     */
    public function controllerBase($baseClass)
    {
        $this->controllerBaseClass = ltrim(trim((string)$baseClass), '\\');
        return $this;
    }

    public static function make($id, $name, $icon, $routeKey, $groupId = '', $groupName = '', $groupIcon = '')
    {
        return new static($id, $name, $icon, $routeKey, $groupId, $groupName, $groupIcon);
    }

    /**
     * 创建已绑定 Controller 的资源，再通过 display()/group() 声明菜单信息。
     *
     * 最小用法：`ResourceDefinition::forController(static::class, 'routeKey')->display('id', '名称', '图');`
     *
     * @param string $controller TP5 Controller 类名。
     * @param string $routeKey 旧非正式资源仍可显式声明路由 key；正式 FlowAdmin 不传。
     * @return static
     */
    public static function forController($controller, $routeKey = '')
    {
        return static::make('', '', '', $routeKey)->controller($controller);
    }

    public function __construct($id, $name, $icon, $routeKey, $groupId, $groupName, $groupIcon)
    {
        $this->id = (string)$id;
        $this->name = (string)$name;
        $this->icon = (string)$icon;
        $this->routeKey = (string)$routeKey;
        // routeKey 只保留为旧资源路由兼容；功能身份默认必须由 Controller
        // 推导，显式 featureKey 必须通过 featureKey() 单独声明。
        $this->explicitFeatureKey = '';
        $this->resource = self::snakeName($routeKey);
        $this->groupId = (string)$groupId;
        $this->groupName = (string)$groupName;
        $this->groupIcon = (string)$groupIcon;
        $this->legacyCompatibility = new LegacyResourceCompatibility();
    }

    /**
     * 设置资源的稳定菜单身份。
     *
     * @param string $id 菜单 ID，发布后应保持稳定。
     * @param string $name 菜单和页面显示名称。
     * @param string $icon 菜单图标文字。
     * @return $this
     */
    public function display($id, $name, $icon)
    {
        $this->id = (string)$id;
        $this->name = (string)$name;
        $this->icon = (string)$icon;
        return $this;
    }

    /**
     * 设置资源所在菜单分组。
     *
     * @param string $id 分组 ID。
     * @param string $name 分组名称。
     * @param string $icon 分组图标文字。
     * @return $this
     */
    public function group($id, $name, $icon)
    {
        $this->groupId = (string)$id;
        $this->groupName = (string)$name;
        $this->groupIcon = (string)$icon;
        return $this;
    }

    /**
     * 设置顶级分组下的可选二级分组，用于生成“模块 -> 功能组 -> 页面”菜单。
     *
     * 未调用本方法的资源继续直接挂在 group 下，保持既有两层菜单兼容。
     *
     * @param string $id 二级分组稳定 ID。
     * @param string $name 二级分组名称。
     * @param string $icon 二级分组图标文字。
     * @return $this
     */
    public function section($id, $name, $icon)
    {
        $id = trim((string)$id);
        if ($id === '') {
            throw new \InvalidArgumentException('DeckCore resource section id must not be empty.');
        }
        $this->sectionId = $id;
        $this->sectionName = (string)$name;
        $this->sectionIcon = (string)$icon;
        return $this;
    }

    public function resourcePath($module, $resource)
    {
        $this->module = (string)$module;
        $this->resource = (string)$resource;
        return $this;
    }

    /**
     * 声明功能所属的稳定中文业务模块。
     *
     * 只允许“业务管理、报表中心、海外客服、系统配置”四个值；正常业务优先在
     * Controller 基类统一声明，只有系统配置等少数例外由页面覆盖。
     *
     * @param string $module 中文模块标识。
     * @return $this
     */
    public function featureModule($module)
    {
        $module = trim((string)$module);
        if (!FeatureCatalog::isModuleName($module)) {
            throw new \InvalidArgumentException(
                'DeckCore feature module must be one of: ' . implode('、', FeatureCatalog::moduleNames())
            );
        }
        $this->featureModule = $module;
        return $this;
    }

    /**
     * 声明功能当前是否启用。只有在模块已声明时才允许设置。
     *
     * @param bool $inUse 是否进入正式菜单、字段配置和权限初始化。
     * @return $this
     */
    public function featureInUse($inUse)
    {
        if ($this->featureModule === '') {
            throw new \LogicException('DeckCore feature module must be declared before its in-use state.');
        }
        $this->featureInUse = (bool)$inUse;
        return $this;
    }

    /**
     * 声明功能实际使用的数据权限字段。
     *
     * 权限规则全功能共享，这里只描述当前功能会读取哪些维度，不能在这里
     * 复制账号规则。未声明表示该功能不使用数据权限字段。
     *
     * @param array $fields 权限维度字段名。
     * @return $this
     */
    public function featurePermissionFields(array $fields)
    {
        if ($this->featureModule === '') {
            throw new \LogicException('DeckCore feature module must be declared before permission fields.');
        }
        $normalized = [];
        foreach ($fields as $field) {
            $field = trim((string)$field);
            if ($field === '') {
                throw new \InvalidArgumentException('DeckCore feature permission field must not be empty.');
            }
            $normalized[$field] = true;
        }
        $this->featurePermissionFields = array_keys($normalized);
        return $this;
    }

    /**
     * 返回功能目录元数据，供 FeatureCatalog 统一编译。
     *
     * @return array
     */
    public function featureInfo()
    {
        return [
            'declared' => $this->featureModule !== '',
            'module' => $this->featureModule,
            'inUse' => $this->featureInUse,
            'permissionFields' => $this->featurePermissionFields,
        ];
    }

    /** 返回稳定资源 ID；这是菜单身份，不再是字段配置功能 key。 */
    public function resourceId()
    {
        return $this->id;
    }

    /**
     * 返回或设置稳定功能 key。
     *
     * 省略参数时读取 Controller 推导或已显式配置的 key；默认按
     * `module/controller` 生成，例如 `flowadmin/app`。读取不会改变已显式
     * 指定的旧路由 key；传非空值则显式设置功能和路由身份。
     *
     * @param string|null $key 传 null 表示读取；传字符串表示配置。
     * @return string|$this
     */
    public function featureKey($key = null)
    {
        if ($key !== null) {
            $key = trim((string)$key);
            if ($key === '') {
                throw new \InvalidArgumentException('DeckCore feature key must not be empty.');
            }
            $this->explicitFeatureKey = $key;
            $this->routeKey = $key;
            return $this;
        }
        if ($this->explicitFeatureKey !== '') {
            return $this->explicitFeatureKey;
        }

        $parts = explode('\\', $this->controller);
        $count = count($parts);
        if (
            $count < 4
            || strtolower($parts[0]) !== 'app'
            || strtolower($parts[2]) !== 'controller'
        ) {
            throw new \LogicException('DeckCore feature controller must be an app module controller: ' . $this->controller);
        }

        $module = strtolower(trim($parts[1]));
        $controllerParts = array_slice($parts, 3);
        $controllerParts = array_map([self::class, 'snakeName'], $controllerParts);
        $controller = implode('_', array_filter($controllerParts, function ($part) {
            return $part !== '';
        }));
        if ($module === '' || $controller === '') {
            throw new \LogicException('DeckCore feature controller identity must not be empty: ' . $this->controller);
        }
        return $module . '/' . $controller;
    }

    /** 返回资源显示名称。 */
    public function resourceTitle()
    {
        return $this->name;
    }

    /** 返回资源路由标识；未显式传入时与功能 key 保持一致。 */
    public function resourceName()
    {
        $routeKey = trim((string)$this->routeKey);
        if ($routeKey !== '') {
            return $routeKey;
        }
        return $this->featureKey();
    }

    /** 增加用于菜单/列表可见性的旧 AUC 路由权限。 */
    public function permissionPath($path)
    {
        $this->legacyCompatibility->addPermissionPath($path);
        return $this;
    }

    public function permissionPaths(array $paths)
    {
        foreach ($paths as $path) {
            $this->permissionPath($path);
        }
        return $this;
    }

    /**
     * 标记页面与 API 不依赖旧 AUC 页面授权，但仍要求有效登录。
     *
     * 该开关只跳过 AUC 路由/页面权限；宿主业务授权解析器仍先执行，
     * 因此 FlowVIP 这类需要业务角色判断的资源不会被意外放宽。
     *
     * @param bool $exempt 是否免旧 AUC 页面权限。
     * @return $this
     */
    public function permissionExempt($exempt = true)
    {
        $this->legacyCompatibility->setPermissionExempt($exempt);
        return $this;
    }

    /**
     * 声明标准资源使用的字段权限范围。
     *
     * 资源定义只保存稳定策略 key；具体授权结果仍由宿主权限运行时解析，
     * Model 通过 ModulePolicyAwareInterface 接收同一份声明。
     *
     * @param string $key 字段权限 scope key。
     * @return $this
     */
    public function fieldPolicy($key)
    {
        $this->fieldPolicy = trim((string)$key);
        return $this;
    }

    /**
     * 声明标准资源的数据范围字段。
     *
     * @param string|array $fields 字段名或字段名列表。
     * @return $this
     */
    public function dataScope($fields)
    {
        $fields = is_array($fields) ? $fields : [$fields];
        $normalized = [];
        foreach ($fields as $field) {
            $field = trim((string)$field);
            if ($field !== '' && !in_array($field, $normalized, true)) {
                $normalized[] = $field;
            }
        }
        $this->dataScope = $normalized;
        return $this;
    }

    /**
     * 返回资源的统一 Model 策略声明。
     *
     * @return array
     */
    public function policy()
    {
        return [
            'featureKey' => $this->featureKey(),
            'fieldPolicy' => $this->fieldPolicy,
            'dataScope' => $this->dataScope,
        ];
    }

    /** 返回或设置资源所属 Controller。 */
    public function controller($controller = null)
    {
        if ($controller === null) {
            return $this->controller;
        }
        $this->controller = ltrim((string)$controller, '\\');
        return $this;
    }

    /**
     * Register a frontend-owned Vue page in the DeckCore admin shell.
     *
     * The matching component or async loader is registered by the business
     * frontend through the same custom page key.
     */
    public function customPage($pageKey)
    {
        $pageKey = trim((string)$pageKey);
        if ($pageKey === '') {
            throw new \InvalidArgumentException('DeckCore custom page key must not be empty.');
        }
        $this->contentType = 'custom';
        $this->customPageKey = $pageKey;
        return $this;
    }

    /**
     * 声明资源只提供 schema/data，不开放标准详情和保存接口。
     *
     * 这是资源能力声明，不是 HTTP 路由拼装；实际路由仍由 DeckCore 在资源
     * 编译阶段统一生成。默认资源已是只读，显式调用主要用于覆盖 Controller
     * 基类默认值或让业务声明表达更清楚。
     *
     * @return $this
     */
    public function readOnly()
    {
        $this->standardRouteMode = 'read';
        $this->standardRouteExport = false;
        return $this;
    }

    /**
     * 声明资源使用标准可编辑能力，由 DeckCore 自动提供 record/save。
     *
     * @param bool $export 是否同时开放标准导出接口。
     * @return $this
     */
    public function editable($export = false)
    {
        $this->standardRouteMode = 'crud';
        $this->standardRouteExport = (bool)$export;
        return $this;
    }

    /** 声明页面只有 schema 和业务自定义动作，不提供列表数据接口。 */
    public function schemaOnly()
    {
        $this->standardRouteMode = 'schema';
        $this->standardRouteExport = false;
        return $this;
    }

    /** 声明资源使用标准报表能力，由 DeckCore 自动提供 fieldOptions/export。 */
    public function report()
    {
        $this->standardRouteMode = 'report';
        $this->standardRouteExport = false;
        return $this;
    }

    /** 注册 schema、data 和列表页等只读标准路由。 */
    public function readRoutes()
    {
        return $this->get('schema')->get('data');
    }

    /**
     * 注册由宿主统一承担的标准资源路由。
     *
     * 新 DeckCore 业务不应重复声明 TP5 标准路由。宿主在编译时自动应用
     * Controller 的默认能力；旧资源仍可继续调用 readRoutes()、
     * crudRoutes() 或 reportRoutes()，重复路由会在 routes() 编译时去重。
     *
     * @param string $mode schema、read、report 或 crud。
     * @return $this
     */
    public function standardRoutes($mode = 'read')
    {
        $mode = strtolower(trim((string)$mode));
        if ($mode === 'schema') {
            return $this->get('schema');
        }
        if ($mode === 'read') {
            return $this->readRoutes();
        }
        if ($mode === 'report') {
            return $this->reportRoutes();
        }
        if ($mode === 'crud') {
            return $this->crudRoutes();
        }
        throw new \InvalidArgumentException(
            'DeckCore standard route mode must be schema, read, report or crud: ' . $mode
        );
    }

    /** 注册标准增删改查路由；复杂业务动作应使用 get()/post() 显式声明。 */
    public function crudRoutes($export = false)
    {
        $this->readRoutes()->get('record')->post('save');
        if ($export) {
            $this->post('export');
        }
        return $this;
    }

    public function reportRoutes()
    {
        return $this->readRoutes()->get('fieldOptions')->post('export');
    }

    /**
     * 注册标准导出路由；page() 会据此自动绑定 API 和导出按钮。
     *
     * @return $this
     */
    public function export()
    {
        return $this->post('export');
    }

    /**
     * Declare one business-owned option source without exposing raw route DSL.
     *
     * Standard schema/list/record/save/export/fieldOptions endpoints are
     * compiled from the resource capability. Option values remain a business
     * concern, so the resource only names the public option key; the shared
     * Controller adapter dispatches the request to `options()` and resolves
     * the Model capability from that key.
     *
     * @param string $routeAction Public option API name.
     * @return $this
     */
    public function businessOption($routeAction)
    {
        $routeAction = trim((string)$routeAction, '/');
        if ($routeAction === '') {
            throw new \InvalidArgumentException('DeckCore business option route must not be empty.');
        }
        return $this->get($routeAction, 'options');
    }

    /**
     * 注册字段配置页面和表格行内编辑共用的表单辅助接口。
     *
     * 业务不再逐个声明 fieldOptions/uploadField/inlineEdit；上传策略和行内
     * 编辑动作仍由业务 Model 显式提供，Controller 路由和权限由资源定义统一收敛。
     *
     * @param string $permission 上传接口使用的旧 AUC 权限，通常是编辑表单权限。
     * @return $this
     */
    public function formSupportRoutes($permission)
    {
        return $this->formSupport($permission, true, true);
    }

    /**
     * 声明资源使用 DeckCore 标准表单辅助能力。
     *
     * 路由由资源定义统一编译；业务 Model 仍负责上传策略和行内编辑动作。
     * `formSupportRoutes()` 仅作为旧资源定义的兼容别名。
     *
     * @param string $permission 上传与行内编辑使用的旧 AUC 权限；为空表示不注册写接口。
     * @param bool $upload 是否提供 uploadField。
     * @param bool $inlineEdit 是否提供 inlineEdit。
     * @return $this
     */
    public function formSupport($permission = '', $upload = true, $inlineEdit = true)
    {
        $this->formSupportPermission = trim((string)$permission);
        $this->formSupportUpload = (bool)$upload;
        $this->formSupportInlineEdit = (bool)$inlineEdit;
        return $this;
    }

    /**
     * 注册某个功能自身的扩展表单配置接口。
     *
     * 页面入口通过 PageActionBuilder::formExt() 声明；这里统一收敛查询、保存、
     * 导入导出和排序接口，避免每个功能重复注册一套字段配置路由。
     *
     * @param string $permission 扩展字段写入权限，通常是业务表单编辑权限。
     * @return $this
     */
    public function formExtRoutes($permission)
    {
        return $this->formExtension($permission);
    }

    /**
     * 声明资源使用 DeckCore 扩展表单配置能力。
     *
     * 扩展表单的 schema、数据、导入导出和排序 transport 由框架统一生成，
     * 具体字段来源、保存和权限语义仍由业务适配层提供。
     *
     * @param string $permission 扩展表单写入使用的旧 AUC 权限。
     * @return $this
     */
    public function formExtension($permission)
    {
        $permission = trim((string)$permission);
        if ($permission === '') {
            throw new \InvalidArgumentException(
                'DeckCore form extension write permission must not be empty.'
            );
        }
        $this->formExtensionPermission = $permission;
        return $this;
    }

    public function get($routeAction, $controllerAction = '')
    {
        return $this->route('GET', $routeAction, $controllerAction);
    }

    public function post($routeAction, $controllerAction = '')
    {
        return $this->route('POST', $routeAction, $controllerAction);
    }

    /**
     * 注册不对应可见 PageAction 的 POST 辅助接口及其旧 AUC 权限。
     *
     * 上传等表单内部接口不能依赖列表页权限，也不应为了权限映射伪造一个页面按钮。
     *
     * @param string $routeAction 公开路由动作。
     * @param string $permission 旧 AUC 权限路径。
     * @param string $controllerAction Controller 方法；默认与路由动作相同。
     * @return $this
     */
    public function postAuthorized($routeAction, $permission, $controllerAction = '')
    {
        return $this->route('POST', $routeAction, $controllerAction, $permission);
    }

    /** 显式绑定 HTTP 动词、公开路由动作和 Controller 方法。 */
    public function route($method, $routeAction, $controllerAction = '', $permission = '')
    {
        $routeAction = trim((string)$routeAction, '/');
        $controllerAction = $controllerAction === '' ? $routeAction : trim((string)$controllerAction, '/');
        $method = strtoupper((string)$method);
        $permission = trim((string)$permission);
        foreach ($this->routes as $index => $existing) {
            if (
                $existing['method'] === $method
                && $existing['path'] === 'api/flowdesk/admin/' . $this->resolvedRouteKey() . '/' . $routeAction
                && $existing['action'] === $controllerAction
            ) {
                $existingPermission = isset($existing['permission']) ? trim((string)$existing['permission']) : '';
                if ($existingPermission !== '' && $permission !== '' && $existingPermission !== $permission) {
                    throw new \LogicException(
                        'Conflicting DeckCore resource route permissions: '
                        . $method . ' ' . $existing['path']
                    );
                }
                if ($existingPermission === '' && $permission !== '') {
                    $this->routes[$index]['permission'] = $permission;
                }
                return $this;
            }
        }
        $route = [
            'method' => $method,
            'path' => 'api/flowdesk/admin/' . $this->resolvedRouteKey() . '/' . $routeAction,
            'action' => $controllerAction,
        ];
        if ($permission !== '') {
            $route['permission'] = $permission;
        }
        $this->routes[] = $route;
        return $this;
    }

    /** 编译后台菜单节点；权限路径只用于可见性，API 仍由服务端鉴权。 */
    public function menu()
    {
        $this->applyDefaultRoutes();
        $this->validateSubmittedRoutePermissions();
        $menu = [
            'id' => $this->id,
            'name' => $this->name,
            'icon' => $this->icon,
            'path' => $this->pagePath(),
            'schemaApi' => $this->schemaApi(),
            'listApi' => $this->listApi(),
            'group_id' => $this->groupId,
            'group_name' => $this->groupName,
            'group_icon' => $this->groupIcon,
        ];
        if ($this->sectionId !== '') {
            $menu['section_id'] = $this->sectionId;
            $menu['section_name'] = $this->sectionName;
            $menu['section_icon'] = $this->sectionIcon;
        }
        foreach ($this->legacyCompatibility->menuMetadata() as $key => $value) {
            $menu[$key] = $value;
        }
        $routePermissions = $this->legacyCompatibility->routePermissions(
            $this->routes,
            $this->submittedActions(),
            function ($method) { return $this->api($method); }
        );
        if ($routePermissions) {
            $menu['routePermissions'] = $routePermissions;
        }
        if ($this->contentType === 'custom') {
            $menu['contentType'] = 'custom';
            $menu['customPageKey'] = $this->customPageKey;
            unset($menu['schemaApi'], $menu['listApi']);
        }
        return $menu;
    }

    /** 编译可注册到 TP5 的全部路由，包括 schema 中 submit() 推导出的动作。 */
    public function routes()
    {
        $this->applyDefaultRoutes();
        $this->validateSubmittedRoutePermissions();
        $routeDefinitions = $this->routes;
        foreach ($this->submittedActions() as $submittedAction) {
            $registered = false;
            $path = 'api/flowdesk/admin/' . $this->resolvedRouteKey() . '/' . $submittedAction['method'];
            foreach ($routeDefinitions as $route) {
                if ($route['method'] === 'POST' && $route['path'] === $path
                    && $route['action'] === $submittedAction['method']) {
                    $registered = true;
                    break;
                }
                if ($route['method'] === 'POST' && $route['path'] === $path) {
                    throw new \LogicException('Duplicate DeckCore resource route: POST ' . $path);
                }
            }

            if (!$registered) {
                // Shared transport names must enter their Controller adapters:
                // status maps to setStatus(), while batchSave parses preview/token
                // requests before invoking previewBatch()/importBatch(). Treating
                // batchSave as a Model capability bypasses that batch contract.
                $controllerAction = in_array($submittedAction['method'], ['status', 'batchSave'], true)
                    ? $submittedAction['method']
                    : 'resourceAction';
                $routeDefinitions[] = [
                    'method' => 'POST',
                    'path' => $path,
                    // PageActionBuilder submit() declares a Model capability,
                    // not a business Controller transport method. DeckCore
                    // owns this standard endpoint; explicit routes remain
                    // available for actions with special response semantics.
                    'action' => $controllerAction,
                ];
            }
        }

        if (empty($routeDefinitions)) {
            if ($this->contentType === 'custom') {
                return [];
            }
            throw new \LogicException('DeckCore schema resource routes are not configured: ' . $this->id);
        }
        if ($this->controller === '') {
            throw new \LogicException('DeckCore resource controller is not configured: ' . $this->id);
        }
        $routes = [];
        foreach ($routeDefinitions as $route) {
            if (!class_exists($this->controller)) {
                throw new \LogicException(
                    'DeckCore resource action is not callable: ' . $this->controller . '::' . $route['action']
                );
            }
            if (!method_exists($this->controller, $route['action'])) {
                throw new \LogicException(
                    'DeckCore resource action is not callable: ' . $this->controller . '::' . $route['action']
                );
            }
            $method = new \ReflectionMethod($this->controller, $route['action']);
            if (!$method->isPublic()) {
                throw new \LogicException(
                    'DeckCore resource action must be public and non-static: '
                    . $this->controller . '::' . $route['action']
                );
            }
            if ($method->isStatic()) {
                throw new \LogicException(
                    'DeckCore resource action must be public and non-static: '
                    . $this->controller . '::' . $route['action']
                );
            }
            $key = $route['method'] . ' ' . $route['path'];
            if (isset($routes[$key])) {
                throw new \LogicException('Duplicate DeckCore resource route: ' . $key);
            }
            $routes[$key] = [
                'method' => $route['method'],
                'path' => $route['path'],
                'target' => $this->controller . '/' . $route['action'],
            ];
        }
        return array_values($routes);
    }

    /** 拒绝同一接口的显式路由和页面提交动作声明不同的授权要求。 */
    private function validateSubmittedRoutePermissions()
    {
        foreach ($this->submittedActions() as $action) {
            $path = ltrim($this->api($action['method']), '/');
            foreach ($this->routes as $route) {
                if ($route['path'] === $path && !empty($route['permission'])
                    && $route['permission'] !== $action['permission']) {
                    throw new \LogicException('Conflicting DeckCore resource route permissions: POST /' . $path);
                }
            }
        }
    }

    private function submittedActions($allowPageFallback = true)
    {
        if ($this->submittedActions !== null) {
            return $this->submittedActions;
        }

        if ($this->controller === '') {
            return [];
        }

        if (!class_exists($this->controller)) {
            return [];
        }

        if (is_callable([$this->controller, 'resourceSubmittedActions'])) {
            $actions = call_user_func([$this->controller, 'resourceSubmittedActions']);
            if ($actions !== null && !is_array($actions)) {
                throw new \LogicException('DeckCore resourceSubmittedActions() must return an array.');
            }
            if ($actions !== null) {
                $this->submittedActions = [];
                $methods = [];
                foreach ($actions as $action) {
                    if (!is_array($action)) {
                        continue;
                    }
                    $method = isset($action['method']) ? trim((string)$action['method']) : '';
                    $permission = isset($action['permission']) ? trim((string)$action['permission']) : '';
                    if ($method === '') {
                        throw new \LogicException('DeckCore submitted action must include method.');
                    }
                    $permission = $this->resolveSubmittedActionPermission($permission);
                    $this->appendSubmittedAction($methods, $method, $permission);
                }
                return $this->submittedActions;
            }
        }

        // 页面构造期间不能回退调用 pageSchema，否则资源可能递归创建页面。
        if (!$allowPageFallback) {
            return [];
        }
        $this->submittedActions = [];
        if (!is_callable([$this->controller, 'pageSchema'])) {
            return $this->submittedActions;
        }

        $page = call_user_func([$this->controller, 'pageSchema']);
        if (!is_object($page)) {
            throw new \LogicException('DeckCore resource pageSchema() must return a page schema object.');
        }

        if (!is_callable([$page, 'toArray'])) {
            throw new \LogicException('DeckCore resource page schema must provide toArray().');
        }

        $schema = $page->toArray();
        $actions = isset($schema['actions']) ? $schema['actions'] : [];
        if (!is_array($actions)) {
            throw new \LogicException('DeckCore resource page actions must be an array.');
        }

        $methods = [];
        foreach ($actions as $action) {
            if (!is_array($action)) {
                continue;
            }

            if (empty($action['submit'])) {
                continue;
            }

            $submit = $action['submit'];
            if (!is_array($submit)) {
                throw new \LogicException('DeckCore action submit definition must be an array.');
            }

            $method = isset($submit['method']) ? trim((string)$submit['method']) : '';
            $permission = isset($submit['permission']) ? trim((string)$submit['permission']) : '';
            if ($method === '') {
                throw new \LogicException('DeckCore action submit method must not be empty.');
            }

            if ($permission === '' && isset($action['permission'])) {
                $permission = trim((string)$action['permission']);
            }
            $permission = $this->resolveSubmittedActionPermission($permission);
            $this->appendSubmittedAction($methods, $method, $permission);
        }

        return $this->submittedActions;
    }

    private function appendSubmittedAction(array &$methods, $method, $permission)
    {
        if (isset($methods[$method])) {
            if ($methods[$method] !== $permission) {
                throw new \LogicException('DeckCore submit method has conflicting AUC permissions: ' . $method);
            }
            return;
        }

        $methods[$method] = $permission;
        $this->submittedActions[] = [
            'method' => $method,
            'permission' => $permission,
        ];
    }

    /**
     * Return the legacy permission used by one submitted capability.
     *
     * Explicit action permissions win. Otherwise the first resource page
     * permission is the migration default, so new DeckCore pages do not repeat
     * an adminui URL for every button while still remaining behind AUC.
     *
     * @param string $permission Explicit action permission, if any.
     * @return string
     */
    private function resolveSubmittedActionPermission($permission)
    {
        $permission = trim((string)$permission);
        if ($permission !== '') {
            return $permission;
        }
        return $this->legacyCompatibility->resolveSubmittedActionPermission($permission);
    }

    /**
     * Check the same compiled submit declarations used for route registration.
     * For example, `$resource->hasSubmittedAction('batchSave')` verifies a
     * Model capability before dispatch; authorization must still be checked.
     *
     * @param string $method Model capability name.
     * @return bool False for missing or undeclared capability names.
     */
    public function hasSubmittedAction($method)
    {
        $method = trim((string)$method);
        foreach ($this->submittedActions() as $action) {
            if ((string)$action['method'] === $method && $method !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * 返回已声明提交动作的权限；调用方须先确认动作存在。
     *
     * @param string $method Model capability name.
     * @return string 空值也可能表示资源显式豁免权限。
     */
    public function submittedActionPermission($method)
    {
        $method = trim((string)$method);
        if ($method === '') {
            return '';
        }
        foreach ($this->submittedActions() as $action) {
            if ((string)$action['method'] === $method) {
                return (string)$action['permission'];
            }
        }
        return '';
    }

    public function pagePath()
    {
        $featurePath = $this->featureControllerPath();
        if ($featurePath !== '') {
            return $featurePath;
        }
        return '/flowdesk/' . $this->module . '/' . $this->resource . '/index';
    }

    /**
     * 从稳定功能 key 推导页面路径。
     *
     * 正式 `module/controller` 功能不再单独声明 resourcePath；旧资源没有
     * 符合该规则的 feature key 时，继续使用显式 resourcePath 兼容。
     *
     * @return string 空串表示无可用 feature path。
     */
    private function featureControllerPath()
    {
        if ($this->controller === '') {
            return '';
        }
        try {
            $featureKey = $this->featureKey();
        } catch (\LogicException $exception) {
            // 旧控制器名称/测试桩没有 TP5 Controller 身份，保持 resourcePath 兼容。
            return '';
        }
        $parts = explode('/', $featureKey, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return '';
        }
        return '/flowdesk/' . $parts[0] . '/' . $parts[1] . '/index';
    }

    public function schemaApi()
    {
        return $this->api('schema');
    }

    public function listApi()
    {
        return $this->api('data');
    }

    public function saveApi()
    {
        return $this->api('save');
    }

    public function recordApi()
    {
        return $this->api('record');
    }

    public function exportApi()
    {
        return $this->api('export');
    }

    public function api($action)
    {
        return '/api/flowdesk/admin/' . $this->resolvedRouteKey() . '/' . (string)$action;
    }

    /**
     * 创建资源页面并从已注册路由挂载标准 API、表格默认值和导出动作。
     *
     * @param string $key 页面 schema 标识。
     * @param string $title 页面标题；留空时复用资源名称。
     * @return PageSchema
     */
    public function page($key, $title = '')
    {
        $title = trim((string)$title);
        if ($title === '') {
            $title = $this->name;
        }
        $page = PageSchema::make($key, $title)
            ->tablePageSize(50)
            ->columnPrefs()
            ->tablePreferences();

        if ($this->controller !== '' && is_callable([$this->controller, 'appendResourceActions'])) {
            $page = call_user_func([$this->controller, 'appendResourceActions'], $page);
            if (!$page instanceof PageSchema) {
                throw new \LogicException('DeckCore resource action injection must return PageSchema.');
            }
        }

        if ($this->hasRoute('data')) {
            $page->listApi($this->listApi());
        }
        if ($this->hasRoute('save')) {
            $page->saveApi($this->saveApi());
        }
        if ($this->hasRoute('record')) {
            $page->metadataApi('record', $this->recordApi());
        }
        if ($this->hasRoute('export')) {
            $page->exportApi($this->exportApi())->exportAction();
        }

        return $page;
    }

    /**
     * 兼容旧页面构造方式，只下发资源已真实注册的标准 API。
     *
     * @param PageSchema $page 页面 schema。
     * @param bool $export 是否允许绑定已注册的导出 API。
     * @return PageSchema
     */
    public function withCrudApis(PageSchema $page, $export = false)
    {
        if ($this->hasRoute('data')) {
            $page->listApi($this->listApi());
        }
        if ($this->hasRoute('save')) {
            $page->saveApi($this->saveApi());
        }
        if ($this->hasRoute('record')) {
            $page->metadataApi('record', $this->recordApi());
        }
        if ($export && $this->hasRoute('export')) {
            $page->exportApi($this->exportApi());
        }
        return $page;
    }

    /**
     * Resolve the API route key from a stable feature identity when possible.
     *
     * FlowAdmin resources omit routeKey entirely; deriving it here prevents
     * registered routes from pointing at an empty path segment.
     *
     * @return string
     */
    private function resolvedRouteKey()
    {
        $routeKey = trim((string)$this->routeKey);
        return $routeKey !== '' ? $routeKey : $this->featureKey();
    }

    private static function snakeName($value)
    {
        $value = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', (string)$value);
        // PHP Controller 常见多缩写（例如 APIDataDecrypt）需要按连续大写切词，
        // 避免 feature key 退化成无语义的 apidatadecrypt。
        $value = preg_replace('/([A-Z]+)([A-Z])/', '$1_$2', $value);
        return strtolower($value);
    }

    private function hasRoute($routeAction)
    {
        $this->applyDefaultRoutes();
        $path = ltrim($this->api($routeAction), '/');
        foreach ($this->routes as $route) {
            if (isset($route['path']) && $route['path'] === $path) {
                return true;
            }
        }
        if ($routeAction === 'save') {
            foreach ($this->submittedActions(false) as $action) {
                if ($action['method'] === 'save') {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 在消费资源定义时补充宿主默认路由，保留显式路由及其权限。
     * 自定义页面和非 DeckCore Controller 不自动获得接口。
     *
     * @return void
     */
    private function applyDefaultRoutes()
    {
        if ($this->defaultsApplied || $this->contentType === 'custom') {
            return;
        }
        $base = $this->controllerBaseClass !== ''
            ? $this->controllerBaseClass
            : self::resolveDefaultControllerBaseClass();
        if ($base !== '' && $this->controller !== '' && is_subclass_of($this->controller, $base)) {
            $mode = $this->standardRouteMode;
            if ($mode === '') {
                $mode = call_user_func([$this->controller, 'flowDeskStandardRouteMode']);
            }
            if ($mode === 'crud' && $this->standardRouteExport) {
                $this->crudRoutes(true);
            } else {
                $this->standardRoutes($mode);
            }
        }
        $this->applyFormSupportRoutes();
        $this->applyFormExtensionRoutes();
        $this->defaultsApplied = true;
    }

    private static function configuredDefaultControllerBaseClass()
    {
        $configured = HostRuntime::config('flowdesk.resource.defaultControllerBaseClass', null);
        if (!is_string($configured)) {
            $configured = HostRuntime::config('resource.defaultControllerBaseClass', null);
        }
        if (!is_string($configured)) {
            $configured = DeckCore::get()->config()->get('resource.defaultControllerBaseClass', null);
        }
        return is_string($configured) ? ltrim(trim($configured), '\\') : null;
    }

    private static function resolveDefaultControllerBaseClass()
    {
        $resolved = self::defaultControllerBaseClass();
        return is_string($resolved) ? $resolved : '';
    }

    /** Compile the declared standard form helper routes exactly once. */
    private function applyFormSupportRoutes()
    {
        if ($this->formSupportPermission === null) {
            return;
        }
        $this->get('fieldOptions');
        // An empty permission is the explicit read-only form-support mode.
        // Do not compile write routes without an authorization contract.
        if ($this->formSupportPermission === '') {
            return;
        }
        if ($this->formSupportUpload) {
            $this->postAuthorized('uploadField', $this->formSupportPermission);
        }
        if ($this->formSupportInlineEdit) {
            $this->postAuthorized('inlineEdit', $this->formSupportPermission);
        }
    }

    /** Compile the declared extension-form routes exactly once. */
    private function applyFormExtensionRoutes()
    {
        if ($this->formExtensionPermission === null) {
            return;
        }
        $permission = $this->formExtensionPermission;
        $this->get('formExtSchema')
            ->get('formExtData')
            ->get('formExtRecord')
            ->get('formExtSource')
            ->get('formExtOrder')
            ->get('formExtExport')
            ->postAuthorized('formExtSave', $permission)
            ->postAuthorized('formExtStatus', $permission)
            ->postAuthorized('formExtImportPreview', $permission)
            ->postAuthorized('formExtImportSave', $permission)
            ->postAuthorized('formExtOrderSave', $permission);
    }
}
