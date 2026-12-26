<?php

namespace Divoto\Lodestone\Extension;

use Divoto\Lodestone\Exceptions\ExtensionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Str;

class ExtensionInstaller
{
    /** The sqlite-vector release this package is tested against. */
    public const VERSION = '1.2.0';

    /** SHA-256 of each release archive for VERSION. */
    public const CHECKSUMS = [
        'linux-x86_64' => 'c83c25788d86422f31939da9438d98ad4cdc14b44ed98cfa27de09e2cc1d34c5',
        'linux-arm64' => 'bebb5af55f7431ba8c83c12e851bebca82a25e3b5083cda75f8a7f1ae9287a02',
        'linux-musl-x86_64' => '65419fb35050d6c3e7a5bcc879ee57e10f545c7bb9d4507ce518058f50ffcf52',
        'linux-musl-arm64' => 'af8ba1def82e6d847262464020d18d380797bf718d2faecb54e579856950423d',
        'macos-x86_64' => 'd93d477effd07e940fb790919d80952b67065a9bcd9ea0f43f1bed37bffb72b0',
        'macos-arm64' => '8bbd521a2276f2b7d2c63e582981096bebbd817d1b85534cae7fe09ec426861e',
        'windows-x86_64' => '57de71c7068229a12fc67f3d041fd0c31d3cc1472bc65c3900b84ca1b8e36dce',
    ];

    public function __construct(private Factory $http) {}

    public function url(Platform $platform, string $version): string
    {
        return "https://github.com/sqliteai/sqlite-vector/releases/download/{$version}/vector-{$platform->value}-{$version}.tar.gz";
    }

    /** Download, verify and write the binary. Returns its path. */
    public function install(Platform $platform, string $directory, string $version = self::VERSION, ?string $checksum = null): string
    {
        $checksum ??= $version === self::VERSION ? self::CHECKSUMS[$platform->value] : null;

        if ($checksum === null) {
            throw new ExtensionException("No checksum is known for sqlite-vector {$version}. Pass the archive's SHA-256 with --checksum.");
        }

        $url = $this->url($platform, $version);
        $archive = $this->http->connectTimeout(10)->timeout(120)->retry(3, 500)->get($url)->throw()->body();
        $actual = hash('sha256', $archive);

        if (! hash_equals(strtolower($checksum), $actual)) {
            throw new ExtensionException("Checksum mismatch for {$url}: expected {$checksum}, got {$actual}. Nothing was installed.");
        }

        return $this->write($directory, $platform->filename(), $this->extract($archive, $platform->filename()));
    }

    /** Read one file from a .tar.gz in memory, so archive paths never touch the disk. */
    private function extract(string $archive, string $filename): string
    {
        $tar = @gzdecode($archive);

        for ($offset = 0; $tar !== false && $offset + 512 <= strlen($tar); $offset += 512 + (int) ceil($size / 512) * 512) {
            $name = rtrim(substr($tar, $offset, 100), "\0");
            $size = (int) octdec(trim(substr($tar, $offset + 124, 12), " \0"));

            if (basename($name) === $filename && $size > 0) {
                return substr($tar, $offset + 512, $size);
            }
        }

        throw new ExtensionException("The downloaded archive does not contain {$filename}.");
    }

    /** Write beside the target and rename, so running workers never see a half-written binary. */
    private function write(string $directory, string $filename, string $contents): string
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new ExtensionException("Cannot create the directory {$directory}.");
        }

        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        $temporary = $path.'.'.Str::random(8).'.tmp';

        if (@file_put_contents($temporary, $contents) !== strlen($contents) || ! @chmod($temporary, 0755) || ! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new ExtensionException("Cannot write {$path}.");
        }

        return $path;
    }
}
