<?php

namespace Divoto\Lodestone\Ingest\Contracts;

use Divoto\Lodestone\Ingest\Record;

interface Chunker
{
    /** @return iterable<Record> The record itself, or parts made with Record::chunk(). */
    public function chunk(Record $record): iterable;
}
