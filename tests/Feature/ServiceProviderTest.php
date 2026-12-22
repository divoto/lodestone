<?php

use Divoto\Lodestone\LodestoneServiceProvider;
use Illuminate\Support\ServiceProvider;

it('merges the default config', function () {
    expect(config('lodestone.engine'))->toBe('sqlite-vector')
        ->and(config('lodestone.connections'))->toBe(['vectors'])
        ->and(config('lodestone.defaults.distance'))->toBe('COSINE');
});

it('publishes the config file', function () {
    $paths = ServiceProvider::pathsToPublish(LodestoneServiceProvider::class, 'lodestone-config');

    expect($paths)->toHaveCount(1)
        ->and(array_key_first($paths))->toBeFile();
});
