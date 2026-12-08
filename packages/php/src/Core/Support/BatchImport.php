<?php

namespace Plinth\DeckCore\Core\Support;

/** Parses pasted rows, previews validation results, then commits unchanged content. */
class BatchImport
{
    private $scope;
    private $columns;
    private $keyFields;
    private $normalizer;
    private $conflictChecker;
    private $writer;
    private $conflictPolicy;
    private $transactionRunner;

    /**
     * 创建带稳定预览令牌的批量导入器。
     * `$transactionRunner` 会收到一个执行全部 writer 的 callable；业务可直接传入
     * `function (callable $commit) { return $this->runInResourceTransaction($commit); }`，
     * 从而保证多行写入及同事务任一失败时整体回滚。
     *
     * @param string $scope 预览令牌业务作用域。
     * @param array $columns 每行列顺序。
     * @param array $keyFields 批内唯一键。
     * @param callable $normalizer 行解析和校验。
     * @param callable $conflictChecker 数据库冲突判断。
     * @param callable $writer 单行写入函数。
     * @param string $conflictPolicy overwrite、skip 或 reject。
     * @param callable|null $transactionRunner 可选的整体事务执行器。
     */
    public function __construct(
        $scope,
        array $columns,
        array $keyFields,
        callable $normalizer,
        callable $conflictChecker,
        callable $writer,
        $conflictPolicy = 'overwrite',
        $transactionRunner = null
    ) {
        $this->scope = trim((string)$scope);
        $this->columns = array_values($columns);
        $this->keyFields = array_values($keyFields);
        $this->normalizer = $normalizer;
        $this->conflictChecker = $conflictChecker;
        $this->writer = $writer;
        $this->conflictPolicy = trim((string)$conflictPolicy);
        $this->transactionRunner = $transactionRunner;

        if ($this->scope === '') {
            throw new \InvalidArgumentException('Batch import scope must not be empty.');
        }

        if (!$this->columns) {
            throw new \InvalidArgumentException('Batch import columns must not be empty.');
        }

        if (!$this->keyFields) {
            throw new \InvalidArgumentException('Batch import keys must not be empty.');
        }

        if (!in_array($this->conflictPolicy, ['overwrite', 'skip', 'reject'], true)) {
            throw new \InvalidArgumentException('Unsupported batch conflict policy: ' . $this->conflictPolicy);
        }
        if ($this->transactionRunner !== null && !is_callable($this->transactionRunner)) {
            throw new \InvalidArgumentException('Batch import transaction runner must be callable.');
        }
    }

    public function preview($content)
    {
        $compiled = $this->compile($content);
        return [
            'preview' => $compiled['preview'],
            'previewToken' => $compiled['previewToken'],
        ];
    }

    public function commit($content, $previewToken)
    {
        $compiled = $this->compile($content);
        $previewToken = trim((string)$previewToken);

        if ($previewToken === '') {
            throw new \InvalidArgumentException('请先预览批量导入内容');
        }

        if (!hash_equals($compiled['previewToken'], $previewToken)) {
            throw new \InvalidArgumentException('导入内容已变化，请重新预览');
        }

        if ($compiled['preview']['invalid'] > 0) {
            throw new \InvalidArgumentException('导入内容仍有无效行，请修正后重新预览');
        }

        if ($this->conflictPolicy === 'reject') {
            if ($compiled['preview']['conflicts'] > 0) {
                throw new \InvalidArgumentException('导入内容存在冲突，当前策略禁止覆盖');
            }
        }

        $commit = function () use ($compiled) {
            return $this->writeRows($compiled['rows'], $compiled['preview']['conflicts']);
        };
        return $this->transactionRunner === null
            ? $commit()
            : call_user_func($this->transactionRunner, $commit);
    }

