<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Index\IndexRegistry;
use Divoto\Lodestone\Ingest\Events\BatchEmbedded;
use Illuminate\Console\Command;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;

class IngestCommand extends Command
{
    protected $signature = 'vector:ingest
        {index : The name in config/lodestone.php}
        {--prune : Delete stored records that the source no longer has}
        {--queue : Embed in queued jobs}
        {--batch=64 : Texts per embedding request}
        {--concurrency=1 : Embedding requests at the same time}
        {--limit= : Read only the first records of the source}
        {--dry-run : Show what would happen, without embedding or writing}';

    protected $description = 'Embed new and changed records into an index';

    private bool $running = false;

    public function handle(IndexRegistry $indexes, Dispatcher $events): int
    {
        $this->running = true;
        $events->listen(BatchEmbedded::class, function (BatchEmbedded $event) {
            if ($this->running && $this->output->isVerbose()) {
                $this->line("  {$event->result->added} added, {$event->result->updated} updated, {$event->result->failed} failed");
            }
        });

        try {
            $result = $indexes->get($this->argument('index'))->pipeline()
                ->batch($this->number('batch') ?? 64)
                ->concurrency($this->number('concurrency') ?? 1)
                ->limit($this->number('limit'))
                ->prune((bool) $this->option('prune'))
                ->queue((bool) $this->option('queue'))
                ->dryRun((bool) $this->option('dry-run'))
                ->run();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $this->running = false;
        }

        $counts = ['Added' => $result->added, 'Updated' => $result->updated, 'Skipped' => $result->skipped, 'Pruned' => $result->pruned, 'Failed' => $result->failed];

        if ($this->option('queue') && ! $this->option('dry-run')) {
            $counts = ['Queued' => $result->queued] + $counts;
        }

        $this->line($this->option('dry-run') ? 'Dry run: nothing was changed.' : 'Done.');
        $this->table(array_keys($counts), [array_values($counts)]);
        $this->line("Texts embedded: {$result->embedded}, about {$result->estimatedTokens} tokens.");

        if ($result->failed > 0) {
            $this->error("{$result->failed} records failed. Run this again to retry them. Last error: {$result->error}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function number(string $option): ?int
    {
        $value = $this->option($option);

        if ($value === null) {
            return null;
        }

        return ctype_digit((string) $value) && $value > 0
            ? (int) $value
            : throw new \InvalidArgumentException("--{$option} must be a whole number above 0.");
    }
}
