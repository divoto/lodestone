<?php

use Divoto\Lodestone\Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Feature');

function needsExtension(): void
{
    if (! is_file((string) getenv('LODESTONE_EXTENSION_PATH'))) {
        test()->markTestSkipped('Set LODESTONE_EXTENSION_PATH to run extension tests.');
    }
}
