<?php

use Divoto\Lodestone\Exceptions\ExtensionException;
use Divoto\Lodestone\Extension\ExtensionInstaller;
use Divoto\Lodestone\Extension\Platform;

it('maps an operating system and machine to a release', function (string $os, string $machine, bool $musl, string $platform, string $file) {
    $detected = Platform::detect($os, $machine, $musl);

    expect($detected->value)->toBe($platform)->and($detected->filename())->toBe($file);
})->with([
    ['Linux', 'x86_64', false, 'linux-x86_64', 'vector.so'],
    ['Linux', 'aarch64', false, 'linux-arm64', 'vector.so'],
    ['Linux', 'x86_64', true, 'linux-musl-x86_64', 'vector.so'],
    ['Linux', 'aarch64', true, 'linux-musl-arm64', 'vector.so'],
    ['Darwin', 'x86_64', false, 'macos-x86_64', 'vector.dylib'],
    ['Darwin', 'arm64', false, 'macos-arm64', 'vector.dylib'],
    ['Windows', 'AMD64', false, 'windows-x86_64', 'vector.dll'],
]);

it('rejects platforms without a binary', function () {
    Platform::detect('Windows', 'ARM64');
})->throws(ExtensionException::class, 'no prebuilt binary for Windows on ARM64');

it('ships a checksum for every platform', function () {
    expect(array_keys(ExtensionInstaller::CHECKSUMS))
        ->toEqualCanonicalizing(array_column(Platform::cases(), 'value'));
});
