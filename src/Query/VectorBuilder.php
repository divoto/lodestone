<?php

namespace Divoto\Lodestone\Query;

use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Stringable;
use LogicException;

/**
 * Laravel's vector methods for sqlite-vector, which has no distance function to
 * call in a where or select. It only has scans, so each comparison joins one.
 */
class VectorBuilder extends Builder
{
    /**
     * @param  ExpressionContract|string  $column
     * @param  PackedVector|Arrayable<int, float>|array<int, float>|string  $vector
     * @param  string|null  $as
     */
    public function selectVectorDistance($column, $vector, $as = null)
    {
        $scan = $this->vectorScan($column, $vector);
        $as = $this->grammar->wrap($as ?? $this->columnName($column).'_distance');

        return $this->addSelect(new Expression("{$scan->distance()} as {$as}"));
    }

    /**
     * @param  ExpressionContract|string  $column
     * @param  PackedVector|Arrayable<int, float>|array<int, float>|string  $vector
     * @param  float  $minSimilarity
     * @param  bool  $order
     */
    public function whereVectorSimilarTo($column, $vector, $minSimilarity = 0.6, $order = true)
    {
        return parent::whereVectorSimilarTo($column, $this->embed($vector), $minSimilarity, $order);
    }

    /**
     * @param  ExpressionContract|string  $column
     * @param  PackedVector|Arrayable<int, float>|array<int, float>|string  $vector
     * @param  float  $maxDistance
     * @param  string  $boolean
     */
    public function whereVectorDistanceLessThan($column, $vector, $maxDistance, $boolean = 'and')
    {
        return $this->whereRaw($this->vectorScan($column, $vector)->threshold(), [$maxDistance], $boolean);
    }

    /**
     * @param  ExpressionContract|string  $column
     * @param  PackedVector|Arrayable<int, float>|array<int, float>|string  $vector
     */
    public function orderByVectorDistance($column, $vector)
    {
        if ($this->unions) {
            throw new LogicException('Order each part of a union by vector distance, not the union itself.');
        }

        $this->orders[] = [
            'column' => new Expression($this->vectorScan($column, $vector)->distance()),
            'direction' => 'asc nulls last', // as Postgres does
        ];

        return $this;
    }

    /** A where closure runs on its own builder, and only its wheres are kept. Bring its scans along. */
    public function addNestedWhereQuery($query, $boolean = 'and')
    {
        foreach ($query->joins ?? [] as $join) {
            if ($join->table instanceof VectorScan) {
                $this->addVectorScan($join->table);
            }
        }

        return parent::addNestedWhereQuery($query, $boolean);
    }

    /**
     * @param  ExpressionContract|string  $column
     * @param  PackedVector|Arrayable<int, float>|array<int, float>|string  $vector
     */
    private function vectorScan($column, $vector): VectorScan
    {
        return $this->addVectorScan(new VectorScan($this->columnName($column), PackedVector::from($this->embed($vector))));
    }

    /**
     * @param  PackedVector|Arrayable<int, float>|array<int, float>|string  $vector
     * @return PackedVector|Arrayable<int, float>|array<int, float>
     */
    private function embed($vector): PackedVector|Arrayable|array
    {
        if (is_string($vector) && (config('lodestone.embedder.driver') ?? 'laravel-ai') !== 'laravel-ai') {
            return app(Embedder::class)->embed([$vector])[0];
        }

        if (is_string($vector)) {
            if (! Stringable::hasMacro('toEmbeddings') && ! method_exists(Stringable::class, 'toEmbeddings')) {
                throw new LogicException('Searching by text needs the laravel/ai package. Install it, set the embedder driver to transformers, or pass the embedding as an array.');
            }

            $vector = (new Stringable($vector))->toEmbeddings(
                provider: config('lodestone.embedder.provider'),
                dimensions: config('lodestone.embedder.dimensions'),
                model: config('lodestone.embedder.model'),
                cache: true,
            );
        }

        return $vector;
    }

    private function addVectorScan(VectorScan $scan): VectorScan
    {
        foreach ($this->joins ?? [] as $join) {
            if ($join->table instanceof VectorScan && $join->table->alias === $scan->alias) {
                return $scan;
            }
        }

        $this->joins[] = $this->newJoinClause($this, 'inner', $scan);
        $this->addBinding($scan->vector, 'join');

        return $scan;
    }

    private function columnName(ExpressionContract|string $column): string
    {
        return $column instanceof ExpressionContract ? (string) $column->getValue($this->grammar) : $column;
    }
}
