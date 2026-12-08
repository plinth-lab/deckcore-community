<?php

namespace Plinth\DeckCore\Core\Page;

use Plinth\DeckCore\Core\Contract\SchemaVersion;
use Plinth\DeckCore\Core\FieldConfig\FieldConfigRuntime;
use Plinth\DeckCore\Core\FieldConfig\PageFieldConfigBuilder;
use Plinth\DeckCore\Core\FieldConfig\PageFieldConfigApplier;

/**
 * 一个 DeckCore 页面完整 schema 的聚合根。
 * 业务 Controller 在这里声明 API、搜索、表格、动作和表单，最终由 toArray() 编译给前端。
 */
class PageSchema
{
    private $page = [];
    private $api = [];
    private $filters = [];
    private $table = [];
    private $forms = [];
    private $actions = [];
    private $permissions = [];
    private $preferences = [];
    private $features = [];
    private $watermark = [];
    private $ui = [];
    private $fieldPermissions = [];
    private $dataScope = [];
    private $fieldConfigAppliers = [];
    private $tablePageSize;
    private $automaticExport = false;

    public static function make($key, $title)
    {
        return new self($key, $title);
    }

    public function __construct($key, $title)
    {
        $this->page = [
            'key' => $key,
            'title' => $title,
            'density' => 'compact',
        ];
    }

    public function density($density)
    {
        $this->page['density'] = $density;
        return $this;
    }

    private function setApi($key, $url)
    {
        $this->api[$key] = $url;
        return $this;
    }

    /**
     * 设置列表接口。
     *
     * @return $this
     */
    public function listApi($url)
    {
        return $this->setApi('list', $url);
    }

    /**
     * 设置保存接口。
     *
     * @return $this
     */
    public function saveApi($url)
    {
        return $this->setApi('save', $url);
    }

    /**
     * 设置导出接口。
     *
     * @return $this
     */
    public function exportApi($url)
    {
        return $this->setApi('export', $url);
    }

    /**
     * 设置页面低频元信息接口，例如字段配置的选项、JSON 字段列表。
     *
     * @return $this
     */
    public function metadataApi($name, $url)
    {
        return $this->setApi($name, $url);
    }

    /**
     * 使用 Builder 风格配置搜索区。
     *
     * @param callable $callback function (PageFilterBuilder $filter) {}
     * @return $this
     */
    public function filters($callback)
    {
        $builder = new PageFilterBuilder();
        call_user_func($callback, $builder);
        $this->filters = array_merge($this->filters, $builder->toArray());
        return $this;
    }

    /**
     * 使用 Builder 风格配置表格。
     *
     * @param string $rowKey 行主键。
     * @param callable $callback function (PageTableBuilder $table) {}
     * @param string $kind 表格类型，默认 functional。
     * @return $this
     */
    public function table($rowKey, $callback, $kind = 'functional')
    {
        $builder = new PageTableBuilder($rowKey, $kind);
        if ($this->tablePageSize !== null) {
            $builder->pageSize($this->tablePageSize);
        }
        call_user_func($callback, $builder);
        $this->table = $builder->toArray();
        $this->actions = array_merge($this->actions, $builder->cellActionDefinitions());
        return $this;
    }

    /**
     * 设置本页面资源表格的默认分页大小，业务 table() 回调仍可覆盖。
     *
     * @param int $pageSize 默认每页行数。
     * @return $this
     */
    public function tablePageSize($pageSize)
    {
        $this->tablePageSize = max(1, (int)$pageSize);
        return $this;
    }

    /**
     * 使用 Builder 风格配置表单。
     *
     * @param string $key 表单标识。
     * @param string $title 表单标题。
     * @param callable $callback function (PageFormBuilder $form) {}
     * @return $this
     */
    public function form($key, $title, $callback)
    {
        $builder = new PageFormBuilder($key, $title);
        call_user_func($callback, $builder);
        $this->forms[$key] = $builder->toArray();
        return $this;
    }

    /**
     * 将一个已声明表单直接作为页面主体，适用于计算、校验和解密等无列表工具。
     *
     * 页面仍输出稳定的空表格 wire contract，但前端不会渲染搜索和表格，也不会请求列表。
     *
     * @param string $formKey 已通过 form() 声明的表单 key。
     * @return $this
     */
    public function pageForm($formKey)
    {
        $formKey = trim((string)$formKey);
        if ($formKey === '') {
            throw new \InvalidArgumentException('DeckCore page form key must not be empty.');
        }
        // Resource pages normally receive a data API during page construction;
        // a page-form tool has no list dataset and must not expose that route.
        unset($this->api['list']);
        $this->setUi('pageForm', $formKey);
        $this->initialQuery(false);
        return $this;
    }

