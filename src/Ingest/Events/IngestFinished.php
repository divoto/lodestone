<?php

namespace Divoto\Lodestone\Ingest\Events;

use Divoto\Lodestone\Ingest\IngestResult;

final readonly class IngestFinished
{
    public function __construct(public IngestResult $result, public bool $dryRun) {}
}
