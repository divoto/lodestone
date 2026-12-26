<?php

namespace Divoto\Lodestone\Ingest;

/** Running totals, counted in stored records (chunks, when a chunker is used). */
final class IngestResult
{
    public int $added = 0;

    public int $updated = 0;

    public int $skipped = 0;

    public int $pruned = 0;

    public int $failed = 0;

    /** Handed to jobs, when queued. They are counted there, not here. */
    public int $queued = 0;

    /** Texts sent to the embedder. Lower than added + updated when text repeats or only metadata changed. */
    public int $embedded = 0;

    /** Roughly, at four characters a token. */
    public int $estimatedTokens = 0;

    /** The last embedding error, if any record failed. */
    public ?string $error = null;

    /** @param  array<array-key, string>  $texts */
    public function countTokens(array $texts): void
    {
        $this->estimatedTokens += (int) array_sum(array_map(fn (string $text) => ceil(mb_strlen($text) / 4), $texts));
    }
}
