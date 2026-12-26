<?php

use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Record;
use Divoto\Lodestone\Ingest\Sources\CallbackSource;
use Divoto\Lodestone\Ingest\Sources\CsvSource;
use Divoto\Lodestone\Ingest\Sources\DatabaseSource;
use Divoto\Lodestone\Ingest\Sources\FilesystemSource;
use Divoto\Lodestone\Ingest\Sources\HttpSource;
use Divoto\Lodestone\Ingest\Sources\JsonLinesSource;
use Divoto\Lodestone\Ingest\Sources\MultiSource;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** @return array<string, string> */
function contents(Source $source): array
{
    return array_column([...$source->records()], 'content', 'key');
}

beforeEach(function () {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);
    Http::preventStrayRequests();
});

it('reads csv from a disk or a path', function () {
    $csv = "\xEF\xBB\xBFid;question;answer;lang\n1;\"What; is \"\"it\"\"?\";\"Two\nlines\";en\n\n2;Caf\xE9?;;fr\n";
    Storage::put('faq.csv', $csv);
    $make = fn (string $path, ?string $disk = null) => CsvSource::make($path, key: 'id', content: ['question', 'answer'], metadata: ['lang'], prefix: 'faq:', disk: $disk, delimiter: ';');

    expect(contents($make('faq.csv', 'local')))->toBe(['faq:1' => "What; is \"it\"?\nTwo\nlines", 'faq:2' => 'Café?'])
        ->and(contents($make(Storage::path('faq.csv'))))->toHaveCount(2)
        ->and([...$make('faq.csv')->records()][1]->metadata)->toBe(['lang' => 'fr']);
});

it('says which csv row is wrong', function (string $csv, string $message) {
    Storage::put('bad.csv', $csv);

    expect(fn () => contents(CsvSource::make('bad.csv', key: 'id', content: 'text')))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'cells' => ["id,text\n1,a,b\n", 'Row 2 of [bad.csv] has 3 cells'],
    'field' => ["id,body\n1,a\n", 'Row 2 has no field [text]. It has: id, body'],
    'key' => ["id,text\n,a\n", 'Row 2 has no usable key'],
]);

it('reads json lines with nested fields and ready-made vectors', function () {
    Storage::put('docs.jsonl', '{"id":7,"doc":{"body":"hello"},"vector":[1,2]}'."\n\n".'{"id":8,"doc":{"body":"bye"},"vector":"[3,4]"}');
    $records = [...JsonLinesSource::make('docs.jsonl', key: 'id', content: 'doc.body', embedding: 'vector')->records()];

    expect(array_column($records, 'content', 'key'))->toBe([7 => 'hello', 8 => 'bye'])
        ->and(array_column($records, 'embedding'))->toBe([[1, 2], [3, 4]]);

    Storage::put('bad.jsonl', "{\"id\":1}\nnope");
    expect(fn () => [...JsonLinesSource::make('bad.jsonl')->map(fn (array $row) => null)->records()])->toThrow(InvalidArgumentException::class, 'Line 2');
});

it('reads a query on another connection', function () {
    config(['database.connections.plain' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::connection('plain')->statement('create table articles (id integer, body text)');
    DB::connection('plain')->table('articles')->insert([['id' => 1, 'body' => 'one'], ['id' => 2, 'body' => 'two']]);

    expect(contents(DatabaseSource::make('plain', 'select * from articles where id > ?', key: 'id', content: 'body', bindings: [1])))->toBe([2 => 'two'])
        ->and(contents(DatabaseSource::make('plain', 'select * from articles')->map(fn (array $row) => $row['id'] === 1 ? null : new Record("a{$row['id']}", $row['body']))))->toBe(['a2' => 'two']);
});

it('reads files by glob and turns html into text', function () {
    Storage::put('docs/index.md', '# Hi');
    Storage::put('docs/deep/er/page.html', '<head><title>x</title></head><script>bad()</script><h1>Title</h1><p>A &amp; B<br>next</p>');
    Storage::put('docs/notes.txt', "Caf\xE9");
    Storage::put('docs/image.png', 'x');
    Storage::put('docsother/skip.md', 'no');

    expect(contents(FilesystemSource::make('docs')))->toEqual(['deep/er/page.html' => "Title\n\nA & B\nnext", 'index.md' => '# Hi', 'notes.txt' => 'Café'])
        ->and(array_keys(contents(FilesystemSource::make('docs', '**/*.md'))))->toBe(['index.md'])
        ->and(array_keys(contents(FilesystemSource::make('docs', '*.{md,txt}', prefix: 'help/'))))->toBe(['help/index.md', 'help/notes.txt'])
        ->and(array_keys(contents(FilesystemSource::make('docs', 'deep/*.html'))))->toBe([])
        ->and(contents(FilesystemSource::make('docs', '*.md')->map(fn (Record $r) => new Record('mapped', $r->metadata['path']))))->toBe(['mapped' => 'index.md']);
});

it('says how to read pdf files', function () {
    Storage::put('a.pdf', '%PDF');
    contents(FilesystemSource::make());
})->throws(LogicException::class, 'composer require smalot/pdfparser');

it('follows pages by url', function () {
    Http::fake([
        'api.test/posts' => Http::response(['data' => [['id' => 1, 'body' => 'one']], 'links' => ['next' => 'https://api.test/posts?page=2']]),
        'api.test/posts?page=2' => Http::response(['data' => [['id' => 2, 'body' => 'two']], 'links' => ['next' => '/posts?page=3']]),
        'api.test/posts?page=3' => Http::response(['data' => [], 'links' => ['next' => null]]),
    ]);
    $source = HttpSource::make('https://api.test/posts', key: 'id', content: 'body')->paginate('links.next')->request(fn (PendingRequest $request) => $request->withToken('secret'));

    expect(contents($source))->toBe([1 => 'one', 2 => 'two']);
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer secret'));
});

it('follows pages by cursor and reads other shapes', function () {
    Http::fake([
        'api.test/a?size=1' => Http::response(['result' => ['rows' => [['id' => 1]]], 'cursor' => 'x y']),
        'api.test/a?size=1&after=x%20y' => Http::response(['result' => ['rows' => [['id' => 2]]], 'cursor' => null]),
        'api.test/list' => Http::response([['id' => 3]]),
    ]);
    $map = fn (array $item) => new Record("n{$item['id']}", 'text');

    expect(array_keys(contents(HttpSource::make('https://api.test/a?size=1')->items('result.rows')->paginate('cursor', 'after')->map($map))))->toBe(['n1', 'n2'])
        ->and(array_keys(contents(HttpSource::make('https://api.test/list')->map($map))))->toBe(['n3']);
});

it('stops rather than loop, leak a token or read nothing', function (array $page, string $message) {
    Http::fake(['api.test/*' => Http::response($page)]);

    expect(fn () => contents(HttpSource::make('https://api.test/posts', key: 'id', content: 'body')->paginate('next')))->toThrow(RuntimeException::class, $message);
})->with([
    'loop' => [['data' => [], 'next' => 'https://api.test/posts'], 'twice'],
    'other server' => [['data' => [], 'next' => 'https://evil.test/posts'], 'another server'],
    'other server, no scheme' => [['data' => [], 'next' => '//evil.test/posts'], 'another server'],
    'no list' => [['error' => 'nope'], 'no list of items'],
]);

it('combines sources and keeps named keys apart', function () {
    $one = fn (string $text) => CallbackSource::make(fn () => [new Record('1', $text)]);

    expect(contents(new MultiSource(['faq' => $one('a'), 'posts' => $one('b')])))->toBe(['faq:1' => 'a', 'posts:1' => 'b']);
});
