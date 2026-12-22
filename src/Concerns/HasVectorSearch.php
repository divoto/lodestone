<?php

namespace Divoto\Lodestone\Concerns;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Shortcuts for nearest-neighbour searches. Results carry a "distance" attribute.
 *
 * @mixin Model
 */
trait HasVectorSearch
{
    public function vectorColumn(): string
    {
        return 'embedding';
    }

    /**
     * @param  Builder<static>  $query
     * @param  Arrayable<int, float>|array<int, float>|string  $vector
     */
    public function scopeSimilarTo(Builder $query, Arrayable|array|string $vector, int $limit = 10, ?float $minSimilarity = null): void
    {
        $column = $this->vectorColumn();

        if ($query->getQuery()->columns === null) {
            $query->select($this->getTable().'.*');
        }

        $query->selectVectorDistance($column, $vector, 'distance')
            ->when($minSimilarity !== null, fn (Builder $query) => $query->whereVectorDistanceLessThan($column, $vector, 1 - $minSimilarity))
            ->orderByVectorDistance($column, $vector)
            ->limit($limit);
    }

    /** @return Collection<int, static> the rows closest to this one, without itself */
    public function nearest(int $limit = 5): Collection
    {
        $vector = $this->getAttribute($this->vectorColumn());

        if ($vector === null) {
            return $this->newCollection();
        }

        // Fetching one extra is faster than excluding this row in SQL.
        return static::query()->similarTo($vector, $limit + 1)->get()
            ->reject(fn (Model $model) => $model->is($this))->take($limit)->values();
    }
}
