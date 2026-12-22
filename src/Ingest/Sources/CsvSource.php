<?php

namespace Divoto\Lodestone\Ingest\Sources;

use InvalidArgumentException;

/** A CSV file with a header row. */
final class CsvSource extends RowSource
{
    use OpensFiles;

    private string $path = '';

    private ?string $disk = null;

    private string $delimiter = ',';

    /**
     * @param  string  $path  A file on this machine, or else on the Storage disk.
     * @param  string|list<string>  $content
     * @param  list<string>  $metadata
     */
    public static function make(string $path, ?string $key = null, string|array $content = [], array $metadata = [], ?string $embedding = null, string $prefix = '', ?string $disk = null, string $delimiter = ','): self
    {
        $source = new self($key, $content, $metadata, $embedding, $prefix);
        [$source->path, $source->disk, $source->delimiter] = [$path, $disk, $delimiter];

        return $source;
    }

    protected function rows(): iterable
    {
        $stream = $this->open($this->path, $this->disk);

        try {
            $header = null;

            for ($number = 1; ($cells = fgetcsv($stream, null, $this->delimiter, escape: '')) !== false; $number++) {
                if ($cells === [null]) {
                    continue; // a blank line
                }

                $cells = array_map(fn (?string $cell) => $this->toUtf8((string) $cell), $cells);

                if ($header === null) {
                    $header = array_map(trim(...), $cells);
                } elseif (count($cells) !== count($header)) {
                    throw new InvalidArgumentException("Row {$number} of [{$this->path}] has ".count($cells).' cells, but the header has '.count($header).'.');
                } else {
                    yield $number => array_combine($header, $cells);
                }
            }
        } finally {
            fclose($stream);
        }
    }
}
