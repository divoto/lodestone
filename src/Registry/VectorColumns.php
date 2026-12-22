<?php

namespace Divoto\Lodestone\Registry;

use PDO;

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
            fn (array $row) => new VectorColumn($row['table_name'], $row['column_name'], (int) $row['dimensions'], $row['type'], $row['distance']),
            $this->run($pdo, 'select * from '.self::TABLE.' order by table_name, column_name'),
        );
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

        $where = ' where table_name = ?1 and column_name = coalesce(?2, column_name) and quantized_at is not null';

        foreach ($this->run($pdo, 'select column_name from '.self::TABLE.$where, [$table, $column]) as $row) {
            $this->run($pdo, 'select vector_quantize_cleanup(?, ?)', [$table, $row['column_name']]);
        }

        $this->run($pdo, 'update '.self::TABLE.' set quantized_at = null'.$where, [$table, $column]);
    }

    private function exists(PDO $pdo): bool
    {
        return $this->run($pdo, "select 1 from sqlite_master where type = 'table' and name = ?", [self::TABLE]) !== [];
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
