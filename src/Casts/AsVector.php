<?php

namespace Divoto\Lodestone\Casts;

use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Casts\AsVector as CoreAsVector;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Float arrays on the model, float32 BLOBs on vector connections.
 * On any other connection it does what Laravel's own AsVector does.
 *
 * @implements CastsAttributes<list<float>, mixed>
 */
class AsVector implements CastsAttributes, ComparesCastableAttributes
{
    /** @return list<float>|null */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return match (true) {
            $value === null => null,
            $value instanceof PackedVector => $value->toArray(),
            $this->isVectorConnection($model) => PackedVector::fromBytes($value)->toArray(),
            default => $this->core()->get($model, $key, $value, $attributes),
        };
    }

    /** @return array<string, mixed> */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value instanceof PackedVector && ! $this->isVectorConnection($model)) {
            $value = $value->toArray();
        }

        if ($value === null || ! $this->isVectorConnection($model)) {
            return $this->core()->set($model, $key, $value, $attributes);
        }

        if (! is_array($value) && ! $value instanceof Arrayable && ! $value instanceof PackedVector) {
            throw new InvalidArgumentException("The [{$key}] attribute must be an array of floats or an Arrayable instance.");
        }

        return [$key => PackedVector::from($value)];
    }

    /** Compare what is stored, so saving the same floats again is not a change. */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return $this->stored($firstValue) === $this->stored($secondValue);
    }

    private function stored(mixed $value): mixed
    {
        return $value instanceof PackedVector ? $value->bytes : $value;
    }

    private function isVectorConnection(Model $model): bool
    {
        return $model->getConnection() instanceof VectorSqliteConnection;
    }

    /** @return CastsAttributes<array<int, float>, mixed> */
    private function core(): CastsAttributes
    {
        return CoreAsVector::castUsing([]);
    }
}
