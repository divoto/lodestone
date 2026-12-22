<?php

namespace Divoto\Lodestone\Ingest\Events;

use Divoto\Lodestone\Ingest\IngestResult;

final readonly class BatchEmbedded
{
    public function __construct(public int $texts, public IngestResult $result) {}
}
