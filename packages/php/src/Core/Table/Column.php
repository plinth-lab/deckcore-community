<?php

namespace Plinth\DeckCore\Core\Table;

use Plinth\DeckCore\Core\Support\OptionItems;

/**
 * 表格列 fluent schema。
 * 列只负责展示、排序、导出和显式单元格动作绑定，不允许直接更新数据库字段。
 */
class Column
{
    private $schema = [];

    public static function text($key, $title)
    {
        return new self($key, $title, 'text');
    }

    public static function link($key, $title)
    {
        return new self($key, $title, 'link');
    }

    /** 使用结构化 `{src, alt}` 值声明安全图片列。 */
    public static function image($key, $title)
    {
        return new self($key, $title, 'image');
    }

    /** 使用结构化 `{video, image, detail_url}` JSON/对象声明可预览媒体素材列。 */
    public static function media($key, $title)
    {
        return new self($key, $title, 'media');
    }

    public static function tag($key, $title)
    {
        return new self($key, $title, 'tag');
    }

    /** 带登录方式图标的邮箱标签列（悬浮/点击可下拉查看完整邮箱列表）。 */
    public static function emailTags($key, $title)
    {
        return new self($key, $title, 'email_tags');
    }

    public static function money($key, $title)
    {
        return new self($key, $title, 'money');
    }

    public static function html($key, $title)
    {
        $column = new self($key, $title, 'html');
        $column->schema['html'] = [
            'mode' => 'trusted',
            'sanitize' => true,
        ];
        return $column;
    }

    public static function detail($key, $title)
    {
        return new self($key, $title, 'detail');
    }

    public static function multiline($key, $title, array $lines)
    {
        $column = new self($key, $title, 'multiline');
        $column->schema['metricLines'] = $lines;
        return $column;
    }

    public static function actions($actions, $title = '操作')
    {
        $column = new self('_actions', $title, 'actions');
        $column->schema['actions'] = array_values($actions);
        return $column;
    }

    /** Override the default number of row actions rendered before the overflow menu. */
    public function inlineActionLimit($limit)
    {
        $this->schema['inlineActionLimit'] = max(0, (int)$limit);
        return $this;
    }

    public function __construct($key, $title, $type)
    {
        $this->schema = [
            'key' => $key,
            'title' => $title,
            'type' => $type,
        ];
    }

    public function width($width)
    {
        $this->schema['width'] = (int)$width;
        return $this;
    }

    public function maxWidth($width)
    {
        $this->schema['maxWidth'] = max(60, (int)$width);
        return $this;
    }

    /**
     * 设置该列的空值显示文本。
     *
     * 默认由运行时统一显示 `-`；少数需要与旧后台保持空白显示的列可以覆盖该默认值。
     *
     * @param string $value 空值展示文本，可以传空字符串。
     * @return $this
     */
    public function emptyValue($value)
    {
        $this->schema['emptyValue'] = (string)$value;
        return $this;
    }

    public function fixedLeft()
    {
        $this->schema['fixed'] = 'left';
        return $this;
    }

    public function fixedRight()
    {
        $this->schema['fixed'] = 'right';
        return $this;
    }

    public function copyable($copyable = true)
    {
        $this->schema['copyable'] = (bool)$copyable;
        return $this;
    }

    public function alignRight()
    {
        return $this->align('right');
    }

    /** Center both the header and body cells for compact identity/status columns. */
    public function alignCenter()
    {
        return $this->align('center');
    }

    /** Set a supported table alignment without leaking renderer-specific values. */
    public function align($align)
    {
        $align = (string)$align;
        if (!in_array($align, ['left', 'center', 'right'], true)) {
            throw new \InvalidArgumentException('DeckCore column alignment must be left, center, or right.');
        }
        $this->schema['align'] = $align;
        return $this;
    }

    /** Read the Element Plus semantic tag type from an explicit row field. */
    public function tagTypeField($field)
    {
        $field = trim((string)$field);
        if ($field === '') {
            throw new \InvalidArgumentException('DeckCore tag type field must not be empty.');
        }
        if (!isset($this->schema['tag']) || !is_array($this->schema['tag'])) {
            $this->schema['tag'] = [];
        }
        $this->schema['tag']['typeField'] = $field;
        return $this;
    }

