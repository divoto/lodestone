<?php

namespace Divoto\Lodestone\Ingest\Embedders;

use Codewithkyrian\Transformers\Transformers;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use FFI;
use FFI\Exception as FFIException;
use LogicException;

use function Codewithkyrian\Transformers\Pipelines\pipeline;

/** Runs the model inside PHP, with no server. It is downloaded once, on first use. */
final class TransformersEmbedder implements Embedder
{
    public const string DEFAULT_MODEL = 'Xenova/all-MiniLM-L6-v2';

    /**
     * The loaded models of this process. Not kept in the object: Laravel copies objects when it sends
     * a closure to another process, and destroying a copied model frees its memory twice, which crashes PHP.
     *
     * @var array<string, callable>
     */
    private static array $extractors = [];

    public function __construct(private readonly string $model = self::DEFAULT_MODEL, private ?int $dimensions = null, private readonly ?string $cacheDirectory = null) {}

    /** @param  string|null  $cacheDirectory  Null = storage/lodestone/models */
    public static function make(string $model = self::DEFAULT_MODEL, ?int $dimensions = null, ?string $cacheDirectory = null): self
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

    private function extractor(): callable
    {
        $directory = $this->cacheDirectory ?? config('lodestone.binary_dir').'/models';

        if (isset(self::$extractors["{$directory}|{$this->model}"])) {
            return self::$extractors["{$directory}|{$this->model}"];
        }

        if (! class_exists(Transformers::class)) {
            throw new LogicException('The TransformersEmbedder needs its package: composer require codewithkyrian/transformers');
        }

        // Without this the package only says that it could not instantiate the model.
        try {
            class_exists(FFI::class) && FFI::cdef();
        } catch (FFIException $e) {
            throw new LogicException('PHP may not use FFI here, which running a model needs. Set ffi.enable=true in the php.ini of this PHP ('.PHP_SAPI.') and restart it.', previous: $e);
        }

        Transformers::setup()->setCacheDir($directory)->apply();

        return self::$extractors["{$directory}|{$this->model}"] = pipeline('feature-extraction', $this->model);
    }
}
