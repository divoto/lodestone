<?php

namespace Divoto\Lodestone\Ingest\Sinks;

use Closure;
use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Divoto\Lodestone\Ingest\Record;
use Divoto\Lodestone\Ingest\StoredRecord;
use Divoto\Lodestone\Registry\VectorColumns;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;

/**
 * Your own model. It is saved the normal way, so casts and events work.
 *
 * Its table needs a unique "source_key", a "content_hash" of 64 characters and the vector
 * column with the AsVector cast. A "metadata" JSON column is how metadata-only changes are noticed.
 */
final readonly class EloquentModel implements Sink
{
    use FindsChunks;

    /**
     * @param  class-string<Model>  $model
     * @param  (Closure(Record): array<string, mixed>)|null  $attributes
     */
    public function __construct(private string $model, private ?Closure $attributes, private string $vectorColumn, private ?string $metadataColumn) {}

    /**
     * @param  class-string<Model>  $model
     * @param  (Closure(Record): array<string, mixed>)|null  $attributes  Null = fill "content".
     * @param  string|null  $metadataColumn  Null = the table has none.
     */
    public static function make(string $model, ?Closure $attributes = null, string $vectorColumn = 'embedding', ?string $metadataColumn = 'metadata'): self
    {
        return new self($model, $attributes, $vectorColumn, $metadataColumn);
    }

    public function prepare(Embedder $embedder): void
    {
        $model = new $this->model;
        $connection = $model->getConnection();

        if (! $connection instanceof VectorSqliteConnection) {
            return; // pgvector checks the dimensions itself
        }

        $columns = app(VectorColumns::class);
        $column = $columns->find($connection->getPdo(), $connection->getTablePrefix().$model->getTable(), $this->vectorColumn)
            ?? throw new InvalidArgumentException("The table [{$model->getTable()}] has no vector column called {$this->vectorColumn}. Create it in a migration with \$table->vector().");

        if ($column->dimensions !== $embedder->dimensions()) {
            throw new InvalidArgumentException("[{$model->getTable()}] stores {$column->dimensions} dimensions, but {$embedder->model()} makes {$embedder->dimensions()}.");
        }

        $columns->setEmbedder($connection->getPdo(), $column, $embedder->model());
    }

    public function existing(array $keys): array
    {
        $stored = [];
        $columns = array_filter(['source_key', 'content_hash', $this->metadataColumn]);

        foreach (array_chunk($keys, 200) as $some) {
            $query = $this->query();
            $this->whereKeyOrChunk($query, 'source_key', $some, $query->getModel()->getConnection()->getDriverName() === 'sqlite');
            $wanted = array_fill_keys($some, true);

            foreach ($query->toBase()->get($columns) as $row) {
                if ($this->isKeyOrChunk($row->source_key, $wanted)) {
                    $metadata = $this->metadataColumn === null ? null : json_decode($row->{$this->metadataColumn} ?? '[]', true);
                    $stored[$row->source_key] = new StoredRecord($row->content_hash, $metadata);
                }
            }
        }

        return $stored;
    }

    public function embeddings(array $hashes): array
    {
        $found = [];

        foreach (array_chunk($hashes, 500) as $some) {
            foreach ($this->query()->whereIn('content_hash', $some)->get() as $model) {
                $vector = $model->getAttribute($this->vectorColumn);

                if (is_array($vector) || $vector instanceof Arrayable) {
                    $found[$model->getAttribute('content_hash')] ??= PackedVector::from($vector);
                }
            }
        }

        return $found;
    }

    public function write(array $records, array $hashes): void
    {
        (new $this->model)->getConnection()->transaction(function () use ($records, $hashes) {
            $keys = array_map(fn (Record $record) => $record->key, $records);
            $models = $this->query()->whereIn('source_key', $keys)->get()->keyBy('source_key');

            foreach ($records as $record) {
                $model = $models[$record->key] ?? new $this->model;
                $model->forceFill([
                    'source_key' => $record->key,
                    ...($this->metadataColumn === null ? [] : [$this->metadataColumn => $this->metadataFor($model, $record)]),
                    ...($this->attributes === null ? ['content' => $record->content] : ($this->attributes)($record)),
                ]);

                if ($record->embedding !== null) {
                    $model->forceFill([$this->vectorColumn => PackedVector::from($record->embedding), 'content_hash' => $hashes[$record->key]]);
                }

                $model->save();
            }
        });
    }

    public function delete(array $keys): void
    {
        foreach (array_chunk($keys, 500) as $some) {
            $this->query()->whereIn('source_key', $some)->get()->each->forceDelete();
        }
    }

    public function keys(): iterable
    {
        foreach ($this->query()->select([(new $this->model)->getKeyName(), 'source_key'])->lazyById(5000) as $model) {
            yield $model->getAttribute('source_key');
        }
    }

    /**
     * The rows that the application itself would see, with the model's scopes.
     *
     * @return Builder<Model>
     */
    public function visible(): Builder
    {
        return $this->model::query();
    }

    /** @return array{class-string<Model>, SerializableClosure|null, string, string|null} */
    public function __serialize(): array
    {
        return [$this->model, $this->attributes === null ? null : new SerializableClosure($this->attributes), $this->vectorColumn, $this->metadataColumn];
    }

    /** @param  array{class-string<Model>, SerializableClosure|null, string, string|null}  $data */
    public function __unserialize(array $data): void
    {
        [$this->model, , $this->vectorColumn, $this->metadataColumn] = $data;
        $this->attributes = $data[1]?->getClosure();
    }

    /** @return array<string, mixed>|string JSON, unless the model has a cast that makes it. */
    private function metadataFor(Model $model, Record $record): array|string
    {
        return $model->hasCast((string) $this->metadataColumn) ? $record->metadata : $record->metadataJson();
    }

    /**
     * Scopes would hide rows, such as soft-deleted ones, that still hold their key.
     *
     * @return Builder<Model>
     */
    private function query(): Builder
    {
        return $this->model::query()->withoutGlobalScopes();
    }
}
