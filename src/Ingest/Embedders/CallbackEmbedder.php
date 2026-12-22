<?php

namespace Divoto\Lodestone\Ingest\Embedders;

use Closure;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Laravel\SerializableClosure\SerializableClosure;

final readonly class CallbackEmbedder implements Embedder
{
    /** @param  Closure(list<string>): array<int, array<int, float>>  $callback */
    public function __construct(private Closure $callback, private string $model, private int $dimensions) {}

    /** @param  Closure(list<string>): array<int, array<int, float>>  $callback */
    public static function make(Closure $callback, string $model, int $dimensions): self
    {
        return new self($callback, $model, $dimensions);
    }

    public function embed(array $texts): array
    {
        return ($this->callback)($texts);
    }

    public function model(): string
    {
        return $this->model;
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }

    /**
     * Parallel runs send the embedder to other processes, and PHP cannot serialize a bare closure.
     *
     * @return array{SerializableClosure, string, int}
     */
    public function __serialize(): array
    {
        return [new SerializableClosure($this->callback), $this->model, $this->dimensions];
    }

    /** @param  array{SerializableClosure, string, int}  $data */
    public function __unserialize(array $data): void
    {
        $this->callback = $data[0]->getClosure();
        [, $this->model, $this->dimensions] = $data;
    }
}
