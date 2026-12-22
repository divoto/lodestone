<?php

use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Exceptions\ExtensionException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;

beforeEach(function () {
    $this->file = tempnam(sys_get_temp_dir(), 'lodestone');
    config([
        'database.connections.vectors' => ['driver' => 'sqlite', 'database' => $this->file],
        'database.connections.plain' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'database.connections.readonly' => [
            'driver' => 'sqlite',
            'database' => $this->file,
            'options' => [Sqlite::ATTR_OPEN_FLAGS => Sqlite::OPEN_READONLY],
        ],
        'lodestone.connections' => ['vectors', 'readonly'],
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH') ?: null,
    ]);
});

afterEach(function () {
    DB::purge('vectors');
    DB::purge('readonly');
    @unlink($this->file);
});

function needsExtension(): void
{
    if (! is_file((string) getenv('LODESTONE_EXTENSION_PATH'))) {
        test()->markTestSkipped('Set LODESTONE_EXTENSION_PATH to run extension tests.');
    }
}

it('leaves other sqlite connections alone, even with no binary', function () {
    config(['lodestone.extension_path' => '/missing/vector.so']);

    expect(DB::connection('plain')::class)->toBe(SQLiteConnection::class)
        ->and(DB::connection('plain')->scalar('select 1'))->toBe(1);
});

it('says how to install a missing binary', function () {
    config(['lodestone.extension_path' => '/missing/vector.so']);

    DB::connection('vectors')->getPdo();
})->throws(ExtensionException::class, 'vector:install');

it('rejects an engine it cannot load', function () {
    config(['lodestone.engine' => 'sqlite-vec']);

    DB::connection('vectors')->getPdo();
})->throws(ExtensionException::class, 'not supported yet');

it('loads the extension on vector connections', function () {
    needsExtension();

    expect(DB::connection('vectors'))->toBeInstanceOf(VectorSqliteConnection::class)
        ->and(DB::connection('vectors')->scalar('select vector_version()'))->toBeString()
        ->and(DB::connection('vectors')->scalar('pragma mmap_size'))->toBeGreaterThan(0);
});

it('lets a connection choose its own mmap size', function () {
    needsExtension();
    config(['database.connections.vectors.pragmas' => ['mmap_size' => 4096]]);

    expect(DB::connection('vectors')->scalar('pragma mmap_size'))->toBe(4096);
});

it('explains a read-only file that was never opened for writing', function () {
    needsExtension();

    expect(fn () => DB::connection('readonly')->getPdo())->toThrow(ExtensionException::class, 'writable vector connection first');

    DB::connection('vectors')->getPdo();
    DB::purge('readonly');

    expect(DB::connection('readonly')->scalar('select vector_version()'))->toBeString();
});

it('passes the doctor when everything is set up', function () {
    needsExtension();

    $this->artisan('vector:doctor', ['--connection' => 'vectors'])
        ->expectsOutputToContain('Connection [vectors]: sqlite-vector')
        ->assertSuccessful();
});

it('has the doctor print a fix', function (array $config, string $connection, string $fix) {
    needsExtension();
    config($config);

    $this->artisan('vector:doctor', ['--connection' => $connection])->expectsOutputToContain($fix)->assertFailed();
})->with([
    'missing binary' => [['lodestone.extension_path' => '/missing/vector.so'], 'vectors', 'Fix: Run: php artisan vector:install'],
    'broken binary' => [['lodestone.extension_path' => __FILE__], 'vectors', 'vector:install --force'],
    'unlisted connection' => [[], 'plain', "Add 'plain' to 'connections'"],
    'undefined connection' => [['lodestone.connections' => ['nope']], 'nope', "Add a 'nope' connection"],
    'wrong driver' => [['database.connections.vectors.driver' => 'mysql'], 'vectors', "Set its driver to 'sqlite'"],
    'missing file' => [['database.connections.vectors.database' => '/missing/v.sqlite'], 'vectors', 'Check that the database file exists'],
]);
