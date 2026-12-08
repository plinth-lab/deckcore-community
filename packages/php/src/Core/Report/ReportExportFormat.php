<?php

namespace Plinth\DeckCore\Core\Report;

use Plinth\DeckCore\Core\Exception\DeckCoreApiException;

/**
 * Normalizes the public report download format contract.
 *
 * Excel is the default because it preserves report structure and numeric/date
 * types. CSV remains an explicit compatibility format for downstream tools.
 */
class ReportExportFormat
{
    /**
     * @param mixed $value Requested format from the HTTP payload.
     * @return string Either excel or csv.
     * @throws DeckCoreApiException When the caller sends an unsupported format.
     */
    public static function normalize($value = null)
    {
        $format = strtolower(trim((string)$value));
        if ($format === '' || $format === 'excel' || $format === 'xlsx') {
            return 'excel';
        }
        if ($format === 'csv') {
            return 'csv';
        }
        throw DeckCoreApiException::validation('导出格式不支持', [
            '__fd_export_format' => ['仅支持 Excel 或 CSV'],
        ]);
    }
}
