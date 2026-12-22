<?php

namespace Divoto\Lodestone\Ingest;

use Divoto\Lodestone\Ingest\Chunkers\NoChunker;
use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Events\IngestFinished;
use Divoto\Lodestone\Ingest\Events\IngestStarted;
use Divoto\Lodestone\Ingest\Sinks\DocumentsTable;
use Divoto\Lodestone\Ingest\Sinks\EloquentModel;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Source -> Chunker -> Embedder -> Sink, embedding only what is new or changed.
 */
final class Pipeline
{
    /** Give up when this many flushes in a row embed nothing: the provider is down or refuses us. */
    private const MAX_FAILED_FLUSHES = 3;

    private Chunker $chunker;

    private ?Embedder $embedder = null;

    private ?Sink $sink = null;

    private int $batch = 64;

    private int $concurrency = 1;

    private ?int $limit = null;

    private bool $prune = false;

    private bool $dryRun = false;

    private bool $queue = false;

    private int $failedFlushes = 0;

    /** @var array<string, array{Record, bool}> records to embed and write, and whether they are new */
    private array $pending = [];

    /** @var array<string, true> stored keys to delete, once their vectors can no longer be reused */
    private array $leftovers = [];

    /** @var array<string, true> hashes a dry run has already counted */
    private array $counted = [];

    public function __construct(private readonly Source $source)
    {
        $this->chunker = new NoChunker;
    }

    public function chunk(Chunker $chunker): self
    {
        $this->chunker = $chunker;

        return $this;
    }

    public function embedUsing(Embedder $embedder): self
    {
        $this->embedder = $embedder;

        return $this;
    }

    /** @param  Sink|class-string<Model>  $sink  A model class works when its columns have the usual names. */
    public function into(Sink|string $sink): self
    {
        $this->sink = is_string($sink) ? EloquentModel::make($sink) : $sink;

        return $this;
    }

    /** How many texts go to the embedder in one request. */
    public function batch(int $size): self
    {
        $this->batch = max(1, $size);

        return $this;
    }

    /** Requests at the same time. Helps with hosted APIs. A local model is usually busy with one. */
    public function concurrency(int $requests): self
    {
        $this->concurrency = max(1, $requests);

        return $this;
    }

    /** Read only the first records of the source. */
    public function limit(?int $records): self
    {
        $this->limit = $records;

        return $this;
    }

    /** Delete stored records that the source no longer has. */
    public function prune(bool $prune = true): self
    {
        $this->prune = $prune;

        return $this;
    }

    /** Embed in queued jobs, one per batch. The source is still read here. */
    public function queue(bool $queue = true): self
    {
        $this->queue = $queue;

        return $this;
    }

    /** Count what would happen, without embedding or writing anything. */
    public function dryRun(bool $dryRun = true): self
    {
        $this->dryRun = $dryRun;

        return $this;
    }

    public function run(): IngestResult
    {
        if ($this->prune && $this->limit !== null) {
            throw new InvalidArgumentException('Pruning needs the whole source, so it cannot be combined with a limit.');
        }

        $embedder = $this->embedder ??= app(Embedder::class);
        $sink = $this->sink ??= new DocumentsTable;
        $result = new IngestResult;
        [$this->pending, $this->leftovers, $this->counted, $this->failedFlushes] = [[], [], [], 0];
        $seen = [];

        event(new IngestStarted($embedder->model(), $this->dryRun));

        if (! $this->dryRun) {
            $sink->prepare($embedder);
        }

        $records = (new LazyCollection(function (): Generator {
            yield from $this->source->records();
        }))
            ->when($this->limit !== null, fn (LazyCollection $records) => $records->take((int) $this->limit));

        foreach ($records->chunk($this->batch) as $group) {
            $chunks = $this->chunks($group->all());
            $existing = $sink->existing(array_keys($chunks));

            $this->compare(array_replace([], ...array_values($chunks)), $existing, $embedder, $sink, $result);

            if ($this->prune) {
                foreach ($chunks as $parts) {
                    foreach ($parts as $part) {
                        $seen[md5($part->key, true)] = true;
                    }
                }
            }

            if (count($this->pending) >= $this->batch * $this->concurrency) {
                $this->flush($embedder, $sink, $result);
            }
        }

        $this->flush($embedder, $sink, $result);

        if ($this->prune) {
            $this->pruneMissing($seen, $sink, $result);
        }

        event(new IngestFinished($result, $this->dryRun));

        return $result;
    }

