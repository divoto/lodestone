<?php

namespace Divoto\Lodestone\Connection;

use Divoto\Lodestone\Exceptions\ExtensionException;
use Divoto\Lodestone\Extension\ExtensionInstaller;
use Divoto\Lodestone\Extension\Platform;
use Illuminate\Contracts\Config\Repository;

class ExtensionLocator
{
    public function __construct(private Repository $config) {}

    /** One directory per version, so a package upgrade never overwrites a binary in use. */
    public function installDirectory(string $version = ExtensionInstaller::VERSION): string
    {
        return $this->config->get('lodestone.binary_dir').DIRECTORY_SEPARATOR.$version;
    }

    public function expectedPath(): string
    {
        return $this->config->get('lodestone.extension_path')
            ?: $this->installDirectory().DIRECTORY_SEPARATOR.Platform::current()->filename();
    }

    public function path(): string
    {
        $engine = $this->config->get('lodestone.engine');

        if ($engine !== 'sqlite-vector') {
            throw new ExtensionException("The Lodestone engine [{$engine}] is not supported yet. Use [sqlite-vector].");
        }

        $path = $this->expectedPath();

        if (! is_file($path)) {
            throw new ExtensionException("The sqlite-vector binary was not found at {$path}. Run: php artisan vector:install");
        }

        return $path;
    }
}
