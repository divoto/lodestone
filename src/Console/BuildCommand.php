<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Index\IndexBuilder;
use Divoto\Lodestone\Index\IndexRegistry;
use Divoto\Lodestone\Ingest\Pipeline;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use InvalidArgumentException;
use Throwable;

class BuildCommand extends Command
{
    use ReportsIngest;

    protected $signature = 'vector:build
        {index : The name in config/lodestone.php}
        {--fresh : Embed everything again, not only what is new or changed}
        {--swap : Put the build into use when it is ready}
        {--output= : Move the finished file here, to use on another machine}
        {--batch=64 : Texts per embedding request}
        {--concurrency=1 : Embedding requests at the same time}';

    protected $description = 'Build an index in a new file, quantize it and check it';

    public function handle(IndexRegistry $indexes, IndexBuilder $builder): int
    {
        $started = microtime(true);

        try {
            if ($this->option('swap') && $this->option('output')) {
                throw new InvalidArgumentException('Use either --swap or --output.');
            }

            $index = $indexes->get($this->argument('index'));
            $file = $builder->file($index);
            [$batch, $concurrency] = [$this->number('batch') ?? 64, $this->number('concurrency') ?? 1];

            $result = $this->withProgress(fn () => $builder->build(
                $index,
                (bool) $this->option('fresh'),
                fn (Pipeline $pipeline) => $pipeline->batch($batch)->concurrency($concurrency),
            ));

            $this->showCounts($result);
            clearstatcache();
            $this->line(sprintf('Built and checked in %.1f seconds, %s.', microtime(true) - $started, Number::fileSize((int) filesize($file->build))));

            if ($this->option('output')) {
                $file->moveBuildTo($this->option('output'));
                $this->info("Written to {$this->option('output')}.");
            } elseif ($this->option('swap')) {
                $file->swap();
                $this->info("Now live: {$file->live}");
            } else {
                $this->info("Ready: {$file->build}");
                $this->line("Put it into use with: php artisan vector:swap {$this->argument('index')}");
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
