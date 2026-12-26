<?php

namespace Divoto\Lodestone\Support;

use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * A vector as little-endian float32 bytes, bound as a BLOB on vector connections.
 *
 * Use it to write vectors with the query builder. Models can use the AsVector cast.
 */
final readonly class PackedVector implements JsonSerializable, Stringable
{
    private const FLOAT32_MAX = 3.4028234663852886e38;

    private function __construct(public string $bytes) {}

    /** @param  self|Arrayable<array-key, mixed>|array<mixed>  $vector */
    public static function from(self|Arrayable|array $vector): self
    {
        if ($vector instanceof self) {
            return $vector;
        }

        $values = array_values($vector instanceof Arrayable ? $vector->toArray() : $vector);

        if ($values === []) {
            throw new InvalidArgumentException('A vector cannot be empty.');
        }

        foreach ($values as $index => $value) {
            if (! is_numeric($value) || ! (abs((float) $value) <= self::FLOAT32_MAX)) {
                throw new InvalidArgumentException("The vector value at position {$index} is not a finite float32 number.");
            }
        }

        return new self(pack('g*', ...array_map(floatval(...), $values)));
    }

    public static function fromBytes(string $bytes): self
    {
        if ($bytes === '' || strlen($bytes) % 4 !== 0) {
            throw new InvalidArgumentException('The value is not a float32 vector.');
        }

        return new self($bytes);
    }

    /** @return list<float> */
    public function toArray(): array
    {
        return array_values((array) unpack('g*', $this->bytes));
    }

    public function dimensions(): int
    {
        return intdiv(strlen($this->bytes), 4);
    }

    /** @return list<float> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @return array{string} Queues store jobs as JSON, which cannot hold raw bytes. */
    public function __serialize(): array
    {
        return [base64_encode($this->bytes)];
    }

    /** @param  array{string}  $data */
    public function __unserialize(array $data): void
    {
        $this->bytes = (string) base64_decode($data[0], true);
    }

    /** JSON, so query logs and error messages stay readable. */
    public function __toString(): string
    {
        return (string) json_encode($this->toArray());
    }
}
