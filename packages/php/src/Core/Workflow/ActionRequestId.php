<?php

namespace Plinth\DeckCore\Core\Workflow;

/**
 * Normalizes the stable request identity shared by side-effecting actions.
 *
 * The Core contract only validates the identifier. Persistence, idempotency
 * storage and retry coordination remain responsibilities of the host adapter.
 */
class ActionRequestId
{
    const MAX_LENGTH = 100;

    /**
     * Extract and validate a required request id from an action command.
     *
     * @param array $command Action payload.
     * @param string $field Command field carrying the request id.
     * @param string|null $missingMessage Optional host-facing missing message.
     * @param string|null $invalidMessage Optional host-facing invalid message.
     * @return string Trimmed request id.
     */
    public static function required(array $command, $field = 'request_id', $missingMessage = null, $invalidMessage = null)
    {
        $field = trim((string)$field);
        if ($field === '') {
            throw new \InvalidArgumentException('DeckCore action request id field is invalid.');
        }

        $missingMessage = $missingMessage === null
            ? 'DeckCore action request id is required.'
            : (string)$missingMessage;
        $invalidMessage = $invalidMessage === null
            ? 'DeckCore action request id is invalid.'
            : (string)$invalidMessage;

        $value = array_key_exists($field, $command) ? $command[$field] : '';
        if (!is_scalar($value)) {
            throw new \InvalidArgumentException($invalidMessage);
        }

        $requestId = trim((string)$value);
        if ($requestId === '') {
            throw new \InvalidArgumentException($missingMessage);
        }
        if (strlen($requestId) > self::MAX_LENGTH
            || preg_match('/^[A-Za-z0-9._:-]+$/D', $requestId) !== 1
        ) {
            throw new \InvalidArgumentException($invalidMessage);
        }

        return $requestId;
    }
}
