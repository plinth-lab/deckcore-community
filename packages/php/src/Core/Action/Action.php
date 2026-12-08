<?php

namespace Plinth\DeckCore\Core\Action;

/**
 * 页面动作声明器。
 * toolbar/row/batch 只描述交互；标准写操作由 DeckCore transport 接收，
 * 再分发到资源 Model capability。api() 仅用于特殊响应契约或兼容接口。
 */
class Action
{
    private $schema = [];
    private $preview = false;

    public static function toolbar($key, $label)
    {
        return new self($key, $label, 'toolbar');
    }

    public static function row($key, $label)
    {
        return new self($key, $label, 'row');
    }

    public static function batch($key, $label)
    {
        return new self($key, $label, 'batch');
    }

    public function __construct($key, $label, $scope)
    {
        $this->schema = [
            'key' => $key,
            'label' => $label,
            'scope' => $scope,
            'style' => 'default',
            'enabled' => true,
        ];
    }

    public function style($style)
    {
        $this->schema['style'] = $style;
        return $this;
    }

    public function permission($permission)
    {
        $this->schema['permission'] = $permission;
        return $this;
    }

    public function form($form)
    {
        $this->schema['form'] = $form;
        return $this;
    }

    public function defaults(array $values)
    {
        $this->schema['defaults'] = $values;
        return $this;
    }

    /**
     * 声明本动作从列表行提交时依赖的非展示列字段（如版本哈希、派生主键、未单独建列的原值）。
     * 列表字段裁剪（ResourceRequestPolicy::listFields）会在当前用户拥有该动作权限时保留这些字段。
     *
     * @param string[] $fields
     * @return $this
     */
    public function payloadFields(array $fields)
    {
        $normalized = [];
        foreach ($fields as $field) {
            $name = trim((string)$field);
            if ($name !== '') {
                $normalized[$name] = true;
            }
        }
        if ($normalized) {
            $this->schema['payloadFields'] = array_keys($normalized);
        }
        return $this;
    }

    /**
     * Load current values from the page record API before opening a toolbar form.
     * Example: Action::toolbar('settings', 'Settings')->recordQuery(['scope' => 'global']).
     */
    public function recordQuery(array $params)
    {
        if (!$params) {
            throw new \InvalidArgumentException('DeckCore action record query must not be empty.');
        }
        $this->schema['recordQuery'] = $params;
        return $this;
    }

    /** Bind this action to an explicit API URL for a special or compatibility contract. */
    public function api($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            throw new \InvalidArgumentException('DeckCore action API must not be empty.');
        }

