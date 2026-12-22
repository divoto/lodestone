<?php

namespace Divoto\Lodestone\Ingest;

/** What a sink already holds for a key: enough to tell whether it changed. */
final readonly class StoredRecord
{
    public function __construct(public string $hash, public string $metadataJson) {}
}
