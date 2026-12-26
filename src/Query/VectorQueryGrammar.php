<?php

namespace Divoto\Lodestone\Query;

use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Registry\VectorColumn;
use Divoto\Lodestone\Registry\VectorColumns;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;

class VectorQueryGrammar extends SQLiteGrammar
{
    public function supportsVectorDistance()
    {
        return true;
    }

    /** @param  array<int, JoinClause>  $joins */
    protected function compileJoins(Builder $query, $joins)
    {
        return implode(' ', array_map(
            fn (JoinClause $join) => $join->table instanceof VectorScan
                ? $this->compileVectorScan($query, $join->table)
                : parent::compileJoins($query, [$join]),
            $joins,
        ));
    }

    /**
     * A plain "select *" must not return the scan's own columns.
     *
     * @param  array<int, Expression|string>  $columns
     */
    protected function compileColumns(Builder $query, $columns)
    {
        if (in_array('*', $columns, true) && $this->scans($query) !== []) {
            $tables = array_map(fn (string $alias) => $alias.'.*', array_keys($this->sources($query)));
            $columns = array_merge(...array_map(fn ($column) => $column === '*' ? $tables : [$column], $columns));
        }

        return parent::compileColumns($query, $columns);
    }

    private function compileVectorScan(Builder $query, VectorScan $scan): string
    {
        [$owner, $column] = $this->resolve($query, $scan);

        $function = $column->quantized && config('lodestone.search') !== 'full'
            ? 'vector_quantize_scan'
            : 'vector_full_scan';

        if ($function === 'vector_quantize_scan' && config('lodestone.preload') && $this->connection instanceof VectorSqliteConnection) {
            $this->connection->preload($column);
        }

        $limit = $this->nearestLimit($query, $scan);
        $k = $limit === null ? '' : ", {$limit}";
        $join = $this->needsMatch($query, $scan) ? 'inner join' : 'left join';

        // Renaming the columns keeps them from clashing with the table's own "distance".
        return "{$join} (select rowid as {$scan->rowid()}, distance as {$scan->distance()}"
            ." from {$function}({$this->quoteString($column->table)}, {$this->quoteString($column->column)}, ?{$k}))"
            ." as \"{$scan->alias}\" on {$scan->rowid()} = {$this->wrap($owner.'.rowid')}";
    }

    /** @return array{string, VectorColumn} the owning table's alias, and the column */
    private function resolve(Builder $query, VectorScan $scan): array
    {
        $sources = $this->sources($query);
        $segments = explode('.', $scan->column);
        $name = array_pop($segments);
        $owner = $segments === [] ? (string) array_key_first($sources) : end($segments);
        $table = $sources[$owner] ?? null;

        $column = $table === null ? null : app(VectorColumns::class)
            ->find($this->connection->getReadPdo(), $this->connection->getTablePrefix().$table, $name);

        if ($column === null) {
            throw new InvalidArgumentException("[{$scan->column}] is not a vector column of a table in this query. Create it with \$table->vector() on this connection.");
        }

        if ($column->distance !== 'COSINE') {
            throw new InvalidArgumentException("[{$scan->column}] uses {$column->distance} distance, but Laravel's vector queries mean COSINE.");
        }

        if ($column->dimensions !== $scan->vector->dimensions()) {
            throw new InvalidArgumentException("[{$scan->column}] has {$column->dimensions} dimensions, but the query vector has {$scan->vector->dimensions()}. Were they made by the same model?");
        }

        return [$owner, $column];
    }

    /** @return array<string, string|null> alias => table, or null for a subquery */
    private function sources(Builder $query): array
    {
        $sources = [];

        foreach ([$query->from, ...array_map(fn (JoinClause $join) => $join->table, $query->joins ?? [])] as $table) {
            if ($table instanceof VectorScan) {
                continue;
            }

            $isSubquery = $table instanceof Expression;
            $parts = preg_split('/\s+as\s+/i', $isSubquery ? (string) $table->getValue($this) : (string) $table) ?: [];
            $name = $isSubquery ? null : last(explode('.', $parts[0]));
            $alias = count($parts) > 1 ? trim((string) end($parts), '"` ') : ($name ?? trim($parts[0], '"` '));

            $sources[$alias] = $name;
        }

        return $sources;
    }

    /**
     * How many neighbours to ask the scan for, or null to stream every row.
     *
     * Asking is several times faster, but only right when nothing else decides which
     * rows are returned. The distance limit is fine: the nearest rows pass it first.
     */
    private function nearestLimit(Builder $query, VectorScan $scan): ?int
    {
        $nothingElse = count($query->joins ?? []) === 1
            && ! $query->groups && ! $query->havings && ! $query->distinct && ! $query->aggregate
            && ! $query->unions && ! isset($query->groupLimit)
            && count($query->orders ?? []) === 1 && $this->ordersBy($query, $scan)
            && array_all($query->wheres, fn (array $where) => $this->isThreshold($where, $scan))
            && $this->isRequired($query->wheres, $scan) === ($query->wheres !== []);

        return $nothingElse && $query->limit > 0 ? $query->limit + (int) $query->offset : null;
    }

    /**
     * Rows without a vector have no distance. Postgres keeps them when the query allows
     * it, which takes a slower left join. Nearest-first with a limit leaves them out.
     */
    private function needsMatch(Builder $query, VectorScan $scan): bool
    {
        return $this->isRequired($query->wheres, $scan)
            || ($query->limit !== null && $this->ordersBy($query, $scan) && ! $this->isMentioned($query->wheres, $scan));
    }

    private function ordersBy(Builder $query, VectorScan $scan): bool
    {
        $column = $query->orders[0]['column'] ?? null;

        return $column instanceof Expression && $column->getValue($this) === $scan->distance();
    }

    /** @param  array<int, array<string, mixed>>  $wheres */
    private function isRequired(array $wheres, VectorScan $scan): bool
    {
        // The first boolean is never compiled, so "or" there means nothing. "and not" does.
        $joined = array_map(fn (array $where) => $where['boolean'], array_slice($wheres, 1));

        return array_all($joined, fn (string $boolean) => str_starts_with($boolean, 'and'))
            && array_any($wheres, fn (array $where) => ! str_ends_with($where['boolean'], 'not')
                && ($this->isThreshold($where, $scan) || ($where['type'] === 'Nested' && $this->isRequired($where['query']->wheres, $scan))));
    }

    /** @param  array<int, array<string, mixed>>  $wheres */
    private function isMentioned(array $wheres, VectorScan $scan): bool
    {
        return array_any($wheres, fn (array $where) => $this->isThreshold($where, $scan)
            || ($where['type'] === 'Nested' && $this->isMentioned($where['query']->wheres, $scan)));
    }

    /** @param  array<string, mixed>  $where */
    private function isThreshold(array $where, VectorScan $scan): bool
    {
        return $where['type'] === 'raw' && $where['sql'] === $scan->threshold();
    }

    /** @return list<VectorScan> */
    private function scans(Builder $query): array
    {
        return array_values(array_filter(
            array_map(fn (JoinClause $join) => $join->table, $query->joins ?? []),
            fn ($table) => $table instanceof VectorScan,
        ));
    }
}
