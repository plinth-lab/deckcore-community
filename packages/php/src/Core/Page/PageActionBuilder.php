<?php

namespace Plinth\DeckCore\Core\Page;

use Plinth\DeckCore\Core\Action\Action;

/**
 * 页面动作构建器。
 *
 * 动作用具名方法表达完整意图，例如 `create()`、`edit()`、`export()`。
 */
class PageActionBuilder
{
    private $actions = [];
    private $hasExport = false;

    /**
     * 添加工具栏动作。
     *
     * @return Action
     */
    public function toolbar($key, $label)
    {
        return $this->add(Action::toolbar($key, $label));
    }

    /**
     * 添加行内动作。
     *
     * @return Action
     */
    public function row($key, $label)
    {
        return $this->add(Action::row($key, $label));
    }

    /**
     * 添加批量动作。
     *
     * @return Action
     */
    public function batch($key, $label)
    {
        return $this->add(Action::batch($key, $label));
    }

    /**
     * 添加创建动作，默认放在工具栏。
     *
     * @return Action
     */
    public function create($key, $label)
    {
        return $this->toolbar($key, $label)->style('primary')->reload(true);
    }

    /**
     * 添加编辑动作，默认放在行操作。
     *
     * @return Action
     */
    public function edit($key, $label)
    {
        return $this->row($key, $label)->reload(true);
    }

    /**
     * 添加详情动作，默认放在行操作。
     *
     * @return Action
     */
    public function detail($key, $label)
    {
        return $this->row($key, $label)->type('detail')->reload(false);
    }

    /**
     * 添加导出动作，并自动启用页面导出能力。
     *
     * @return Action
     */
    public function export($key = 'export', $label = '导出')
    {
        $this->hasExport = true;
        return $this->toolbar($key, $label)->type('export')->reload(false);
    }

    /**
     * 添加本功能的扩展表单配置入口，点击后打开独立配置标签页。
     *
     * @param array $jsonFields 可扩展 JSON 容器；留空表示所有扩展字段保存为表字段。
     * @param array $groups 表单分组，支持 ['平台字段'] 或 ['platform' => '平台字段']。
     * @return Action
     */
    public function formExt($key = 'formExt', $label = '扩展表单配置', array $jsonFields = [], array $groups = [])
    {
        return $this->toolbar($key, $label)->type('formExt')->formExt($jsonFields, $groups)->reload(true);
    }

    /**
     * 收集页面动作。
     *
     * @return Action
     */
    private function add(Action $action)
    {
        $schema = $action->toArray();
        if ((isset($schema['type']) && $schema['type'] === 'export') || (isset($schema['key']) && $schema['key'] === 'export')) {
            $this->hasExport = true;
        }

        $this->actions[] = $action;
        return $action;
    }

    public function hasExport()
    {
        return $this->hasExport;
    }

    public function toArray()
    {
        $items = [];
        foreach ($this->actions as $action) {
            $items[] = $action->toArray();
        }

        return $items;
    }
}
