<?php

namespace Divoto\Lodestone\Ingest\Sinks;

use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Divoto\Lodestone\Ingest\StoredRecord;
use Divoto\Lodestone\Registry\VectorColumns;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The package's own table. It is created on the first run. */
final readonly class DocumentsTable implements Sink
{
    public function __construct(private string $table = 'documents', private ?string $connection = null) {}

    /** @param  string|null  $connection  Null = the first connection in config/lodestone.php. */
    public static function make(string $table = 'documents', ?string $connection = null): self
    {
        return new self($table, $connection);
    }

    public function prepare(Embedder $embedder): void
    {
        $connection = $this->connection();
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasTable($this->table)) {
            $schema->create($this->table, function (Blueprint $table) use ($embedder) {
                $table->id();
                $table->string('source_key')->unique();
                $table->text('content');
                $table->json('metadata')->nullable();
                $table->string('content_hash', 64)->index();
                $table->vector('embedding', $embedder->dimensions());
                $table->timestamps();
            });
        }

        $columns = app(VectorColumns::class);
        $name = $connection->getTablePrefix().$this->table;
        $column = $columns->find($connection->getPdo(), $name, 'embedding')
            ?? throw new InvalidArgumentException("The table [{$this->table}] has no vector column called embedding.");

        if ($column->dimensions !== $embedder->dimensions()) {
            throw new InvalidArgumentException("[{$this->table}] stores {$column->dimensions} dimensions, but {$embedder->model()} makes {$embedder->dimensions()}. Drop the table or build a new index to change models.");
        }

        $columns->setEmbedder($connection->getPdo(), $column, $embedder->model());
    }

    public function existing(array $keys): array
    {
        if (! $this->exists()) {
            return [];
        }

        $stored = [];

        foreach (array_chunk($keys, 200) as $some) {
            $rows = $this->query()->whereIn('source_key', $some)
                // "$" follows "#", so this range is every key that starts with "{key}#".
                ->orWhere(function (Builder $query) use ($some) {
                    foreach ($some as $key) {
                        $query->orWhere(fn (Builder $query) => $query->where('source_key', '>=', "{$key}#")->where('source_key', '<', "{$key}$"));
                    }
                })
                ->get(['source_key', 'content_hash', 'metadata']);

            foreach ($rows as $row) {
                $stored[$row->source_key] = new StoredRecord($row->content_hash, $row->metadata ?? '[]');
            }
        }

        return $stored;
    }

    public function embeddings(array $hashes): array
    {
        if (! $this->exists()) {
            return [];
        }

        $found = [];

        foreach (array_chunk($hashes, 500) as $some) {
            foreach ($this->query()->whereIn('content_hash', $some)->get(['content_hash', 'embedding']) as $row) {
                $found[$row->content_hash] ??= PackedVector::fromBytes($row->embedding);
            }
        }

        return $found;
    }

    public function write(array $records, array $hashes): void
    {
        $now = now()->toDateTimeString();

        $this->connection()->transaction(function () use ($records, $hashes, $now) {
            $rows = [];

            foreach ($records as $record) {
                if ($record->embedding === null) {
                    $this->query()->where('source_key', $record->key)->update(['metadata' => $record->metadataJson(), 'updated_at' => $now]);

                    continue;
                }

                $rows[] = [
                    'source_key' => $record->key,
                    'content' => $record->content,
                    'metadata' => $record->metadataJson(),
                    'content_hash' => $hashes[$record->key],
                    'embedding' => PackedVector::from($record->embedding),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 500) as $some) {
                $this->query()->upsert($some, 'source_key', ['content', 'metadata', 'content_hash', 'embedding', 'updated_at']);
            }
        });
    }

    public function delete(array $keys): void
    {
        foreach (array_chunk($keys, 500) as $some) {
            $this->query()->whereIn('source_key', $some)->delete();
        }
    }

    public function keys(): iterable
    {
        return $this->exists() ? $this->query()->select(['id', 'source_key'])->lazyById(5000)->pluck('source_key') : [];
    }

    private function exists(): bool
    {
        return $this->connection()->getSchemaBuilder()->hasTable($this->table);
    }

    private function query(): Builder
    {
        return $this->connection()->table($this->table);
    }

    private function connection(): VectorSqliteConnection
    {
        $name = $this->connection ?? config('lodestone.connections')[0] ?? null;
        $connection = DB::connection($name);

        return $connection instanceof VectorSqliteConnection
            ? $connection
            : throw new InvalidArgumentException("[{$name}] is not a vector connection. List it in config/lodestone.php.");
    }
}
