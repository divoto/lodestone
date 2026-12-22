<?php

namespace Divoto\Lodestone\Ingest\Contracts;

interface Embedder
{
    /**
     * @param  list<string>  $texts
     * @return array<int, array<int, float>> One vector per text, in the same order.
     */
    public function embed(array $texts): array;

    /** Names the model, for example "ollama:nomic-embed-text". A new name re-embeds everything. */
    public function model(): string;

    public function dimensions(): int;
}
