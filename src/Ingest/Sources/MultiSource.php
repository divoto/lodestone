<?php

namespace Divoto\Lodestone\Ingest\Sources;

use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Record;
use Illuminate\Support\LazyCollection;

/**
 * Several sources in one index. Name them to keep their keys apart:
 * new MultiSource(['faq' => $faqs, 'posts' => $posts]) stores "faq:1" and "posts:1".
 */
final readonly class MultiSource implements Source
{
    /** @param  array<array-key, Source>  $sources */
    public function __construct(private array $sources) {}

    /** @return LazyCollection<int, Record> */
    public function records(): LazyCollection
    {
        return new LazyCollection(function () {
            foreach ($this->sources as $name => $source) {
                foreach ($source->records() as $record) {
                    yield is_string($name)
                        ? new Record("{$name}:{$record->key}", $record->content, $record->metadata, $record->embedding, $record->updatedAt)
                        : $record;
                }
            }
        });
    }
}
