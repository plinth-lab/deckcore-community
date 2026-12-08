<?php

namespace Plinth\DeckCore\Core\Audit;

/**
 * Append-only persistence & query contract for DeckCore global audit logs.
 *
 * Intentionally exposes NO single-row update or delete method to preserve audit integrity.
 * Only retention-policy cleanup via purgeBefore() is permitted.
 */
interface AuditRepositoryInterface
{
    /**
     * Append a new immutable audit event and return the persisted record.
     *
     * @param array $entry
     * @return array
     */
    public function append(array $entry);

    /**
     * Fetch a single audit log entry by ID within a node.
     *
     * @param int|string $id
     * @param string $nodeKey
     * @return array|null
     */
    public function findById($id, $nodeKey = 'default');

    /**
     * Paginated multi-criteria audit search.
     *
     * @param array $filters Keys: category, action, operator_key, target_type, target_id, result, request_id, from, to, page, pageSize
     * @param string $nodeKey
     * @return array{items:array,total:int,page:int,pageSize:int}
     */
    public function search(array $filters = [], $nodeKey = 'default');

    /**
     * Fetch bounded rows for compliant audit CSV export.
     *
     * @param array $filters
     * @param string $nodeKey
     * @param int $maxRows
     * @return array
     */
    public function exportRows(array $filters = [], $nodeKey = 'default', $maxRows = 5000);

    /**
     * Retention cleanup: delete audit entries older than $cutoffDatetime (YYYY-MM-DD HH:MM:SS).
     *
     * @param string $cutoffDatetime
     * @param string $nodeKey
     * @return int Number of purged rows
     */
    public function purgeBefore($cutoffDatetime, $nodeKey = 'default');
}
