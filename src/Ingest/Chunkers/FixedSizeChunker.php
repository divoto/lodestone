<?php

namespace Divoto\Lodestone\Ingest\Chunkers;

use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Record;
use InvalidArgumentException;

/** Pieces of about the same length, cut between words, each repeating the end of the one before. */
final readonly class FixedSizeChunker implements Chunker
{
    /** Both in characters. */
    public function __construct(private int $size = 800, private int $overlap = 100)
    {
        if ($size < 1 || $overlap < 0 || $overlap >= $size) {
            throw new InvalidArgumentException('The overlap must be smaller than the chunk size.');
        }
    }

    public function chunk(Record $record): iterable
    {
        foreach ($this->split($record->content) as $number => $text) {
            yield $record->chunk($number, $text);
        }
    }

    /** @return list<string> */
    public function split(string $text): array
    {
        preg_match_all('/\S+\s*/u', $text, $matches);
        $chunks = $words = [];
        $length = $fresh = 0;

        foreach ($matches[0] as $match) {
            foreach (mb_strlen($match) > $this->size ? mb_str_split($match, $this->size) : [$match] as $word) {
                $wordLength = mb_strlen($word);

                if ($length + $wordLength > $this->size && $fresh > 0) {
                    $chunks[] = trim(implode('', $words));
                    $fresh = 0;

                    // Keep the last words as the start of the next piece, as long as the new word still fits.
                    while ($words !== [] && ($length > $this->overlap || $length + $wordLength > $this->size)) {
                        $length -= mb_strlen(array_shift($words));
                    }
                }

                $words[] = $word;
                $length += $wordLength;
                $fresh++;
            }
        }

        return $fresh > 0 ? [...$chunks, trim(implode('', $words))] : $chunks;
    }
}
