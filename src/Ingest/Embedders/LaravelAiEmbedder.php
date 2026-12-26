<?php

namespace Divoto\Lodestone\Ingest\Embedders;

use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Laravel\Ai\Ai;
use Laravel\Ai\Embeddings;
use LogicException;

/** Any provider the Laravel AI SDK supports, including a local Ollama. */
final class LaravelAiEmbedder implements Embedder
{
    /**
     * @param  string|null  $provider  Null = config('ai.default_for_embeddings').
     * @param  string|null  $model  Null = the provider's default.
     * @param  int|null  $dimensions  Null = the model's own size, found with one short request.
     */
    public function __construct(
        private ?string $provider = null,
        private ?string $model = null,
        private ?int $dimensions = null,
        private int $timeout = 60,
    ) {
        if (! class_exists(Embeddings::class)) {
            throw new LogicException('The LaravelAiEmbedder needs the laravel/ai package: composer require laravel/ai');
        }

        $this->provider ??= (string) config('ai.default_for_embeddings');
        $this->model ??= Ai::embeddingProvider($this->provider)->defaultEmbeddingsModel();
    }

    public static function make(?string $provider = null, ?string $model = null, ?int $dimensions = null, int $timeout = 60): self
    {
        return new self($provider, $model, $dimensions, $timeout);
    }

    public function embed(array $texts): array
    {
        return $this->request($texts, $this->dimensions);
    }

    public function model(): string
    {
        return "{$this->provider}:{$this->model}";
    }

    public function dimensions(): int
    {
        return $this->dimensions ??= count($this->request(['dimensions'], null)[0]);
    }

    /**
     * @param  list<string>  $texts
     * @return array<int, array<int, float>>
     */
    private function request(array $texts, ?int $dimensions): array
    {
        $request = Embeddings::for($texts)->timeout($this->timeout);

        if ($dimensions !== null) {
            $request->dimensions($dimensions);
        }

        return $request->generate($this->provider, $this->model)->embeddings;
    }
}
