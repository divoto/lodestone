<?php

namespace Divoto\Lodestone\Ingest\Events;

final readonly class IngestStarted
{
    public function __construct(public string $model, public bool $dryRun) {}
}
