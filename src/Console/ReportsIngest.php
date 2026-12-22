<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Ingest\Events\BatchEmbedded;
use Divoto\Lodestone\Ingest\IngestResult;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

trait ReportsIngest
{
    private bool $running = false;

    /**
     * Print progress with -v while the work runs.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function withProgress(callable $work): mixed
    {
        Event::listen(BatchEmbedded::class, function (BatchEmbedded $event) {
            if ($this->running && $this->output->isVerbose()) {
                $this->line("  {$event->result->added} added, {$event->result->updated} updated, {$event->result->failed} failed");
            }
        });

        try {
            $this->running = true;

            return $work();
        } finally {
            $this->running = false;
        }
    }

    private function showCounts(IngestResult $result, bool $queued = false): void
    {
        $counts = ['Added' => $result->added, 'Updated' => $result->updated, 'Skipped' => $result->skipped, 'Pruned' => $result->pruned, 'Failed' => $result->failed];
        $counts = $queued ? ['Queued' => $result->queued] + $counts : $counts;

        $this->table(array_keys($counts), [array_values($counts)]);
        $this->line("Texts embedded: {$result->embedded}, about {$result->estimatedTokens} tokens.");
    }

    private function number(string $option): ?int
    {
        $value = $this->option($option);

        if ($value === null) {
            return null;
        }

        return ctype_digit((string) $value) && $value > 0
            ? (int) $value
            : throw new InvalidArgumentException("--{$option} must be a whole number above 0.");
    }
}
