<?php

namespace Divoto\Lodestone\Ingest\Chunkers;

use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Record;

/** One piece per section. The headings above it are kept in the "headings" metadata. */
final readonly class MarkdownChunker implements Chunker
{
    /** @param  int  $maxSize  In characters. Longer sections are cut between paragraphs. */
    public function __construct(private int $maxSize = 1200) {}

    public function chunk(Record $record): iterable
    {
        $number = 0;

        foreach ($this->sections($record->content) as [$headings, $text]) {
            foreach ($this->fit($text) as $piece) {
                yield $record->chunk($number++, $piece, $headings === [] ? [] : ['headings' => $headings]);
            }
        }
    }

    /** @return iterable<array{list<string>, string}> */
    private function sections(string $markdown): iterable
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = (string) preg_replace('/\A---\n.*?\n---\n/s', '', $markdown);
        $path = $lines = [];
        $fence = null;
        $hasBody = false;

        foreach (explode("\n", $markdown) as $line) {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $match)) {
                $fence = match (true) {
                    $fence === null => $match[1],
                    str_starts_with($match[1], $fence) => null,
                    default => $fence,
                };
            }

            // A "#" inside a code block is a comment, not a heading.
            if ($fence === null && preg_match('/^ {0,3}(#{1,6})[ \t]+(.+?)[ \t]*#*[ \t]*$/', $line, $match)) {
                if ($hasBody) {
                    yield [array_values($path), trim(implode("\n", $lines))];
                }

                $level = strlen($match[1]);
                $path = array_filter($path, fn (int $known) => $known < $level, ARRAY_FILTER_USE_KEY);
                $path[$level] = $match[2];
                [$lines, $hasBody] = [[$line], false];
            } else {
                $lines[] = $line;
                $hasBody = $hasBody || trim($line) !== '';
            }
        }

        if ($hasBody) {
            yield [array_values($path), trim(implode("\n", $lines))];
        }
    }

    /** @return list<string> */
    private function fit(string $text): array
    {
        if (mb_strlen($text) <= $this->maxSize) {
            return [$text];
        }

        $pieces = [];
        $current = '';

        foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
            if ($current !== '' && mb_strlen($current) + mb_strlen($paragraph) + 2 > $this->maxSize) {
                $pieces[] = $current;
                $current = '';
            }

            if (mb_strlen($paragraph) > $this->maxSize) {
                array_push($pieces, ...(new FixedSizeChunker($this->maxSize, 0))->split($paragraph));
            } else {
                $current .= ($current === '' ? '' : "\n\n").$paragraph;
            }
        }

        return $current === '' ? $pieces : [...$pieces, $current];
    }
}
