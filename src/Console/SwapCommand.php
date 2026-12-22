<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Index\IndexBuilder;
use Divoto\Lodestone\Index\IndexRegistry;
use Illuminate\Console\Command;
use Throwable;

class SwapCommand extends Command
{
    protected $signature = 'vector:swap
        {index : The name in config/lodestone.php}
        {--rollback : Go back to the file that was live before}
        {--force : Replace the live file even if it changed after the build began}';

    protected $description = 'Put a built index into use';

    public function handle(IndexRegistry $indexes, IndexBuilder $builder): int
    {
        try {
            $file = $builder->file($indexes->get($this->argument('index')));
            $this->option('rollback') ? $file->rollback() : $file->swap((bool) $this->option('force'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(($this->option('rollback') ? 'Rolled back: ' : 'Now live: ').$file->live);

        if (is_file($file->previous)) {
            $this->line("The file it replaced is kept at {$file->previous}");
        }

        return self::SUCCESS;
    }
}
