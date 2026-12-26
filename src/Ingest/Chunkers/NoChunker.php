<?php

namespace Divoto\Lodestone\Ingest\Chunkers;

use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Record;

/** Stores each record whole. */
final readonly class NoChunker implements Chunker
{
    /** @return list<Record> */
    public function chunk(Record $record): array
    {
        return [$record];
    }
}
