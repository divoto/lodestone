<?php

namespace Divoto\Lodestone\Ingest\Sources;

use Closure;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Record;
use Illuminate\Support\Arr;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

/** A source that reads rows. Name the fields to use, or turn rows into records yourself with map(). */
abstract class RowSource implements Source
{
    /** @var (Closure(array<string, mixed>): (Record|null))|null */
    private ?Closure $map = null;

    /**
     * Fields may use dots to reach into nested data.
     *
     * @param  string|null  $key  The field with a stable id.
     * @param  string|list<string>  $content  Fields to embed, joined with line breaks.
     * @param  list<string>  $metadata  Fields to keep for filtering.
     * @param  string|null  $embedding  A field with a ready-made vector, as an array or JSON.
     * @param  string  $prefix  Put before each key, so ids from different places cannot clash.
     */
    public function __construct(
        private readonly ?string $key,
        private readonly string|array $content,
        private readonly array $metadata,
        private readonly ?string $embedding,
        private readonly string $prefix,
    ) {}

    /** @return iterable<int, array<string, mixed>> by row number */
    abstract protected function rows(): iterable;

    /**
     * @param  Closure(array<string, mixed>): (Record|null)  $map  Return null to leave a row out.
     */
    public function map(Closure $map): static
    {
        $this->map = $map;

        return $this;
    }

    /** @return LazyCollection<int, Record> */
    public function records(): LazyCollection
    {
        return new LazyCollection(function () {
            foreach ($this->rows() as $number => $row) {
                $record = $this->map === null ? $this->toRecord($row, $number) : ($this->map)($row);

                if ($record !== null) {
                    yield $record;
                }
            }
        });
    }

    /** @param  array<string, mixed>  $row */
    private function toRecord(array $row, int $number): Record
    {
        if ($this->key === null || $this->content === []) {
            throw new InvalidArgumentException('Name the key and content fields, or use map() to build the records.');
        }

        $key = $this->field($row, $this->key, $number);

        if (! is_scalar($key) || (string) $key === '') {
            throw new InvalidArgumentException("Row {$number} has no usable key in [{$this->key}].");
        }

        $content = array_map(fn (string $field) => $this->field($row, $field, $number), (array) $this->content);
        $metadata = [];

        foreach ($this->metadata as $field) {
            $metadata[$field] = $this->field($row, $field, $number);
        }

        $embedding = $this->embedding === null ? null : $this->field($row, $this->embedding, $number);

        return new Record(
            $this->prefix.$key,
            implode("\n", array_filter(array_map(fn ($value) => is_scalar($value) ? (string) $value : '', $content), fn (string $value) => $value !== '')),
            $metadata,
            is_string($embedding) ? json_decode($embedding, true, flags: JSON_THROW_ON_ERROR) : $embedding,
        );
    }

    /** @param  array<string, mixed>  $row */
    private function field(array $row, string $field, int $number): mixed
    {
        return Arr::has($row, $field)
            ? Arr::get($row, $field)
            : throw new InvalidArgumentException("Row {$number} has no field [{$field}]. It has: ".implode(', ', array_keys($row)).'.');
    }
}
