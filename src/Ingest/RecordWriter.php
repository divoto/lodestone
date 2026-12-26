<?php

namespace Divoto\Lodestone\Ingest;

use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Divoto\Lodestone\Ingest\Events\BatchEmbedded;
use Divoto\Lodestone\Support\PackedVector;

/** Embeds records and stores them. Runs inside the pipeline, or in a queued job. */
final readonly class RecordWriter
{
    public function __construct(private Embedder $embedder, private Sink $sink, private int $batch = 64, private int $concurrency = 1) {}

    /**
     * Split what the records need into vectors that are already stored and texts to embed.
     *
     * @param  array<string, Record>  $records
     * @return array{array<string, string>, array<string, PackedVector>, array<string, string>} hashes by key, vectors by hash, texts by hash
     */
    public function plan(array $records): array
    {
        $hashes = array_map(fn (Record $record) => $record->hash($this->embedder->model()), $records);
        $texts = [];

        foreach ($records as $key => $record) {
            if ($record->embedding === null) {
                $texts[$hashes[$key]] = $record->content;
            }
        }

        // The same text elsewhere in the index already has its vector.
        $vectors = $texts === [] ? [] : $this->sink->embeddings(array_keys($texts));

        return [$hashes, $vectors, array_diff_key($texts, $vectors)];
    }

    /**
     * @param  array<string, Record>  $records
     * @param  array<string, bool>  $isNew  by key
     * @return bool whether the embedder answered at all, or was not needed
     */
    public function write(array $records, array $isNew, IngestResult $result): bool
    {
        [$hashes, $vectors, $texts] = $this->plan($records);
        [$embedded, $errors] = (new BatchEmbedder($this->embedder, $this->batch, $this->concurrency))->embed(array_values($texts));

        foreach (array_keys($texts) as $index => $hash) {
            if (isset($embedded[$index])) {
                $vectors[$hash] = PackedVector::from($embedded[$index]);
            }
        }

        $write = [];

        foreach ($records as $key => $record) {
            $vector = $record->embedding ?? $vectors[$hashes[$key]] ?? null;

            if ($vector === null) {
                $result->failed++;

                continue;
            }

            $write[] = $record->withEmbedding($vector);
            $isNew[$key] ? $result->added++ : $result->updated++;
        }

        if ($write !== []) {
            $this->sink->write($write, $hashes);
        }

        $result->embedded += count($embedded);
        $result->countTokens(array_intersect_key(array_values($texts), $embedded));
        $result->error = $errors === [] ? $result->error : (string) end($errors);

        event(new BatchEmbedded(count($embedded), $result));

        return $errors === [] || $embedded !== [];
    }
}
