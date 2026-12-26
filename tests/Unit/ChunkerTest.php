<?php

use Divoto\Lodestone\Ingest\Chunkers\FixedSizeChunker;
use Divoto\Lodestone\Ingest\Chunkers\MarkdownChunker;
use Divoto\Lodestone\Ingest\Record;

function chunks(object $chunker, string $text): array
{
    return [...$chunker->chunk(new Record('doc', $text, ['lang' => 'en']))];
}

it('cuts between words, within the size, repeating the end of the last piece', function () {
    $words = array_map(fn (int $i) => "wörd{$i}", range(1, 200));
    $pieces = array_map(fn (Record $chunk) => $chunk->content, chunks(new FixedSizeChunker(100, 20), implode(' ', $words)));

    expect(max(array_map(mb_strlen(...), $pieces)))->toBeLessThanOrEqual(100)
        ->and(array_values(array_unique(explode(' ', implode(' ', $pieces)))))->toBe($words);

    foreach (array_slice($pieces, 1) as $i => $piece) {
        $shared = explode(' ', $piece)[0];
        expect(explode(' ', $pieces[$i]))->toContain($shared);
    }
});

it('handles short texts, long words and no overlap', function () {
    expect(chunks(new FixedSizeChunker, 'short')[0]->key)->toBe('doc#0')
        ->and(chunks(new FixedSizeChunker, 'short')[0]->metadata)->toBe(['lang' => 'en'])
        ->and(array_column(chunks(new FixedSizeChunker(4, 0), 'abcdefghij kl'), 'content'))->toBe(['abcd', 'efgh', 'ij', 'kl'])
        ->and(array_column(chunks(new FixedSizeChunker(4, 3), 'ab cd ef gh'), 'content'))->toBe(['ab', 'cd', 'ef', 'gh'])
        ->and(chunks(new FixedSizeChunker, '  '))->toBe([])
        ->and(fn () => new FixedSizeChunker(10, 10))->toThrow(InvalidArgumentException::class);
});

it('splits markdown by heading and keeps the path', function () {
    $chunks = chunks(new MarkdownChunker, <<<'MD'
        ---
        title: ignored
        ---
        Intro.

        # Guide
        ## Install ##
        Run this:
        ```bash
        # not a heading
        composer install
        ```
        ### Linux
        Easy.
        ## Use
        Go.
        MD);

    expect(array_map(fn (Record $c) => $c->metadata['headings'] ?? null, $chunks))->toBe([null, ['Guide', 'Install'], ['Guide', 'Install', 'Linux'], ['Guide', 'Use']])
        ->and($chunks[1]->content)->toContain('# not a heading')->toStartWith('## Install')
        ->and(array_column($chunks, 'key'))->toBe(['doc#0', 'doc#1', 'doc#2', 'doc#3'])
        ->and($chunks[0]->content)->toBe('Intro.');
});

it('cuts long markdown sections between paragraphs', function () {
    $text = "# T\n\n".str_repeat('a', 30)."\n\n".str_repeat('b', 30)."\n\n".str_repeat('c ', 60);
    $pieces = array_column(chunks(new MarkdownChunker(50), $text), 'content');

    expect($pieces[0])->toBe("# T\n\n".str_repeat('a', 30))->and($pieces[1])->toBe(str_repeat('b', 30))
        ->and(max(array_map(strlen(...), $pieces)))->toBeLessThanOrEqual(50)
        ->and(substr_count(implode('', $pieces), 'c'))->toBe(60);
});
