<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Index\IndexRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class IngestCommand extends Command
{
    use ReportsIngest;

    protected $signature = 'vector:ingest
        {index : The name in config/lodestone.php}
        {--prune : Delete stored records that the source no longer has}
        {--queue : Embed in queued jobs}
        {--batch=64 : Texts per embedding request}
        {--concurrency=1 : Embedding requests at the same time}
        {--limit= : Read only the first records of the source}
        {--dry-run : Show what would happen, without embedding or writing}';

    protected $description = 'Embed new and changed records into an index';

    public function handle(IndexRegistry $indexes): int
    {
        $isDryRun = (bool) $this->option('dry-run');

        try {
            $index = $indexes->get($this->argument('index'));
            $connection = DB::connection($index->connection);

            if (! $isDryRun && $connection instanceof VectorSqliteConnection && $connection->isReadOnly()) {
                throw new InvalidArgumentException("[{$index->connection}] is read-only. Use: php artisan vector:build {$this->argument('index')} --swap");
            }

            $pipeline = $index->pipeline()
                ->batch($this->number('batch') ?? 64)
                ->concurrency($this->number('concurrency') ?? 1)
                ->limit($this->number('limit'))
                ->prune((bool) $this->option('prune'))
                ->queue((bool) $this->option('queue'))
                ->dryRun($isDryRun);
            $result = $this->withProgress(fn () => $pipeline->run());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line($isDryRun ? 'Dry run: nothing was changed.' : 'Done.');
        $this->showCounts($result, queued: $this->option('queue') && ! $isDryRun);

        if ($result->failed > 0) {
            $this->error("{$result->failed} records failed. Run this again to retry them. Last error: {$result->error}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
