<?php

namespace Divoto\Lodestone\Ingest\Sources;

use Closure;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Record;
use Illuminate\Support\LazyCollection;

/** Records from a closure or generator, for anything without its own source. */
final readonly class CallbackSource implements Source
{
    /** @param  Closure(): iterable<Record>  $callback */
    public function __construct(private Closure $callback) {}

    /** @param  Closure(): iterable<Record>  $callback */
    public static function make(Closure $callback): self
    {
        return new self($callback);
    }

    /** @return LazyCollection<int, Record> */
    public function records(): LazyCollection
    {
        return LazyCollection::make(function () {
            foreach (($this->callback)() as $record) {
                yield $record;
            }
        });
    }
}
