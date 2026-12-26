<?php

namespace Divoto\Lodestone\Ingest\Contracts;

use Divoto\Lodestone\Ingest\Record;

interface Source
{
    /** @return iterable<Record> Yield lazily, so large sources never sit in memory. */
    public function records(): iterable;
}
