<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Index\IndexBuilder;
use Divoto\Lodestone\Index\IndexRegistry;
use Divoto\Lodestone\Registry\VectorColumns;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

class QuantizeCommand extends Command
{
    protected $signature = 'vector:quantize
        {index : The name in config/lodestone.php}
        {--qtype= : INT8 by default}
        {--max-memory= : For example 30MB}';

    protected $description = 'Make searches fast again after vectors changed in a writable index';

    public function handle(IndexRegistry $indexes, IndexBuilder $builder, VectorColumns $columns): int
    {
        try {
            $type = strtoupper($this->option('qtype') ?? config('lodestone.quantize.qtype', 'INT8'));
            $memory = strtoupper($this->option('max-memory') ?? config('lodestone.quantize.max_memory', '30MB'));

            // Both end up in one "key=value,key=value" text.
            if (! preg_match('/^[A-Z0-9]+$/', $type) || ! preg_match('/^\d+(KB|MB|GB)?$/', $memory)) {
                throw new InvalidArgumentException('Use a type such as INT8 and a memory size such as 30MB.');
            }

            $index = $indexes->get($this->argument('index'));
            $connection = $builder->connection($index);

            if ($connection->isReadOnly()) {
                throw new InvalidArgumentException("[{$index->connection}] is read-only. Use: php artisan vector:build {$this->argument('index')} --swap");
            }

            $found = $builder->columnsOf($index, $connection);

            if ($found === []) {
                throw new InvalidArgumentException("[{$index->table}] has no vector column. Has it been ingested?");
            }

            foreach ($found as $column) {
                $rows = $columns->quantizeLive($connection->getPdo(), $column, $type, $memory);
                $this->info("{$column->table}.{$column->column}: {$rows} vectors quantized as {$type}.");
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
