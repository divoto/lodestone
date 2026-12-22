<?php

namespace Divoto\Lodestone\Ingest\Embedders;

use Divoto\Lodestone\Ingest\Contracts\Embedder;
use InvalidArgumentException;

/** For records that bring their own vectors, made elsewhere. Stops when one does not. */
final readonly class PrecomputedEmbedder implements Embedder
{
    /** @param  string  $model  The model that made the vectors, for example "ollama:nomic-embed-text". */
    public function __construct(private string $model, private int $dimensions) {}

    public static function make(string $model, int $dimensions): self
    {
        return new self($model, $dimensions);
    }

    public function embed(array $texts): array
    {
        throw new InvalidArgumentException('A record has no embedding, and this index only takes precomputed ones. Its text starts with: '.mb_substr($texts[0], 0, 60));
    }

    public function model(): string
    {
        return $this->model;
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }
}
