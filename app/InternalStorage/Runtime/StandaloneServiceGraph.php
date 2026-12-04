<?php

require_once __DIR__ . '/../../Storage/InternalStorageContext.php';

/** Immutable inactive application graph built from one SQLite storage context. */
final class StandaloneServiceGraph
{
    /** @param array<string,object> $api @param array<string,object> $admin @param array<string,object> $sqlParser */
    public function __construct(
        public readonly InternalStorageContext $storage,
        public readonly array $api,
        public readonly array $admin,
        public readonly array $sqlParser,
        public readonly array $identity
    ) {}
}
