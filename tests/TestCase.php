<?php

namespace Divoto\Lodestone\Tests;

use Divoto\Lodestone\LodestoneServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [LodestoneServiceProvider::class];
    }
}
