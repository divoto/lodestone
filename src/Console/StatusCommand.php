<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Index\BuildInfo;
use Divoto\Lodestone\Index\IndexBuilder;
use Divoto\Lodestone\Index\IndexRegistry;
use Divoto\Lodestone\Index\VectorIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use Throwable;

class StatusCommand extends Command
{
    protected $signature = 'vector:status {--json : Print JSON}';

    protected $description = 'Show the size and state of every index';

    public function handle(IndexRegistry $indexes, IndexBuilder $builder): int
    {
        $rows = [];

        foreach (array_keys($indexes->all()) as $name) {
            try {
                $rows[$name] = $this->describe($indexes->get($name), $builder);
            } catch (Throwable $e) {
                $rows[$name] = ['error' => $e->getMessage()];
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($rows === [] ? (object) [] : $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        } elseif ($rows === []) {
            $this->line("No indexes are defined. Add one to 'indexes' in config/lodestone.php.");
        } else {
            foreach ($rows as $name => $row) {
                $this->show($name, $row);
            }
        }

        return array_any($rows, fn (array $row) => isset($row['error'])) ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function describe(VectorIndex $index, IndexBuilder $builder): array
    {
        $connection = $builder->connection($index);
        $inMemory = str_contains((string) $connection->getConfig('database'), ':memory:');
        $file = $inMemory ? null : $builder->file($index);
        $build = $file?->buildInfo();
        $status = [
            'file' => $file === null ? ':memory:' : $file->live,
            'rows' => null,
            'model' => null,
            'dimensions' => null,
            'quantized' => false,
            'size' => null,
            'built_at' => null,
            'build' => match (true) {
                $file === null || $build === null => null,
                $build->finishedAt === null => 'unfinished',
                $file->liveHasChanged($build) => 'outdated',
                default => 'ready',
            },
            'can_roll_back' => $file !== null && is_file($file->previous),
        ];

        if ($file !== null && ! is_file($file->live)) {
            return $status;
        }

        $columns = $builder->columnsOf($index, $connection);

        if ($columns === []) {
            return $status;
        }

        return [
            ...$status,
            'rows' => $connection->table($index->table)->count(),
            'model' => $columns[0]->embedder,
            'dimensions' => $columns[0]->dimensions,
            'quantized' => array_all($columns, fn ($column) => $column->quantized),
            'size' => $file === null ? null : filesize($file->live),
            'built_at' => BuildInfo::read($connection->getPdo())?->finishedAt,
        ];
    }

    /** @param  array<string, mixed>  $row */
    private function show(string $name, array $row): void
    {
        $this->newLine();
        $this->components->twoColumnDetail("<fg=green;options=bold>{$name}</>", (string) ($row['file'] ?? ''));

        if (isset($row['error'])) {
            $this->components->error($row['error']);

            return;
        }

        $details = $row['rows'] === null ? ['Status' => 'empty: run vector:build or vector:ingest'] : [
            'Rows' => number_format($row['rows']),
            'Model' => ($row['model'] ?? 'unknown').", {$row['dimensions']} dimensions",
            'Search' => $row['quantized'] ? 'quantized' : 'full scan, slower: run vector:quantize or vector:build',
            'Size' => $row['size'] === null ? '-' : Number::fileSize($row['size'], 1),
            'Built' => $row['built_at'] === null ? 'filled in place' : "{$row['built_at']} UTC",
        ];
        $details['New build'] = match ($row['build']) {
            'ready' => "ready: run vector:swap {$name}",
            'unfinished' => "unfinished: run vector:build {$name} to continue",
            'outdated' => "outdated, the live file changed since: run vector:build {$name}",
            default => null,
        };

        foreach (array_filter($details) as $label => $value) {
            $this->components->twoColumnDetail($label, $value);
        }
    }
}
