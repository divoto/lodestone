<?php

namespace Divoto\Lodestone;

use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Pipeline;

final class Lodestone
{
    public static function ingest(Source $source): Pipeline
    {
        return new Pipeline($source);
    }
}