    /** Configure how many tags are shown inline before collapsing behind a click-to-expand badge. Pass 0 to always show all tags without collapsing. */
    public function tagMaxVisible($maxVisible = 2)
    {
        if (!isset($this->schema['tag']) || !is_array($this->schema['tag'])) {
            $this->schema['tag'] = [];
        }
        $this->schema['tag']['maxVisible'] = max(0, (int)$maxVisible);
        return $this;
    }

    public function reportRole($role)
    {
        $role = (string)$role;
        if (in_array($role, ['dimension', 'metric'], true)) {
            $this->schema['reportRole'] = $role;
        }
        return $this;
    }

    public function action($action)
    {
        $this->schema['action'] = $action;
        return $this;
    }

    /** Bind a switch cell to an explicit business action; the framework never writes fields directly. */
    public function switchAction($action, $field, array $options = [])
    {
        if (!$options) {
            $options = [0 => '停用', 1 => '启用'];
        }
        return $this->cellAction('switch', $action, $field, $options);
    }

    /** 将单元格选择器绑定到具名业务动作。 */
    public function selectAction($action, $field, $options = [])
    {
        // 支持字段配置工厂的 options API，避免 Schema 编译期实例化 Model 查库。
        return $this->cellAction('select', $action, $field, is_array($options) ? $options : [], is_string($options) ? $options : '');
    }

    /** 悬浮编辑提交到具名业务动作；未传 field 时使用当前列 key。 */
    public function editAction($action, $field = '')
    {
        return $this->cellAction('edit', $action, $field === '' ? $this->schema['key'] : $field);
    }

    public function help($help)
    {
        $this->schema['help'] = $help;
        return $this;
    }

    /**
     * 控制当前表格列是否合并字段配置映射。
     *
     * 最小用法：`$table->text('app_id', 'app_id')->fieldConfig(false)`。
     */
    public function fieldConfig($enabled = true)
    {
        $this->schema['fieldConfig'] = (bool)$enabled;
        return $this;
    }

    /**
     * 选择器列的显示格式。映射值统一为 `{value, label}`，格式只决定单元格文本。
     *
     * @param string $format value、label、[value]label 或 value-label。
     * @return $this
     */
    public function format($format = 'label')
    {
        if (!in_array($format, ['value', 'label', '[value]label', 'value-label'], true)) {
            throw new \InvalidArgumentException('DeckCore column format must be value, label, [value]label, or value-label.');
        }
        $this->schema['format'] = $format;
        return $this;
    }

    public function mapped($mode = '[value]label', array $map = [])
    {
        if (is_array($mode)) {
            $map = $mode;
            $mode = '[value]label';
        }
        $mode = (string)$mode;
        if ($mode === '' || $mode === 'raw') {
            $this->schema['display'] = ['mode' => 'raw'];
            if ($map) {
                $this->schema['options'] = ['items' => OptionItems::normalize($map)];
            }
            return $this;
        }
        if ($mode !== 'label' && $mode !== 'value' && $mode !== '[value]label' && $mode !== 'value-label') {
            throw new \InvalidArgumentException('DeckCore mapped mode must be raw, label, value, [value]label, or value-label.');
        }
        if (!isset($this->schema['display']) || !is_array($this->schema['display'])) {
            $this->schema['display'] = [];
        }
        $this->schema['display']['mode'] = 'optionLabel';
        $this->schema['display']['template'] = $mode;
        if ($map) {
            $this->schema['options'] = ['items' => OptionItems::normalize($map)];
        }
        return $this;
    }

    /**
     * 声明映射列的远程选项接口；原始列值不变，仅在前端显示对应标签。
     *
     * 例如 `$table->text('app_id', '应用')->mapped('label')->optionsApi('/api/apps')`。
     * 接口须自行校验访问权限并返回 items；加载失败或值未命中时显示原值。
     *
     * @param string $api 返回选项的接口地址。
     * @return $this
     */
    public function optionsApi($api)
    {
        $this->schema['optionsApi'] = trim((string)$api);
        return $this;
    }

