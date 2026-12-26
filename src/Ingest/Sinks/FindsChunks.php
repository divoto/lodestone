<?php

namespace Divoto\Lodestone\Ingest\Sinks;

use Illuminate\Contracts\Database\Query\Builder;

trait FindsChunks
{
    /**
     * Limit a query to these source keys and anything that could be their chunks.
     *
     * @param  list<string>  $keys
     */
    private function whereKeyOrChunk(Builder $query, string $column, array $keys, bool $isSqlite): void
    {
        $query->where(function (Builder $query) use ($column, $keys, $isSqlite) {
            $query->whereIn($column, $keys);

            foreach ($keys as $key) {
                // "$" follows "#", so on SQLite this range is every key that starts with "{key}#", and
                // it uses the index. Other databases may sort by language rules, which breaks that.
                $isSqlite
                    ? $query->orWhere(fn (Builder $query) => $query->where($column, '>=', "{$key}#")->where($column, '<', "{$key}$"))
                    : $query->orWhere($column, 'like', addcslashes($key, '\\%_').'#%');
            }
        });
    }

    /**
     * "page#section" may be a record of its own. Only a number makes it a chunk of "page".
     *
     * @param  array<string, true>  $keys
     */
    private function isKeyOrChunk(string $stored, array $keys): bool
    {
        return isset($keys[$stored]) || isset($keys[(string) preg_replace('/#\d+$/', '', $stored)]);
    }
}
