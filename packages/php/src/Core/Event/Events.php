<?php

namespace Plinth\DeckCore\Core\Event;

// Backward-compatible aggregate entry point for legacy explicit includes.
require_once __DIR__ . '/Event.php';
require_once __DIR__ . '/SchemaUpdatedEvent.php';
require_once __DIR__ . '/DataScopeRuleChangedEvent.php';
require_once __DIR__ . '/PermissionGrantedEvent.php';
require_once __DIR__ . '/PermissionRevokedEvent.php';
require_once __DIR__ . '/FieldMetadataUpdatedEvent.php';
require_once __DIR__ . '/CacheClearedEvent.php';
