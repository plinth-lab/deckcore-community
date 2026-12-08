<?php

namespace Plinth\DeckCore\Core\Response;

use Plinth\DeckCore\Core\Http\RequestContext;
use Plinth\DeckCore\Core\Http\ResponseSpec;

/**
 * Framework-agnostic NDJSON frame encoder for chunked report and lookup streams.
 *
 * Streams metadata, columnar row chunks, and a completion marker so browsers
 * can parse 100k+ row datasets incrementally without duplicating column keys.
 * Supports both in-memory arrays and PHP Generators (constant memory) as well
 * as incremental RFC 1952 streaming gzip (`ZLIB_SYNC_FLUSH`).
 */
class ChunkedNdjsonEncoder
{
    /**
     * Yield NDJSON-encoded frames in transport order.
     *
     * Supports `$result['rows']` as either an array or a `\Traversable` (Generator)
     * so 100k+ row reports stream with bounded memory instead of materializing
     * the entire dataset in PHP RAM.
     *
     * @param array $result Report result containing rows (array|\Traversable) and optional summary/rowColumns.
     * @param int $chunkSize Maximum rows per chunk frame.
     * @param callable|null $frameProducer Optional custom generator returning raw frame arrays.
     * @return \Generator
     */
    public static function frames(array $result, $chunkSize = 1000, ?callable $frameProducer = null)
    {
        $chunkSize = max(1, (int)$chunkSize);
        if ($frameProducer !== null) {
            foreach (call_user_func($frameProducer) as $frame) {
                yield self::encodeFrame(is_array($frame) && array_key_exists('type', $frame) ? $frame : ['type' => 'done']);
            }
            return;
        }

        $rows = isset($result['rows']) && (is_array($result['rows']) || $result['rows'] instanceof \Traversable)
            ? $result['rows']
            : [];
        $summary = isset($result['summary']) && is_array($result['summary']) ? $result['summary'] : [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['__fd_report_row_id']) && $row['__fd_report_row_id'] === '__sum') {
                    if (empty($summary)) {
                        $summary = $row;
                    }
                    break;
                }
            }
        }

        $declaredColumns = isset($result['rowColumns']) && is_array($result['rowColumns'])
            ? array_values($result['rowColumns'])
            : [];

        $meta = $result;
        unset($meta['rows'], $meta['rowColumns']);
        $meta['summary'] = $summary;
        yield self::encodeFrame([
            'type' => 'meta',
            'ret' => 1,
            'msg' => 'ok',
            'content' => $meta,
        ]);

        // For array inputs without declared rowColumns, scan keys upfront; for Generators,
        // infer columns lazily from the first yielded row to keep peak memory O(chunkSize).
        $columns = !empty($declaredColumns)
            ? $declaredColumns
            : (is_array($rows) ? self::rowColumns($rows) : []);
        $columnsEmitted = false;
        $chunk = [];

        foreach ($rows as $row) {
            if (is_array($row) && isset($row['__fd_report_row_id']) && $row['__fd_report_row_id'] === '__sum') {
                continue;
            }
            if (empty($columns) && is_array($row)) {
                $columns = array_keys($row);
            }
            $chunk[] = $row;
            if (count($chunk) >= $chunkSize) {
                yield self::encodeFrame(self::rowsFrame($columns, $chunk, !$columnsEmitted));
                $columnsEmitted = true;
                $chunk = [];
            }
        }
        if (!empty($chunk)) {
            yield self::encodeFrame(self::rowsFrame($columns, $chunk, !$columnsEmitted));
        }
        yield self::encodeFrame(['type' => 'done']);
    }

    /**
     * Build a streaming ResponseSpec for non-TP5 frameworks (TP8, Laravel, PSR-7, SAPI).
     *
     * Options:
     * - `gzip` (`'auto'|bool`, default `'auto'`): stream-compress via `deflate_init(ZLIB_ENCODING_GZIP)`
     *   with `ZLIB_SYNC_FLUSH` per frame when client accepts gzip and `ext-zlib` is available.
     * - `gzipLevel` (`int`, 1..9, default `5`): deflate compression level.
     * - `request` (`RequestContext|null`): optional request used to inspect `Accept-Encoding`.
     *
     * @param array $result
     * @param int $chunkSize
     * @param callable|null $frameProducer
     * @param array $options
     * @return ResponseSpec
     */
    public static function toResponseSpec(
        array $result,
        $chunkSize = 1000,
        ?callable $frameProducer = null,
        array $options = []
    ) {
        return self::streamFrames(
            function () use ($result, $chunkSize, $frameProducer) {
                return self::frames($result, $chunkSize, $frameProducer);
            },
            $options
        );
    }

    /**
     * Build a streaming NDJSON ResponseSpec from any frame/line generator, with optional streaming gzip.
     *
     * Each yielded item may be either a pre-encoded NDJSON string or a raw frame array.
     * Using `ZLIB_SYNC_FLUSH` after every chunk keeps progressive browser rendering responsive
     * while preserving the LZ77 sliding dictionary across frames (~90%+ compression on tabular data).
     *
     * @param callable $frameSource Callable returning iterable of frame arrays or NDJSON strings.
     * @param array $options Optional keys: `gzip` (`'auto'|bool`), `gzipLevel` (`1..9`), `request` (`RequestContext`).
     * @return ResponseSpec
     */
    public static function streamFrames(callable $frameSource, array $options = [])
    {
        $gzipLevel = self::resolveGzipLevel($options);
        $headers = [
            'Content-Type' => 'application/x-ndjson; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Accel-Buffering' => 'no',
            'Vary' => 'Accept-Encoding',
        ];
        if ($gzipLevel > 0) {
            $headers['Content-Encoding'] = 'gzip';
        }

        return ResponseSpec::stream(
            function () use ($frameSource, $gzipLevel) {
                $deflate = $gzipLevel > 0
                    ? @deflate_init(ZLIB_ENCODING_GZIP, ['level' => $gzipLevel])
                    : false;

                foreach (call_user_func($frameSource) as $item) {
                    $line = is_array($item) ? self::encodeFrame($item) : (string)$item;
                    if ($deflate !== false) {
                        $compressed = deflate_add($deflate, $line, ZLIB_SYNC_FLUSH);
                        if ($compressed !== false && $compressed !== '') {
                            echo $compressed;
                        }
                    } else {
                        echo $line;
                    }
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                    if (connection_aborted()) {
                        return;
                    }
                }

                if ($deflate !== false) {
                    $tail = deflate_add($deflate, '', ZLIB_FINISH);
                    if ($tail !== false && $tail !== '') {
                        echo $tail;
                    }
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                }
            },
            200,
            $headers
        );
    }

    /**
     * Resolve effective gzip compression level (0 means disabled).
     *
     * @param array $options
     * @return int
     */
    public static function resolveGzipLevel(array $options = [])
    {
        $gzipOpt = array_key_exists('gzip', $options) ? $options['gzip'] : 'auto';
        if ($gzipOpt === false || $gzipOpt === 0 || $gzipOpt === 'off' || $gzipOpt === 'none') {
            return 0;
        }
        if (!function_exists('deflate_init') || !defined('ZLIB_ENCODING_GZIP')) {
            return 0;
        }
        if (self::zlibOutputCompressionEnabled()) {
            return 0;
        }
        if ($gzipOpt !== true) {
            $acceptEncoding = self::resolveAcceptEncoding($options);
            if ($acceptEncoding === '' || stripos($acceptEncoding, 'gzip') === false) {
                return 0;
            }
        }
        $level = isset($options['gzipLevel']) ? (int)$options['gzipLevel'] : 5;
        return max(1, min(9, $level));
    }

    private static function resolveAcceptEncoding(array $options)
    {
        if (isset($options['request']) && $options['request'] instanceof RequestContext) {
            return (string)$options['request']->header('accept-encoding', '');
        }
        return isset($_SERVER['HTTP_ACCEPT_ENCODING']) ? (string)$_SERVER['HTTP_ACCEPT_ENCODING'] : '';
    }

    private static function zlibOutputCompressionEnabled()
    {
        $val = ini_get('zlib.output_compression');
        if ($val === false || $val === '' || $val === '0' || strtolower((string)$val) === 'off') {
            return false;
        }
        return true;
    }

    private static function encodeFrame(array $frame)
    {
        return json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * @param array $rows
     * @return string[]
     */
    private static function rowColumns(array $rows)
    {
        $columns = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (isset($row['__fd_report_row_id']) && $row['__fd_report_row_id'] === '__sum')) {
                continue;
            }
            foreach (array_keys($row) as $column) {
                if (!isset($columns[$column])) {
                    $columns[$column] = true;
                }
            }
        }
        return array_keys($columns);
    }

    /**
     * @param string[] $columns
     * @param array $chunk
     * @param bool $includeColumns Emit column header only on the first chunk frame to reduce payload size.
     * @return array
     */
    private static function rowsFrame(array $columns, array $chunk, $includeColumns = true)
    {
        if (empty($columns)) {
            return ['type' => 'rows', 'rows' => $chunk];
        }
        $alignedRows = [];
        foreach ($chunk as $row) {
            if (is_array($row) && array_key_exists(0, $row) && count($row) === count($columns) && !isset($row[$columns[0]])) {
                // Already positional tuple row (zero re-indexing overhead for high-volume generators).
                $alignedRows[] = $row;
                continue;
            }
            $aligned = [];
            foreach ($columns as $column) {
                $aligned[] = isset($row[$column]) ? $row[$column] : null;
            }
            $alignedRows[] = $aligned;
        }
        $frame = [
            'type' => 'rows',
            'rows' => $alignedRows,
        ];
        if ($includeColumns) {
            $frame['columns'] = $columns;
        }
        return $frame;
    }
}
