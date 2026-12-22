<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Connection\ExtensionLocator;
use Divoto\Lodestone\Extension\Doctor;
use Divoto\Lodestone\Extension\ExtensionInstaller;
use Divoto\Lodestone\Extension\Platform;
use Illuminate\Console\Command;
use Throwable;

class InstallCommand extends Command
{
    protected $signature = 'vector:install
        {--release= : sqlite-vector version to install instead of the tested one}
        {--checksum= : SHA-256 of the release archive, required with another --release}
        {--path= : Directory to install into}
        {--force : Download even if the binary is already there}';

    protected $description = 'Download and verify the sqlite-vector binary for this platform';

    public function handle(ExtensionInstaller $installer, ExtensionLocator $locator, Doctor $doctor): int
    {
        try {
            $platform = Platform::current();
            $version = $this->option('release') ?: ExtensionInstaller::VERSION;
            $directory = $this->option('path') ?: $locator->installDirectory($version);
            $path = $directory.DIRECTORY_SEPARATOR.$platform->filename();

            if (is_file($path) && ! $this->option('force')) {
                $this->info("Already installed: {$path}");
            } else {
                $this->line("Downloading sqlite-vector {$version} for {$platform->value}...");
                $path = $installer->install($platform, $directory, $version, $this->option('checksum') ?: null);
                $this->info("Installed: {$path}");
            }

            $this->line('Loaded sqlite-vector '.$doctor->probe($path));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($path !== $locator->expectedPath()) {
            $this->warn("To use this binary, set LODESTONE_EXTENSION_PATH={$path}");
        }

        return self::SUCCESS;
    }
}
