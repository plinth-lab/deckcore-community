<?php

namespace Plinth\DeckCore\Core\Page;

/**
 * 页面表单构建器。
 *
 * 用于在业务 controller 中按分组声明表单字段，最终输出现有 forms schema。
 */
class PageFormBuilder
{
    private $key;
    private $title;
    private $layout = 'modal';
    private $width;
    private $detailWidth;
    private $detailFields;
    private $detailSection;
    private $sections = [];
    private $edit = [
        'diffConfirm' => true,
        'conflictPolicy' => 'reject',
    ];
    private $bulkCreate = [];
    private $lookup = [];
    private $reuse = [];
    private $deriveFieldsApi;
    private $deriveFieldsContextFields = [];
    private $editSubmitGroups = [];

    public function __construct($key, $title)
    {
        $this->key = $key;
        $this->title = $title;
    }

    /** 使用弹窗表单。 */
    public function modal()
    {
        $this->layout = 'modal';
        return $this;
    }

    /** 使用抽屉表单。 */
    public function drawer()
    {
        $this->layout = 'drawer';
        return $this;
    }

    /**
     * 设置表单布局类型。
     *
     * @return $this
     */
    public function layout($layout)
    {
        $this->layout = $layout;
        return $this;
    }

    /**
     * 设置表单宽度。
     *
     * @return $this
     */
    public function width($width)
    {
        $this->width = (int)$width;
        return $this;
    }

    /**
     * 设置详情模式的独立宽度；字段和分组仍复用当前表单声明。
     *
     * @param int $width 详情弹层宽度。
     * @return $this
     */
    public function detailWidth($width)
    {
        $this->detailWidth = (int)$width;
        return $this;
    }

    /**
     * 编辑初始化时保留来源变化规则的历史目标值，包括空值。
     *
     * 来源实际变化后规则仍正常执行；新建和未启用此选项的表单保持原行为。
     * 用法：`$form->preserveInitialSourceChangeOnEdit()`。
     * @return $this
     */
    public function preserveInitialSourceChangeOnEdit()
    {
        $this->edit['preserveInitialSourceChange'] = true;
        return $this;
    }

    /**
     * 设置详情模式的字段顺序和可见字段集合。
     *
     * 详情仍复用同一份编辑字段声明，但只渲染这里声明的字段，并按声明顺序展示；
     * 这样动态字段配置也遵守同一套详情规则，不需要为某个页面复制第二份表单。
     *
     * @param string ...$fieldKeys 详情字段键名，顺序即详情显示顺序。
     * @return $this
     */
    public function detailFields(...$fieldKeys)
    {
        $fields = [];
        foreach ($fieldKeys as $fieldKey) {
            if (is_array($fieldKey)) {
                $fields = array_merge($fields, $fieldKey);
                continue;
            }
            $fields[] = $fieldKey;
        }
        $this->detailFields = array_values(array_unique(array_filter(array_map(function ($fieldKey) {
            return trim((string)$fieldKey);
        }, $fields), 'strlen')));
        return $this;
    }

    /**
     * 设置详情模式承载字段的分组键；编辑模式仍按原分组渲染。
     *
     * @param string $sectionKey 表单中已有的分组键。
     * @return $this
     */
    public function detailSection($sectionKey)
    {
        $this->detailSection = trim((string)$sectionKey);
        return $this;
    }

    /**
     * 添加一个字段分组。
     *
     * @param string $key 分组标识。
     * @param string $title 分组标题。
     * @param callable $callback function (PageFormSectionBuilder $section) {}
     * @return $this
     */
    public function section($key, $title, $callback)
    {
        $section = new PageFormSectionBuilder($key, $title);
        call_user_func($callback, $section);
        $this->sections[] = $section;
        return $this;
    }

    /**
     * 保存前启用差异确认。
     *
     * @return $this
     */
    public function diffConfirm($diffApi = '')
    {
        if (is_bool($diffApi)) {
            if (!$diffApi) {
                return $this->disableDiffConfirm();
            }
            $diffApi = '';
        }
        $this->edit = [
            'diffConfirm' => true,
            'conflictPolicy' => 'reject',
        ];
        if ($diffApi !== '') {
            $this->edit['diffApi'] = $diffApi;
        }
        return $this;
    }

    /**
     * 仅在关联控件被用户编辑后提交一组派生字段，避免编辑初始化值写入历史记录。
     *
     * 仅适用于服务端本身支持缺字段表示不修改的编辑接口；它不替代权限、版本或权威值校验。
     * @param array $fields 一起省略或提交的字段键。
     * @param array $triggers 用户操作后需要提交该组的控件键。
     * @return $this
     */
    public function editSubmitGroup(array $fields, array $triggers)
    {
        $normalize = function (array $keys) {
            return array_values(array_unique(array_filter(array_map('strval', $keys), 'strlen')));
        };
        $fields = $normalize($fields);
        $triggers = $normalize($triggers);
        if (!$fields || !$triggers) {
            throw new \InvalidArgumentException('编辑提交组的字段和触发字段不能为空');
        }
        $this->editSubmitGroups[] = ['fields' => $fields, 'triggers' => $triggers];
        return $this;
    }

    /**
     * 关闭编辑保存前差异确认。
     *
     * @return $this
     */
    public function disableDiffConfirm()
    {
        $this->edit = [
            'diffConfirm' => false,
            'conflictPolicy' => 'reject',
        ];
        return $this;
    }

