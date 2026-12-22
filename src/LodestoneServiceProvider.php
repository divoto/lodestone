<?php

namespace Divoto\Lodestone;

use Illuminate\Support\ServiceProvider;

class LodestoneServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/lodestone.php', 'lodestone');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/lodestone.php' => config_path('lodestone.php'),
            ], 'lodestone-config');
        }
    }
}