    /** 所有行由可选事务执行器一次包裹，任一 writer 异常交给外层整体回滚。 */
    private function writeRows(array $rows, $conflicts)
    {
        $imported = 0;
        $affectedKeys = [];
        foreach ($rows as $row) {
            if ($this->conflictPolicy === 'skip') {
                if (!empty($row['__fd_conflict'])) {
                    continue;
                }
            }

            unset($row['__fd_conflict']);
            $result = call_user_func($this->writer, $row);
            if (is_array($result)) {
                if (isset($result['key'])) {
                    if ($result['key'] !== null) {
                        if ($result['key'] !== '') {
                            $affectedKeys[] = $result['key'];
                        }
                    }
                }
            }
            $imported++;
        }

        return [
            'imported' => $imported,
            'conflicts' => (int)$conflicts,
            'affectedKeys' => array_values(array_unique($affectedKeys, SORT_REGULAR)),
        ];
    }

    private function compile($content)
    {
        $content = str_replace(["\r\n", "\r"], "\n", trim((string)$content));
        $previewRows = [];
        $normalizedRows = [];
        $seen = [];
        $valid = 0;
        $invalid = 0;
        $conflicts = 0;
        $lineNumber = 0;

        foreach (explode("\n", $content) as $line) {
            $lineNumber++;
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            try {
                $row = $this->parseLine($line);
                $uniqueKey = $this->uniqueKey($row);
                if (isset($seen[$uniqueKey])) {
                    throw new \InvalidArgumentException('导入内容存在重复唯一键');
                }

                $seen[$uniqueKey] = true;
                $conflict = (bool)call_user_func($this->conflictChecker, $row);
                $valid++;
                if ($conflict) {
                    $conflicts++;
                }

                $row['__fd_conflict'] = $conflict;
                $normalizedRows[] = $row;
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => $conflict ? 'conflict' : 'valid',
                    'message' => $conflict ? $this->conflictMessage() : '可写入',
                ];
            } catch (\InvalidArgumentException $exception) {
                $invalid++;
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => 'error',
                    'message' => $exception->getMessage(),
                ];
            }
        }

        if ($valid + $invalid === 0) {
            $invalid = 1;
            $previewRows[] = [
                'line' => 0,
                'status' => 'error',
                'message' => '导入内容不能为空',
            ];
        }

        $preview = [
            'total' => $valid + $invalid,
            'valid' => $valid,
            'invalid' => $invalid,
            'conflicts' => $conflicts,
            'conflictPolicy' => $this->conflictPolicy,
            'rows' => $previewRows,
        ];
        $tokenState = [
            'scope' => $this->scope,
            'policy' => $this->conflictPolicy,
            'rows' => $normalizedRows,
            'preview' => $preview,
        ];
        $tokenJson = json_encode($tokenState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($tokenJson === false) {
            throw new \RuntimeException('批量导入预览无法生成稳定标识');
        }

        return [
            'preview' => $preview,
            'previewToken' => hash('sha256', $tokenJson),
            'rows' => $normalizedRows,
        ];
    }

    private function parseLine($line)
    {
        $delimiter = strpos($line, "\t") === false ? ',' : "\t";
        $values = str_getcsv($line, $delimiter);
        if (count($values) > count($this->columns)) {
            throw new \InvalidArgumentException('字段数量超过 ' . count($this->columns));
        }

        $values = array_pad($values, count($this->columns), '');
        $row = call_user_func($this->normalizer, array_combine($this->columns, $values));
        if (!is_array($row)) {
            throw new \LogicException('Batch import normalizer must return an array.');
        }

        return $row;
    }

    private function uniqueKey(array $row)
    {
        $values = [];
        foreach ($this->keyFields as $field) {
            if (!array_key_exists($field, $row)) {
                throw new \InvalidArgumentException('导入行缺少唯一键 ' . $field);
            }
            $values[] = (string)$row[$field];
        }

        return implode("\x1f", $values);
    }

    private function conflictMessage()
    {
        if ($this->conflictPolicy === 'skip') {
            return '将跳过现有记录';
        }

        if ($this->conflictPolicy === 'reject') {
            return '存在冲突，禁止提交';
        }

        return '将覆盖现有记录';
    }
}