    /**
     * 启用批量创建。
     *
     * @return $this
     */
    public function bulkCreate($templateApi, $previewApi, $commitApi, $permission)
    {
        $this->bulkCreate = [
            'enabled' => true,
            'templateApi' => $templateApi,
            'previewApi' => $previewApi,
            'commitApi' => $commitApi,
            'permission' => $permission,
        ];
        return $this;
    }

    /**
     * 为服务端字段跟随规则指定由业务代码控制的只读派生接口。
     *
     * 用法：`$form->deriveFieldsApi('/api/app/derive')`；字段配置只声明来源，
     * 接口必须自行校验编辑权限、数据范围和允许派生的字段，保存时仍须重新校验。
     * @param string $api 业务派生接口地址。
     * @param array $contextFields 允许传入的表单上下文字段。
     * @return $this
     */
    public function deriveFieldsApi($api, array $contextFields = [])
    {
        $api = trim((string)$api);
        if ($api === '') {
            throw new \InvalidArgumentException('DeckCore form derive API must not be empty.');
        }
        $this->deriveFieldsApi = $api;
        $this->deriveFieldsContextFields = array_values(array_unique(array_filter(array_map(function ($field) {
            return trim((string)$field);
        }, $contextFields), 'strlen')));
        return $this;
    }

    /**
     * 声明表单内的只读实时查询，并让运行时在查询条件变化后废弃旧结果。
     *
     * 最小用法：`$form->lookup('/api/user/lookup', ['mother_id', 'user_id'])`。
     * `clearFields` 用于清空查询结果和依赖选择，`submitWhen` 使用统一表单条件结构；
     * 查询接口只返回内存态 values，最终写操作仍必须在服务端重新校验。
     *
     * @param string $api 只读查询接口。
     * @param array $requestFields 进入查询请求且决定结果新鲜度的字段。
     * @param array $options 按钮、清空字段和提交门禁配置。
     * @return $this
     */
    public function lookup($api, array $requestFields, array $options = [])
    {
        $api = trim((string)$api);
        if ($api === '') {
            throw new \InvalidArgumentException('DeckCore form lookup API must not be empty.');
        }
        $fields = array_values(array_unique(array_filter(array_map(function ($field) {
            return trim((string)$field);
        }, $requestFields), 'strlen')));
        if (!$fields) {
            throw new \InvalidArgumentException('DeckCore form lookup request fields must not be empty.');
        }

        $lookup = array_merge([
            'api' => $api,
            'requestFields' => $fields,
            'buttonLabel' => '查询',
            'clearFields' => [],
            'requiredBeforeSubmit' => false,
            'submitBlockedMessage' => '请先完成查询',
        ], $options);
        $lookup['api'] = $api;
        $lookup['requestFields'] = $fields;
        $lookup['buttonLabel'] = trim((string)$lookup['buttonLabel']) !== ''
            ? (string)$lookup['buttonLabel'] : '查询';
        $lookup['clearFields'] = array_values(array_unique(array_filter(array_map(function ($field) {
            return trim((string)$field);
        }, is_array($lookup['clearFields']) ? $lookup['clearFields'] : []), 'strlen')));
        $lookup['requiredBeforeSubmit'] = !empty($lookup['requiredBeforeSubmit']);
        $this->lookup = $lookup;
        return $this;
    }

    /**
     * 声明表单内的复用字段；选中源记录后自动回填除保留字段外的配置。
     *
     * @param string $field 复用选择器字段。
     * @param string $recordApi 按选择值读取完整源配置的接口。
     * @param array $preserve 清空/填充时必须保留的业务键字段。
     * @return $this
     */
    public function reuse($field, $recordApi, array $preserve = [])
    {
        $field = trim((string)$field);
        $recordApi = trim((string)$recordApi);
        if ($field === '' || $recordApi === '') {
            throw new \InvalidArgumentException('DeckCore form reuse field and record API must not be empty.');
        }
        $this->reuse = [
            'field' => $field,
            'recordApi' => $recordApi,
            'preserve' => array_values(array_unique(array_filter(array_map('strval', $preserve), 'strlen'))),
        ];
        return $this;
    }

    public function toArray()
    {
        $sections = [];
        foreach ($this->sections as $section) {
            $sections[] = $section->toArray();
        }

        $schema = [
            'key' => $this->key,
            'title' => $this->title,
            'layout' => $this->layout,
            'sections' => $sections,
        ];

        if ($this->width !== null) {
            $schema['width'] = $this->width;
        }
        if ($this->detailWidth !== null) {
            $schema['detailWidth'] = $this->detailWidth;
        }
        if ($this->detailFields !== null) {
            $schema['detailFields'] = $this->detailFields;
        }
        if ($this->detailSection !== null && $this->detailSection !== '') {
            $schema['detailSection'] = $this->detailSection;
        }
        $schema['edit'] = $this->edit;
        if ($this->editSubmitGroups) {
            $schema['edit']['submitGroups'] = $this->editSubmitGroups;
        }
        if (!empty($this->bulkCreate)) {
            $schema['bulkCreate'] = $this->bulkCreate;
        }
        if ($this->deriveFieldsApi !== null) {
            $schema['deriveFieldsApi'] = $this->deriveFieldsApi;
            $schema['deriveFieldsContextFields'] = $this->deriveFieldsContextFields;
        }
        if (!empty($this->lookup)) {
            $schema['lookup'] = $this->lookup;
        }
        if (!empty($this->reuse)) {
            $schema['reuse'] = $this->reuse;
        }

        return $schema;
    }
}
