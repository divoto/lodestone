<?php

namespace Divoto\Lodestone\Query;

use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use LogicException;

/**
 * One column compared with one vector. It sits in the query's joins, and
 * VectorQueryGrammar turns it into SQL once the whole query is known.
 */
final readonly class VectorScan implements Expression
{
    public string $alias;

    public function __construct(public string $column, public PackedVector $vector)
    {
        // The same comparison always gets the same name, so it is scanned once,
        // and nested where closures agree with the query they end up in.
        $this->alias = 'vs_'.substr(md5($column.'|'.$vector->bytes), 0, 12);
    }

    public function rowid(): string
    {
        return "\"{$this->alias}_rowid\"";
    }

    public function distance(): string
    {
        return "\"{$this->alias}_distance\"";
    }

    /** SQLite sorts numbers before text, and Laravel binds floats as text: without the cast every row matches. */
    public function threshold(): string
    {
        return "{$this->distance()} <= cast(? as real)";
    }

    public function getValue(Grammar $grammar): string
    {
        throw new LogicException('A vector scan can only be compiled by the VectorQueryGrammar.');
    }
}
