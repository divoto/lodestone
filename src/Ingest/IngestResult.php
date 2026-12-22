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

    /** Texts sent to the embedder. Lower than added + updated when text repeats or only metadata changed. */
    public int $embedded = 0;

    /** Roughly, at four characters a token. */
    public int $estimatedTokens = 0;

    /** The last embedding error, if any record failed. */
    public ?string $error = null;
}