    /**
     * 使用 Builder 风格配置页面动作。
     *
     * @param callable $callback function (PageActionBuilder $action) {}
     * @return $this
     */
    public function actions($callback)
    {
        $builder = new PageActionBuilder();
        call_user_func($callback, $builder);
        $this->actions = array_merge($this->actions, $builder->toArray());
        if ($builder->hasExport()) {
            $this->features['export'] = true;
        }
        return $this;
    }

    /**
     * 在业务动作之后追加标准导出动作；已有导出动作时不会重复添加。
     *
     * @param bool $enabled 是否追加。
     * @return $this
     */
    public function exportAction($enabled = true)
    {
        $this->automaticExport = (bool)$enabled;
        if ($enabled) {
            $this->features['export'] = true;
        }
        return $this;
    }

    /** 写入服务端已经判定的页面能力；按钮隐藏不能替代直接 API 权限校验。 */
    public function permission($key, $visible, $disabledReason = '')
    {
        $this->permissions[$key] = (bool)$visible;
        if (!$visible && $disabledReason !== '') {
            $this->permissions[$key . ':reason'] = $disabledReason;
        }
        return $this;
    }

    /**
     * 批量写入服务端已判定的动作可见性。
     *
     * @param array $permissions action key => bool。
     * @return $this
     */
    public function permissions(array $permissions)
    {
        foreach ($permissions as $key => $visible) {
            $this->permission($key, $visible);
        }
        return $this;
    }

    public function preferenceApi($key, $url)
    {
        $this->preferences[$key] = $url;
        return $this;
    }

    private function setFeature($key, $enabled)
    {
        $this->features[$key] = (bool)$enabled;
        return $this;
    }

    /**
     * 控制页面首次挂载后是否立即查询列表。
     *
     * 关闭后只跳过首次自动请求；用户点击查询、刷新标签或重新加载页面内容仍会正常查询。
     *
     * @param bool $enabled 是否自动执行首次列表查询。
     * @return $this
     */
    public function initialQuery($enabled = true)
    {
        return $this->setFeature('initialQuery', $enabled);
    }

    /**
     * 配置关闭首次自动查询时展示的查询条件说明；未配置时由前端使用通用提示。
     *
     * @param string $description 用户执行首次查询前需要了解的条件或步骤。
     * @return $this
     */
    public function initialQueryHint($description)
    {
        $description = trim((string)$description);
        if ($description !== '') {
            $this->features['initialQueryHint'] = $description;
        }
        return $this;
    }

    /** 启用列显示配置。 */
    public function columnPrefs($enabled = true)
    {
        return $this->setFeature('columnPrefs', $enabled);
    }

    /** 启用搜索缓存标签。 */
    public function searchPresets($enabled = true)
    {
        return $this->setFeature('searchPresets', $enabled);
    }

    /** 启用表格偏好缓存。 */
    public function tablePreferences($enabled = true)
    {
        return $this->setFeature('tablePreferences', $enabled);
    }

    /**
     * 声明旧后台 btable 的组合缓存键。
     *
     * 前端加载表格偏好时会从旧 localStorage（VXE_TABLE_STORAGE_GROUP）读取该键下的
     * 历史组合缓存并合并展示；只读旧数据，不回写、不删除，用于新后台平滑过渡。
     *
     * @param string $key 旧缓存键，通常是 Util::uncamelize(Controller 名)。
     * @return $this
     */
    public function legacySearchPresetKey($key)
    {
        return $this->setUi('legacySearchPresetKey', (string)$key);
    }

    /** 启用后端表格偏好缓存。 */
    public function backendTablePreferences($enabled = true)
    {
        return $this->setFeature('backendTablePreferences', $enabled);
    }

    /** 启用单元格复制。 */
    public function cellCopy($enabled = true)
    {
        return $this->setFeature('cellCopy', $enabled);
    }

    /** 启用报表图表配置区。 */
    public function reportCharts($enabled = true)
    {
        return $this->setFeature('reportCharts', $enabled);
    }

    /** 启用字段权限能力。 */
    public function fieldPermissionsFeature($enabled = true)
    {
        return $this->setFeature('fieldPermissions', $enabled);
    }

    /** 启用数据权限能力。 */
    public function dataScopeFeature($enabled = true)
    {
        return $this->setFeature('dataScope', $enabled);
    }

    /** 设置页面水印。 */
    public function watermark($text, $enabled = true)
    {
        $this->features['watermark'] = (bool)$enabled;
        $this->watermark = [
            'enabled' => (bool)$enabled,
            'text' => $text,
        ];
        return $this;
    }

