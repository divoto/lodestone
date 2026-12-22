<?php

namespace Divoto\Lodestone\Ingest\Sources;

use Illuminate\Support\Facades\DB;

/**
 * Rows from a query on any Laravel connection.
 *
 * MySQL sends the whole result to PHP at once unless the connection turns off
 * buffered queries. For very large tables, EloquentSource reads in pages instead.
 */
final class DatabaseSource extends RowSource
{
    private ?string $connection = null;

    private string $sql = '';

    /** @var array<array-key, mixed> */
    private array $bindings = [];

    /**
     * @param  string|list<string>  $content
     * @param  list<string>  $metadata
     * @param  array<array-key, mixed>  $bindings
     */
    public static function make(?string $connection, string $sql, ?string $key = null, string|array $content = [], array $metadata = [], ?string $embedding = null, string $prefix = '', array $bindings = []): self
    {
        $source = new self($key, $content, $metadata, $embedding, $prefix);
        [$source->connection, $source->sql, $source->bindings] = [$connection, $sql, $bindings];

        return $source;
    }

    protected function rows(): iterable
    {
        $number = 1;

        foreach (DB::connection($this->connection)->cursor($this->sql, $this->bindings) as $row) {
            yield $number++ => (array) $row;
        }
    }
}
