<?php

namespace Divoto\Lodestone\Ingest;

use DateTimeInterface;
use Divoto\Lodestone\Support\PackedVector;

/** One piece of text to store, whatever it came from. */
final readonly class Record
{
    /**
     * @param  string  $key  A stable id in the source, for example "posts:42".
     * @param  array<string, mixed>  $metadata  Anything to filter on later.
     * @param  array<int, float>|PackedVector|null  $embedding  Set it to skip the embedder.
     */
    public function __construct(
        public string $key,
        public string $content,
        public array $metadata = [],
        public array|PackedVector|null $embedding = null,
        public ?DateTimeInterface $updatedAt = null,
    ) {}

    /** @param  array<string, mixed>  $metadata  Added to the record's own. */
    public function chunk(int $number, string $content, array $metadata = []): self
    {
        return new self("{$this->key}#{$number}", $content, [...$this->metadata, ...$metadata], updatedAt: $this->updatedAt);
    }

    /** @param  array<int, float>|PackedVector  $embedding */
    public function withEmbedding(array|PackedVector $embedding): self
    {
        return new self($this->key, $this->content, $this->metadata, PackedVector::from($embedding), $this->updatedAt);
    }

    /** Changes when the stored vector would. An embedding that came with the record counts too. */
    public function hash(string $model): string
    {
        return hash('sha256', $model."\0".$this->content.($this->embedding === null ? '' : "\0".PackedVector::from($this->embedding)->bytes));
    }

    public function metadataJson(): string
    {
        return json_encode($this->metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