    private function setUi($key, $value)
    {
        $this->ui[$key] = $value;
        return $this;
    }

    /**
     * 设置表格说明。
     *
     * @return $this
     */
    public function description($description)
    {
        return $this->setUi('description', $description);
    }

    /**
     * 设置表格高度。
     *
     * @return $this
     */
    public function tableHeight($height)
    {
        return $this->setUi('tableHeight', (int)$height);
    }

    /**
     * 设置搜索区整体行宽预算；窄视口下搜索面板内部横向滚动。
     *
     * @return $this
     */
    public function searchWidth($width)
    {
        $width = max(320, min(3200, (int)$width));
        return $this->setUi('searchWidth', $width);
    }

    public function fieldPermission($key, array $permission)
    {
        $this->fieldPermissions[$key] = $permission;
        return $this;
    }

    public function dataScope(array $dataScope)
    {
        $this->dataScope = $dataScope;
        return $this;
    }

    /**
     * 挂载字段配置运行时。
     *
     * 业务表单仍声明固定字段；DeckCore 在输出 schema 前统一补充配置字段元信息，
     * 并把表 JSON 所属字段注入到指定表单分组。
     *
     * @return $this
     */
    /** 使用字段配置覆盖代码字段元数据，但不改变业务 Model 的保存和权限边界。 */
    public function fieldConfig($tableName, FieldConfigRuntime $runtime, ?PageFieldConfigBuilder $options = null)
    {
        $options = $options ?: PageFieldConfigBuilder::make();
        $this->fieldConfigAppliers[] = new PageFieldConfigApplier($tableName, $runtime, $options);
        return $this;
    }

    public function toArray()
    {
        $table = $this->table;
        if (isset($this->ui['pageForm'])) {
            $formKey = (string)$this->ui['pageForm'];
            if (!isset($this->forms[$formKey])) {
                throw new \LogicException('DeckCore page form is not declared: ' . $formKey);
            }
            if (empty($table)) {
                $table = (new PageTableBuilder('__flowdesk_page_form'))->toArray();
            }
        }
        $schema = [
            'schemaVersion' => SchemaVersion::PAGE,
            'page' => $this->page,
            'api' => $this->api,
            'filters' => $this->filters,
            'table' => $table,
            'forms' => $this->forms,
            'actions' => $this->compiledActions(),
            'permissions' => $this->permissions,
            'preferences' => $this->preferences,
            'features' => $this->features,
            'watermark' => $this->watermark,
            'ui' => empty($this->ui) ? new \stdClass() : $this->ui,
        ];

        if (!empty($this->fieldPermissions)) {
            $schema['fieldPermissions'] = $this->fieldPermissions;
        }
        if (!empty($this->dataScope)) {
            $schema['dataScope'] = $this->dataScope;
        }
        foreach ($this->fieldConfigAppliers as $applier) {
            $schema = $applier->apply($schema);
        }

        $codeFields = $this->codeFieldsFromForms($schema);
        if (!empty($codeFields)) {
            $schema['flowdeskCodeFields'] = [
                $this->page['key'] => $codeFields,
            ];
        }

        return $schema;
    }

    private function compiledActions()
    {
        $actions = $this->actions;
        if (!$this->automaticExport) {
            return $actions;
        }

        foreach ($actions as $action) {
            if (!is_array($action)) {
                continue;
            }
            if ((isset($action['type']) && $action['type'] === 'export')
                || (isset($action['key']) && $action['key'] === 'export')) {
                return $actions;
            }
        }

        $builder = new PageActionBuilder();
        $builder->export();
        return array_merge($actions, $builder->toArray());
    }

    private function codeFieldsFromForms(array $schema)
    {
        $fields = [];
        $seen = [];
        $forms = isset($schema['forms']) && is_array($schema['forms']) ? $schema['forms'] : [];
        foreach ($forms as $form) {
            if (empty($form['sections']) || !is_array($form['sections'])) {
                continue;
            }
            foreach ($form['sections'] as $section) {
                if (empty($section['fields']) || !is_array($section['fields'])) {
                    continue;
                }
                foreach ($section['fields'] as $field) {
                    if (!is_array($field) || empty($field['key'])) {
                        continue;
                    }
                    $key = (string)$field['key'];
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $item = [
                        'field_key' => $key,
                        'field_label' => isset($field['label']) ? (string)$field['label'] : $key,
                        'component' => isset($field['type']) ? (string)$field['type'] : 'text',
                    ];
                    if (!empty($field['options']['items']) && is_array($field['options']['items'])) {
                        $item['options'] = $field['options']['items'];
                    }
                    $fields[] = $item;
                }
            }
        }

        return $fields;
    }
}
