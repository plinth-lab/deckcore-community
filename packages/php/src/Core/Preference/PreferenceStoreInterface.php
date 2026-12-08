<?php

namespace Plinth\DeckCore\Core\Preference;

/** Stores per-user table layout preferences independently from business records. */
interface PreferenceStoreInterface
{
    public function get(array $scope);

    /** Persist a payload, optionally only when the stored revision matches the caller's revision. */
    public function save(array $scope, array $payload, $expectedRevision = null);

    public function reset(array $scope);
}
