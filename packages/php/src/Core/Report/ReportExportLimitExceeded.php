<?php

namespace Plinth\DeckCore\Core\Report;

/** User-safe failure raised when the final export row count exceeds configured policy. */
class ReportExportLimitExceeded extends \LengthException
{
    private $limit;

    public function __construct($limit)
    {
        $this->limit = max(1, (int)$limit);
        parent::__construct('导出数据超过 ' . number_format($this->limit) . ' 行安全上限，请缩小筛选范围后重试');
    }

    public function limit()
    {
        return $this->limit;
    }
}
