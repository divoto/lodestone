<?php

namespace Divoto\Lodestone\Registry;

use PDO;
use Throwable;

/**
 * The vector_meta table: which columns hold vectors, and how they are compared.
 *
 * Works on the PDO handle because it is read while a connection is still being opened.
 */
class VectorColumns
{
    public const TABLE = 'vector_meta';

    /** @return list<VectorColumn> */
    public function all(PDO $pdo): array
    {
        if (! $this->exists($pdo)) {
            return [];
        }

        return array_map(
            fn (array $row) => new VectorColumn($row['table_name'], $row['column_name'], (int) $row['dimensions'], $row['type'], $row['distance'], $row['quantized_at'] !== null, $row['embedder'], $row['quantized_at']),
            $this->run($pdo, 'select * from '.self::TABLE.' order by table_name, column_name'),
        );
    }

    public function find(PDO $pdo, string $table, string $column): ?VectorColumn
    {
        return array_find($this->all($pdo), fn (VectorColumn $known) => $known->table === $table && $known->column === $column);
    }

    /**
     * Build the quantized copy that fast scans read.
     *
     * The copy does not follow later writes, so triggers mark it unused as soon as a
     * vector changes. Searches then fall back to a full scan instead of missing rows.
     */
    public function quantize(PDO $pdo, VectorColumn $column, string $type = 'INT8', string $maxMemory = '30MB'): int
    {
        $this->clearQuantization($pdo, $column->table, $column->column);

        $rows = (int) $this->run($pdo, 'select vector_quantize(?, ?, ?) as total', [
            $column->table, $column->column, "qtype={$type},max_memory={$maxMemory}",
        ])[0]['total'];

        if ($rows === 0) {
            return 0;
        }

        [$table, $name] = [self::quoteName($column->table), self::quoteName($column->column)];
        $changed = "when old.{$name} is not new.{$name} or old.rowid is not new.rowid";

        foreach (['insert' => '', 'update' => $changed, 'delete' => ''] as $event => $when) {
            $pdo->exec("create trigger {$this->triggerName($column->table, $column->column, $event)} after {$event} on {$table} {$when} begin
                update ".self::TABLE." set quantized_at = null
                where table_name = {$pdo->quote($column->table)} and column_name = {$pdo->quote($column->column)} and quantized_at is not null;
            end");
        }

        $this->run($pdo, 'update '.self::TABLE." set quantized_at = strftime('%Y-%m-%d %H:%M:%f', 'now') where table_name = ? and column_name = ?", [$column->table, $column->column]);

        return $rows;
    }

    /** Quantize a file that is in use. Others see the old data or the new, and no write slips in between. */
    public function quantizeLive(PDO $pdo, VectorColumn $column, string $type = 'INT8', string $maxMemory = '30MB'): int
    {
        $pdo->exec('begin immediate');

        try {
            $rows = $this->quantize($pdo, $column, $type, $maxMemory);
            $pdo->exec('commit');

            return $rows;
        } catch (Throwable $e) {
            $pdo->exec('rollback');

            throw $e;
        }
    }

    /** Keep the quantized data in this connection's memory. */
    public function preload(PDO $pdo, VectorColumn $column): void
    {
        $this->run($pdo, 'select vector_quantize_preload(?, ?)', [$column->table, $column->column]);
    }

    /** sqlite-vector needs this once per column on every connection. */
    public function initialize(PDO $pdo, VectorColumn $column): void
    {
        $this->run($pdo, 'select vector_init(?, ?, ?)', [$column->table, $column->column, $column->options()]);
    }

    /** Record a new or redefined column. Anything known about its old contents is dropped. */
    public function save(PDO $pdo, VectorColumn $column): void
    {
        $pdo->exec('create table if not exists '.self::TABLE.' (
            table_name text not null,
            column_name text not null,
            dimensions integer not null,
            type text not null,
            distance text not null,
            embedder text,
            quantized_at text,
            primary key (table_name, column_name)
        )');

        $this->forget($pdo, $column->table, $column->column);
        $this->run(
            $pdo,
            'insert into '.self::TABLE.' (table_name, column_name, dimensions, type, distance) values (?, ?, ?, ?, ?)',
            [$column->table, $column->column, $column->dimensions, $column->type, $column->distance],
        );
    }

    /** Remember which model made the vectors. Vectors from two models cannot be compared. */
    public function setEmbedder(PDO $pdo, VectorColumn $column, string $model): void
    {
        $this->run($pdo, 'update '.self::TABLE.' set embedder = ? where table_name = ? and column_name = ?', [$model, $column->table, $column->column]);
    }

    public function forget(PDO $pdo, string $table, ?string $column = null): void
    {
        if ($this->exists($pdo)) {
            $this->clearQuantization($pdo, $table, $column);
            $this->run($pdo, 'delete from '.self::TABLE.' where table_name = ?1 and column_name = coalesce(?2, column_name)', [$table, $column]);
        }
    }

    public function renameTable(PDO $pdo, string $from, string $to): void
    {
        if ($this->exists($pdo)) {
            $this->clearQuantization($pdo, $from);
            $this->run($pdo, 'update '.self::TABLE.' set table_name = ? where table_name = ?', [$to, $from]);
        }
    }

    public function renameColumn(PDO $pdo, string $table, string $from, string $to): void
    {
        if ($this->exists($pdo)) {
            $this->clearQuantization($pdo, $table, $from);
            $this->run($pdo, 'update '.self::TABLE.' set column_name = ? where table_name = ? and column_name = ?', [$to, $table, $from]);
        }
    }

    /** Quantized data is stored under the table and column name, so it cannot outlive either. */
    public function clearQuantization(PDO $pdo, string $table, ?string $column = null): void
    {
        if (! $this->exists($pdo)) {
            return;
        }

        $where = ' where table_name = ?1 and column_name = coalesce(?2, column_name)';

        foreach ($this->run($pdo, 'select column_name from '.self::TABLE.$where, [$table, $column]) as ['column_name' => $name]) {
            foreach (['insert', 'update', 'delete'] as $event) {
                $pdo->exec("drop trigger if exists {$this->triggerName($table, $name, $event)}");
            }

            if ($this->exists($pdo, "vector0_{$table}_{$name}")) {
                $this->run($pdo, 'select vector_quantize_cleanup(?, ?)', [$table, $name]);
            }
        }

        $this->run($pdo, 'update '.self::TABLE.' set quantized_at = null'.$where, [$table, $column]);
    }

    private function triggerName(string $table, string $column, string $event): string
    {
        return self::quoteName("lodestone_{$table}_{$column}_{$event}");
    }

    public static function quoteName(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    private function exists(PDO $pdo, string $table = self::TABLE): bool
    {
        return $this->run($pdo, "select 1 from sqlite_master where type = 'table' and name = ?", [$table]) !== [];
    }

    /**
     * @param  list<string|int|null>  $bindings
     * @return list<array<string, mixed>>
     */
    private function run(PDO $pdo, string $sql, array $bindings = []): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
