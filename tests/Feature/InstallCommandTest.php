<?php

use Divoto\Lodestone\Exceptions\ExtensionException;
use Divoto\Lodestone\Extension\ExtensionInstaller;
use Divoto\Lodestone\Extension\Platform;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/** A .tar.gz laid out like the real releases, with "./" prefixed names. */
function fakeArchive(array $files): string
{
    $tar = '';
    foreach (['./' => ''] + $files as $name => $contents) {
        $header = str_pad($name, 100, "\0").str_repeat("\0", 24).sprintf("%011o\0", strlen($contents));
        $tar .= str_pad($header, 512, "\0").str_pad($contents, (int) ceil(strlen($contents) / 512) * 512, "\0");
    }

    return gzencode($tar.str_repeat("\0", 1024));
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/lodestone-'.bin2hex(random_bytes(6));
    config(['lodestone.binary_dir' => $this->dir, 'lodestone.extension_path' => null]);
    Http::preventStrayRequests();
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('extracts the binary after verifying the archive', function () {
    $archive = fakeArchive(['./vector.lib' => str_repeat('x', 700), './vector.dll' => 'binary']);
    Http::fake(['github.com/*' => Http::response($archive)]);

    $path = app(ExtensionInstaller::class)->install(Platform::WindowsX64, $this->dir, checksum: hash('sha256', $archive));

    expect(file_get_contents($path))->toBe('binary')
        ->and(File::files($this->dir))->toHaveCount(1);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/1.2.0/vector-windows-x86_64-1.2.0.tar.gz'));
});

it('installs nothing when the checksum is wrong', function () {
    Http::fake(['github.com/*' => Http::response(fakeArchive(['./vector.so' => 'tampered']))]);

    $this->artisan('vector:install')->expectsOutputToContain('Checksum mismatch')->assertFailed();

    expect(is_dir($this->dir))->toBeFalse();
});

it('requires a checksum for other releases', function () {
    $this->artisan('vector:install', ['--release' => '9.9.9'])->expectsOutputToContain('--checksum')->assertFailed();
    Http::assertNothingSent();
});

it('reports an archive without the binary', function () {
    $archive = fakeArchive(['./readme' => 'hi']);
    Http::fake(['github.com/*' => Http::response($archive)]);

    app(ExtensionInstaller::class)->install(Platform::LinuxX64, $this->dir, checksum: hash('sha256', $archive));
})->throws(ExtensionException::class, 'does not contain vector.so');
