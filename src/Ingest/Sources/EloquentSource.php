<?php

namespace Divoto\Lodestone\Ingest\Sources;

use Closure;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Record;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;

/** Models from any query, read in pages by id. */
final readonly class EloquentSource implements Source
{
    /**
     * @param  Builder<covariant Model>  $query
     * @param  Closure(Model): (Record|null)  $map  Return null to leave a model out.
     */
    public function __construct(private Builder $query, private Closure $map, private int $pageSize = 500) {}

    /**
     * @param  Builder<covariant Model>|class-string<Model>  $query
     * @param  Closure(Model): (Record|null)  $map
     */
    public static function make(Builder|string $query, Closure $map, int $pageSize = 500): self
    {
        return new self(is_string($query) ? $query::query() : $query, $map, $pageSize);
    }

    /** @return LazyCollection<int, Record> */
    public function records(): LazyCollection
    {
        return LazyCollection::make(function () {
            foreach ($this->query->clone()->lazyById($this->pageSize) as $model) {
                if (($record = ($this->map)($model)) !== null) {
                    yield $record;
                }
            }
        });
    }
}
