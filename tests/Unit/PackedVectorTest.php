<?php

use Divoto\Lodestone\Support\PackedVector;

it('packs little-endian float32 and unpacks it again', function () {
    $vector = PackedVector::from([1, -2.5, '0.1']);

    expect($vector->bytes)->toBe(hex2bin('0000803f'.'000020c0'.'cdcccc3d'))
        ->and($vector->dimensions())->toBe(3)
        ->and($vector->toArray()[1])->toBe(-2.5)
        ->and($vector->toArray()[2])->toEqualWithDelta(0.1, 1e-7)
        ->and(PackedVector::fromBytes($vector->bytes))->toEqual($vector);
});

it('accepts collections, string keys and packed vectors', function () {
    $expected = PackedVector::from([1.0, 2.0]);

    expect(PackedVector::from(collect(['a' => 1.0, 'b' => 2.0])))->toEqual($expected)
        ->and(PackedVector::from($expected))->toBe($expected);
});

it('reads as json in logs', function () {
    $vector = PackedVector::from([1.0, 0.5]);

    expect(json_decode((string) $vector))->toEqual([1, 0.5])->and(json_decode(json_encode($vector)))->toEqual([1, 0.5]);
});

it('rejects values that are not vectors', function (Closure $make, string $message) {
    expect($make)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'empty' => [fn () => PackedVector::from([]), 'cannot be empty'],
    'text' => [fn () => PackedVector::from([1.0, 'x']), 'position 1'],
    'nan' => [fn () => PackedVector::from([NAN]), 'position 0'],
    'infinity' => [fn () => PackedVector::from([INF]), 'position 0'],
    'too large for float32' => [fn () => PackedVector::from([1e300]), 'position 0'],
    'bad bytes' => [fn () => PackedVector::fromBytes('abc'), 'not a float32 vector'],
]);