        $this->schema['api'] = $url;
        $this->schema['type'] = 'command';
        return $this;
    }

    /**
     * Bind a form or command to a Model capability.
     *
     * The permission argument remains available for migration cases where an
     * action has a narrower legacy AUC path than the resource page. New
     * DeckCore pages may omit it; the TP5 resource adapter then derives the
     * action permission from the resource-level permission declaration.
     *
     * @param string $capability Model capability name.
     * @param string|null $permission Optional legacy AUC permission path.
     * @return $this
     */
    public function submit($capability, $permission = null)
    {
        $capability = trim((string)$capability);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $capability) !== 1) {
            throw new \InvalidArgumentException('DeckCore submit method is invalid.');
        }

        $this->schema['submit'] = [
            'method' => $capability,
        ];
        $permission = trim((string)$permission);
        if ($permission !== '') {
            $this->schema['submit']['permission'] = $permission;
        }
        return $this;
    }

    /** 设置提交前的预览接口；与 api() 分离用于“先预览、确认后再提交”的操作。 */
    public function previewApi($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            throw new \InvalidArgumentException('DeckCore preview API must not be empty.');
        }
        $this->schema['previewApi'] = $url;
        return $this;
    }

    /** Require a side-effect-free preview request before the action is committed. */
    public function preview($enabled = true)
    {
        $this->preview = (bool)$enabled;
        return $this;
    }

    /**
     * 让前端为动作生成请求编号，并在失败重试时复用。
     * 该声明不自动保证服务端幂等，业务仍需按自身副作用实现去重或续跑。
     */
    public function idempotent($requestField = 'request_id')
    {
        $requestField = trim((string)$requestField);
        if ($requestField === '') {
            throw new \InvalidArgumentException('DeckCore action idempotency field must not be empty.');
        }

        $this->schema['idempotencyField'] = $requestField;
        return $this;
    }

    public function requiresSelection($required = true)
    {
        $this->schema['requiresSelection'] = (bool)$required;
        return $this;
    }

    public function confirm($title, $message)
    {
        $this->schema['confirm'] = [
            'title' => $title,
            'message' => $message,
        ];
        return $this;
    }

    public function reload($reload = true)
    {
        $this->schema['reload'] = (bool)$reload;
        return $this;
    }

    public function type($type)
    {
        $this->schema['type'] = $type;
        return $this;
    }

    /**
     * 声明当前功能的扩展表单配置入口。
     *
     * @param array $jsonFields 当前功能允许使用的 JSON 容器字段。
     * @param array $groups 表单分组中文名；顺序即表单分组顺序。
     * @return $this
     */
    public function formExt(array $jsonFields = [], array $groups = [])
    {
        $this->schema['type'] = 'formExt';
        $this->schema['formExt'] = [
            'jsonFields' => array_values(array_filter(array_map('strval', $jsonFields), 'strlen')),
            'groups' => $this->normalizeGroups($groups),
        ];
        return $this;
    }

    /**
     * Open a permission-filtered DeckCore menu using target data supplied by the current row.
     * The shell owns tab activation and search refresh so business modules never manipulate tabs directly.
     */
    public function navigate($tabField, $filtersField)
    {
        $tabField = trim((string)$tabField);
        $filtersField = trim((string)$filtersField);
        if ($tabField === '' || $filtersField === '') {
            throw new \InvalidArgumentException('DeckCore navigation target fields must not be empty.');
        }
        $this->schema['type'] = 'navigate';
        $this->schema['navigation'] = [
            'tabField' => $tabField,
            'filtersField' => $filtersField,
            'replaceFilters' => true,
            'autoSearch' => true,
        ];
        return $this;
    }

    public function enabled($enabled, $disabledReason = '')
    {
        $this->schema['enabled'] = (bool)$enabled;
        if (!$enabled) {
            if ($disabledReason !== '') {
                $this->schema['disabledReason'] = $disabledReason;
            }
        }
        return $this;
    }

    public function audit($operation, array $options = [])
    {
        $this->schema['audit'] = array_merge([
            'operation' => $operation,
            'includeFilters' => true,
            'includeSelectedIds' => true,
            'includeColumns' => true,
        ], $options);
        return $this;
    }

    public function toArray()
    {
        $schema = $this->schema;
        if (!empty($schema['submit'])
            && is_array($schema['submit'])
            && empty($schema['submit']['permission'])
            && !empty($schema['permission'])) {
            // A capability-only submit uses the action's visibility permission
            // for POST authorization unless it declares a narrower legacy path.
            $schema['submit']['permission'] = (string)$schema['permission'];
        }
        if ($this->preview) {
            if (empty($schema['api']) && empty($schema['submit'])) {
                throw new \LogicException('DeckCore preview action must configure api() or submit() first.');
            }

            if (!empty($schema['api'])) {
                $schema['previewApi'] = $schema['api'];
            } else {
                $schema['preview'] = true;
            }
        }

        return $schema;
    }

    private function normalizeGroups(array $groups)
    {
        $normalized = [];
        foreach ($groups as $key => $title) {
            $title = trim((string)$title);
            if ($title === '') {
                continue;
            }
            $normalized[] = $title;
        }
        return $normalized;
    }
}
