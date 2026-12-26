<?php

namespace Divoto\Lodestone\Schema;

use Divoto\Lodestone\Exceptions\ExtensionException;
use Divoto\Lodestone\Registry\VectorColumn;
use Divoto\Lodestone\Registry\VectorColumns;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\SQLiteBuilder;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use RuntimeException;

/** Keeps vector_meta in step with every schema change. */
class VectorSqliteBuilder extends SQLiteBuilder
{
    protected function build(Blueprint $blueprint)
    {
        if (! $this->connection->pretending()) {
            $this->releaseDroppedColumns($blueprint);
        }

        parent::build($blueprint);

        if (! $this->connection->pretending()) {
            $this->syncVectorColumns($blueprint);
        }
    }

    /** SQLite refuses to drop a column that a trigger still mentions. */
    private function releaseDroppedColumns(Blueprint $blueprint): void
    {
        foreach ($blueprint->getCommands() as $command) {
            foreach ($command->get('name') === 'dropColumn' ? $command->get('columns') : [] as $column) {
                $this->registry()->clearQuantization($this->connection->getPdo(), $this->realName($blueprint->getTable()), $column);
            }
        }
    }

    private function syncVectorColumns(Blueprint $blueprint): void
    {
        $registry = $this->registry();
        $pdo = $this->connection->getPdo();
        $table = $this->realName($blueprint->getTable());

        foreach ($blueprint->getCommands() as $command) {
            match ($command->get('name')) {
                'create' => $this->created($blueprint, $table),
                'add', 'change' => $this->defined($table, $command->get('column')),
                'alter' => $registry->clearQuantization($pdo, $table), // the table was rebuilt
                'drop', 'dropIfExists' => $registry->forget($pdo, $table),
                'dropColumn' => array_map(fn (string $column) => $registry->forget($pdo, $table, $column), $command->get('columns')),
                'rename' => $registry->renameTable($pdo, $table, $this->realName($command->get('to'))),
                'renameColumn' => $registry->renameColumn($pdo, $table, $command->get('from'), $command->get('to')),
                default => null,
            };
        }

        $this->initializeVectorColumns();
    }

    private function created(Blueprint $blueprint, string $table): void
    {
        $this->registry()->forget($this->connection->getPdo(), $table);

        foreach ($blueprint->getColumns() as $column) {
            $this->defined($table, $column);
        }
    }

    /** @param  Fluent<string, mixed>  $column */
    private function defined(string $table, Fluent $column): void
    {
        $pdo = $this->connection->getPdo();

        if ($column->get('type') !== 'vector') {
            $this->registry()->forget($pdo, $table, $column->get('name'));

            return;
        }

        $this->registry()->save($pdo, new VectorColumn(
            $table,
            $column->get('name'),
            (int) $column->get('dimensions'),
            strtoupper(config('lodestone.defaults.type', 'FLOAT32')),
            strtoupper(config('lodestone.defaults.distance', 'COSINE')),
        ));
    }

    private function initializeVectorColumns(): void
    {
        // A separate read handle, if one is already open, needs the new columns too.
        $handles = array_filter(
            [$this->connection->getPdo(), $this->connection->getRawReadPdo()],
            fn ($pdo) => $pdo instanceof PDO,
        );

        try {
            foreach ($handles as $pdo) {
                foreach ($this->registry()->all($pdo) as $column) {
                    $this->registry()->initialize($pdo, $column);
                }
            }
        } catch (PDOException $e) {
            if (! str_contains($e->getMessage(), 'Inconsistent vector')) {
                throw $e;
            }

            $this->resetExtensionState($e);
        }
    }

    /** sqlite-vector remembers a column's first definition until the connection closes. */
    private function resetExtensionState(PDOException $e): void
    {
        if ($this->isInMemory() || $this->connection->transactionLevel() > 0) {
            throw new ExtensionException(
                'A vector column was redefined with other dimensions, which needs a new connection. '
                .'That is not possible inside a transaction or on an in-memory database.',
                previous: $e,
            );
        }

        $this->connection->reconnect();
    }

    /** Core truncates the open file, which crashes PHP when the file is memory-mapped. */
    public function dropAllTables()
    {
        if ($this->isInMemory()) {
            parent::dropAllTables();
        } else {
            $this->connection->disconnect();
            $this->refreshDatabaseFile();
        }

        // The extension's own table is gone as well. Loading it again restores that.
        $this->connection->reconnect();
    }

    /** Swap in an empty file, so other processes keep reading the old one safely. */
    public function refreshDatabaseFile($path = null)
    {
        $path ??= $this->connection->getDatabaseName();
        $path = realpath($path) ?: realpath(base_path($path)) ?: $path;
        $temporary = $path.'.'.Str::random(8).'.tmp';

        if (@file_put_contents($temporary, '') === false) {
            throw new RuntimeException("Cannot write beside {$path}.");
        }

        if (is_file($path)) {
            @chmod($temporary, fileperms($path) & 0777);
            @chown($temporary, (int) fileowner($path));
            @chgrp($temporary, (int) filegroup($path));
        }

        if (! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("Cannot replace {$path}.");
        }
    }

    private function isInMemory(): bool
    {
        return Str::contains($this->connection->getDatabaseName(), [':memory:', 'mode=memory']);
    }

    private function realName(string $table): string
    {
        return $this->connection->getTablePrefix().$this->parseSchemaAndTable($table)[1];
    }

    private function registry(): VectorColumns
    {
        return app(VectorColumns::class);
    }
}