    /** 关闭映射显示原值。 */
    public function raw()
    {
        return $this->mapped('raw');
    }

    public function hint($hint)
    {
        $this->schema['hint'] = $hint;
        return $this;
    }

    public function detailMode($mode)
    {
        $this->schema['detail'] = [
            'mode' => (string)$mode,
        ];
        return $this;
    }

    /** 声明单元格动作在行操作菜单中显示的名称。 */
    public function actionLabel($label)
    {
        return $this->withCellActionDefinition(['label' => (string)$label]);
    }

    /** 单元格动作提交到的 Controller 方法与 AUC 权限。 */
    public function submitTo($method, $permission)
    {
        return $this->withCellActionDefinition([
            'submit' => ['method' => (string)$method, 'permission' => (string)$permission],
        ]);
    }

    /** 单元格动作的 AUC 权限。 */
    public function permission($permission)
    {
        return $this->withCellActionDefinition(['permission' => (string)$permission]);
    }

    /** 提交单元格动作前显示确认框。 */
    public function confirm($title, $message)
    {
        return $this->withCellActionDefinition([
            'confirm' => ['title' => (string)$title, 'message' => (string)$message],
        ]);
    }

    /** 提交成功后刷新列表。 */
    public function reload($reload = true)
    {
        return $this->withCellActionDefinition(['reload' => (bool)$reload]);
    }

    /** 让前端生成请求编号；服务端仍须自行保证幂等。 */
    public function idempotent($requestField = 'request_id')
    {
        return $this->withCellActionDefinition(['idempotencyField' => (string)$requestField]);
    }

    /** 声明单元格动作提交时额外依赖的非展示列字段（如并发版本哈希）。 */
    public function payloadFields(array $fields)
    {
        $normalized = [];
        foreach ($fields as $field) {
            $name = trim((string)$field);
            if ($name !== '') {
                $normalized[$name] = true;
            }
        }
        return $normalized
            ? $this->withCellActionDefinition(['payloadFields' => array_keys($normalized)])
            : $this;
    }

    public function exportFormat($format)
    {
        if (!isset($this->schema['export'])) {
            $this->schema['export'] = [];
        }
        $this->schema['export']['enabled'] = true;
        $this->schema['export']['format'] = $format;
        return $this;
    }

    public function sortPolicy($empty, $multiLine)
    {
        $this->schema['sort'] = [
            'empty' => $empty,
            'multiLine' => $multiLine,
        ];
        return $this;
    }

    public function htmlPolicy($mode, $sanitize = true)
    {
        $this->schema['html'] = [
            'mode' => $mode,
            'sanitize' => (bool)$sanitize,
        ];
        return $this;
    }

    public function toArray()
    {
        return $this->schema;
    }

    private function cellAction($type, $action, $field, array $options = [], $optionsApi = '')
    {
        $action = trim((string)$action);
        $field = trim((string)$field);
        if ($action === '' || $field === '') {
            throw new \InvalidArgumentException('DeckCore cell action and field must not be empty.');
        }
        $this->schema['cellAction'] = [
            'type' => (string)$type,
            'action' => $action,
            'field' => $field,
        ];
        if ($options) {
            $this->schema['cellAction']['options'] = [
                'items' => OptionItems::normalize($options),
            ];
        }
        if (trim((string)$optionsApi) !== '') {
            $this->schema['cellAction']['optionsApi'] = trim((string)$optionsApi);
        }
        return $this;
    }

    /**
     * 将单元格动作写操作定义保存在列内；PageSchema 编译时提升为 action。
     */
    private function withCellActionDefinition(array $values)
    {
        if (empty($this->schema['cellAction'])) {
            throw new \LogicException('DeckCore cell action definition requires a cell action.');
        }
        if (!isset($this->schema['cellAction']['definition']) || !is_array($this->schema['cellAction']['definition'])) {
            $this->schema['cellAction']['definition'] = [];
        }
        $this->schema['cellAction']['definition'] = array_merge($this->schema['cellAction']['definition'], $values);
        return $this;
    }
}
