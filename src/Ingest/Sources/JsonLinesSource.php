<?php

namespace Divoto\Lodestone\Ingest\Sources;

use InvalidArgumentException;

/** A file with one JSON object on each line. */
final class JsonLinesSource extends RowSource
{
    use OpensFiles;

    private string $path = '';

    private ?string $disk = null;

    /**
     * @param  string  $path  A file on this machine, or else on the Storage disk.
     * @param  string|list<string>  $content
     * @param  list<string>  $metadata
     */
    public static function make(string $path, ?string $key = null, string|array $content = [], array $metadata = [], ?string $embedding = null, string $prefix = '', ?string $disk = null): self
    {
        $source = new self($key, $content, $metadata, $embedding, $prefix);
        [$source->path, $source->disk] = [$path, $disk];

        return $source;
    }

    protected function rows(): iterable
    {
        $stream = $this->open($this->path, $this->disk);

        try {
            for ($number = 1; ($line = fgets($stream)) !== false; $number++) {
                $line = trim($this->toUtf8($line));

                if ($line === '') {
                    continue;
                }

                $row = json_decode($line, true);

                yield $number => is_array($row)
                    ? $row
                    : throw new InvalidArgumentException("Line {$number} of [{$this->path}] is not a JSON object.");
            }
        } finally {
            fclose($stream);
        }
    }
}
