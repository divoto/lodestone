<?php

namespace Divoto\Lodestone\Ingest;

use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/** One batch of a queued ingest. */
final class IngestRecords implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /**
     * @param  array<string, Record>  $records
     * @param  array<string, bool>  $isNew
     */
    public function __construct(private array $records, private array $isNew, private Embedder $embedder, private Sink $sink, private int $batchSize) {}

    public function handle(): void
    {
        $result = new IngestResult;
        (new RecordWriter($this->embedder, $this->sink, $this->batchSize))->write($this->records, $this->isNew, $result);

        if ($result->failed > 0) {
            // The records that worked are stored, so a retry only reuses their vectors.
            throw new RuntimeException("{$result->failed} records could not be embedded: {$result->error}");
        }
    }
}
