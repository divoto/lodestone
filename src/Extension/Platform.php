<?php

namespace Divoto\Lodestone\Extension;

use Divoto\Lodestone\Exceptions\ExtensionException;

enum Platform: string
{
    case LinuxX64 = 'linux-x86_64';
    case LinuxArm64 = 'linux-arm64';
    case LinuxMuslX64 = 'linux-musl-x86_64';
    case LinuxMuslArm64 = 'linux-musl-arm64';
    case MacX64 = 'macos-x86_64';
    case MacArm64 = 'macos-arm64';
    case WindowsX64 = 'windows-x86_64';

    public static function current(): self
    {
        return self::detect(PHP_OS_FAMILY, php_uname('m'), self::usesMusl());
    }

    public static function detect(string $os, string $machine, bool $musl = false): self
    {
        $arch = match (strtolower($machine)) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64' => 'arm64',
            default => $machine,
        };
        $system = match ($os) {
            'Linux' => $musl ? 'linux-musl' : 'linux',
            'Darwin' => 'macos',
            default => strtolower($os),
        };

        return self::tryFrom("{$system}-{$arch}")
            ?? throw new ExtensionException("sqlite-vector has no prebuilt binary for {$os} on {$machine}.");
    }

    public function filename(): string
    {
        return match ($this) {
            self::MacX64, self::MacArm64 => 'vector.dylib',
            self::WindowsX64 => 'vector.dll',
            default => 'vector.so',
        };
    }

    /** Alpine and friends: the PHP binary itself names the musl loader. */
    private static function usesMusl(): bool
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return false;
        }

        return is_file('/etc/alpine-release')
            || (is_readable(PHP_BINARY) && str_contains((string) file_get_contents(PHP_BINARY, length: 4096), 'ld-musl-'));
    }
}
