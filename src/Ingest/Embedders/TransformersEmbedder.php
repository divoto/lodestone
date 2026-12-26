<?php

namespace Divoto\Lodestone\Ingest\Embedders;

use Codewithkyrian\Transformers\Transformers;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use LogicException;

use function Codewithkyrian\Transformers\Pipelines\pipeline;

/** Runs the model inside PHP, with no server. It is downloaded once, on first use. */
final class TransformersEmbedder implements Embedder
{
    /** @var (callable(list<string>, string): mixed)|null */
    private $extractor = null;

    public function __construct(private readonly string $model = 'Xenova/all-MiniLM-L6-v2', private ?int $dimensions = null, private readonly ?string $cacheDirectory = null) {}

    /** @param  string|null  $cacheDirectory  Null = storage/lodestone/models */
    public static function make(string $model = 'Xenova/all-MiniLM-L6-v2', ?int $dimensions = null, ?string $cacheDirectory = null): self
    {
        return new self($model, $dimensions, $cacheDirectory);
    }

    public function embed(array $texts): array
    {
        // Not normalized: cosine distance ignores length, and the package's own option has no effect.
        return $this->extractor()($texts, pooling: 'mean');
    }

    public function model(): string
    {
        return "transformers:{$this->model}";
    }

    public function dimensions(): int
    {
        return $this->dimensions ??= count($this->embed(['dimensions'])[0]);
    }

    /** @return array{string, int|null, string|null} The loaded model stays behind when sent to another process. */
    public function __serialize(): array
    {
        return [$this->model, $this->dimensions, $this->cacheDirectory];
    }

    /** @param  array{string, int|null, string|null}  $data */
    public function __unserialize(array $data): void
    {
        [$this->model, $this->dimensions, $this->cacheDirectory] = $data;
    }

    private function extractor(): callable
    {
        if ($this->extractor !== null) {
            return $this->extractor;
        }

        if (! class_exists(Transformers::class)) {
            throw new LogicException('The TransformersEmbedder needs its package: composer require codewithkyrian/transformers');
        }

        Transformers::setup()->setCacheDir($this->cacheDirectory ?? config('lodestone.binary_dir').'/models')->apply();

        return $this->extractor = pipeline('feature-extraction', $this->model);
    }
}