    /**
     * @param  array<int, Record>  $records
     * @return array<string, array<string, Record>> chunks by key, by source key
     */
    private function chunks(array $records): array
    {
        $chunks = [];

        foreach ($records as $record) {
            if (preg_match('/#\d+$/', $record->key)) {
                throw new InvalidArgumentException("The key [{$record->key}] ends like a chunk number. Use another form, such as \"page-3\".");
            }

            $chunks[$record->key] = [];

            foreach ($this->chunker->chunk($record) as $part) {
                if (trim($part->content) !== '' || $part->embedding !== null) {
                    $chunks[$record->key][$part->key] = $part;
                }
            }
        }

        return $chunks;
    }

    /**
     * @param  array<string, Record>  $records
     * @param  array<string, StoredRecord>  $existing
     */
    private function compare(array $records, array $existing, Embedder $embedder, Sink $sink, IngestResult $result): void
    {
        $newMetadata = [];

        foreach ($records as $key => $record) {
            $stored = $existing[$key] ?? null;

            if ($stored?->hash !== $record->hash($embedder->model())) {
                $this->pending[$key] = [$record, $stored === null];
            } elseif (! $stored->hasMetadataOf($record)) {
                $newMetadata[] = new Record($record->key, $record->content, $record->metadata, null, $record->updatedAt);
            } else {
                $result->skipped++;
            }
        }

        $result->updated += count($newMetadata);

        // A record that got shorter, or empty, leaves chunks behind.
        $leftovers = array_diff_key($existing, $records);
        $result->pruned += count($leftovers);

        if (! $this->dryRun) {
            $this->leftovers += array_fill_keys(array_keys($leftovers), true);
            $newMetadata === [] ?: $sink->write($newMetadata, []);
        }
    }

    private function flush(Embedder $embedder, Sink $sink, IngestResult $result): void
    {
        $this->storePending($embedder, $sink, $result);

        if ($this->leftovers !== []) {
            $sink->delete(array_map(strval(...), array_keys($this->leftovers)));
            $this->leftovers = [];
        }
    }

    private function storePending(Embedder $embedder, Sink $sink, IngestResult $result): void
    {
        [$pending, $this->pending] = [$this->pending, []];

        if ($pending === []) {
            return;
        }

        $records = array_map(fn (array $item) => $item[0], $pending);
        $isNew = array_map(fn (array $item) => $item[1], $pending);
        $writer = new RecordWriter($embedder, $sink, $this->batch, $this->concurrency);

        if ($this->dryRun) {
            $texts = array_diff_key($writer->plan($records)[2], $this->counted);
            $this->counted += array_fill_keys(array_keys($texts), true);
            $result->added += count(array_filter($isNew));
            $result->updated += count($isNew) - count(array_filter($isNew));
            $result->embedded += count($texts);
            $result->countTokens($texts);

            return;
        }

        if ($this->queue) {
            foreach (array_chunk($records, $this->batch, preserve_keys: true) as $some) {
                IngestRecords::dispatch($some, array_intersect_key($isNew, $some), $embedder, $sink, $this->batch);
                $result->queued += count($some);
            }

            return;
        }

        $this->failedFlushes = $writer->write($records, $isNew, $result) ? 0 : $this->failedFlushes + 1;

        if ($this->failedFlushes >= self::MAX_FAILED_FLUSHES) {
            throw new RuntimeException("Embedding keeps failing, so the run stopped. What was stored is kept, and the next run continues from there. Last error: {$result->error}");
        }
    }

    /** @param  array<string, true>  $seen */
    private function pruneMissing(array $seen, Sink $sink, IngestResult $result): void
    {
        $missing = [];

        foreach ($sink->keys() as $key) {
            if (! isset($seen[md5($key, true)])) {
                $missing[] = $key;
            }
        }

        if ($missing !== [] && $seen === []) {
            throw new RuntimeException('The source returned nothing, so pruning would empty the index. Nothing was pruned.');
        }

        $result->pruned += count($missing);

        if (! $this->dryRun && $missing !== []) {
            $sink->delete($missing);
        }
    }
}
