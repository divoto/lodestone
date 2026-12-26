<?php

namespace Divoto\Lodestone\Registry;

final readonly class VectorColumn
{
    /** @param  string  $table  The real table name, including any prefix. */
    public function __construct(
        public string $table,
        public string $column,
        public int $dimensions,
        public string $type = 'FLOAT32',
        public string $distance = 'COSINE',
        public bool $quantized = false,
        public ?string $embedder = null,
        public ?string $quantizedAt = null,
    ) {}

    public function options(): string
    {
        return "type={$this->type},dimension={$this->dimensions},distance={$this->distance}";
    }
}
