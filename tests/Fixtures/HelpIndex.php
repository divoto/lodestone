<?php

namespace Divoto\Lodestone\Tests\Fixtures;

use Divoto\Lodestone\Index\VectorIndex;
use Divoto\Lodestone\Ingest\Chunkers\FixedSizeChunker;
use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Embedders\CallbackEmbedder;
use Divoto\Lodestone\Ingest\Record;
use Divoto\Lodestone\Ingest\Sources\CallbackSource;
use RuntimeException;

class HelpIndex extends VectorIndex
{
    public static array $contents = [];

    /** How many texts were embedded. */
    public static int $embedded = 0;

    public static int $dimensions = 2;

    public static string $model = 'test:length';

    public function source(): Source
    {
        return CallbackSource::make(function () {
            foreach (self::$contents as $key => $content) {
                yield new Record($key, $content);
            }
        });
    }

    public function chunker(): Chunker
    {
        return new FixedSizeChunker(50, 0);
    }

    public function embedder(): Embedder
    {
        return CallbackEmbedder::make(static fn (array $texts) => array_map(static fn (string $text) => str_contains($text, 'fail') ? throw new RuntimeException('no') : self::vector($text), $texts), self::$model, self::$dimensions);
    }

    /** @return list<float> */
    public static function vector(string $text): array
    {
        self::$embedded++;

        return self::$dimensions === 2 ? [strlen($text), 1] : array_map(fn (int $i) => sin(crc32($text) % 1000 + $i * strlen($text)), range(1, self::$dimensions));
    }
}
