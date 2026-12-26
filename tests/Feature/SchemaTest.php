<?php

use Divoto\Lodestone\Exceptions\ExtensionException;
use Divoto\Lodestone\Registry\VectorColumns;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

function meta(): array
{
    return Schema::connection('vectors')->hasTable('vector_meta')
        ? DB::connection('vectors')->table('vector_meta')->selectRaw("table_name || '.' || column_name || ':' || dimensions as name")->orderBy('name')->pluck('name')->all()
        : [];
}

function scanCount(string $table, int $dimensions, string $column = 'embedding', string $fn = 'vector_full_scan'): int
{
    return DB::connection('vectors')->scalar("select count(*) from {$fn}('{$table}', '{$column}', ?)", [json_encode(array_fill(0, $dimensions, 1.0))]);
}

function insertVector(string $table, int $dimensions): void
{
    DB::connection('vectors')->insert("insert into {$table} (embedding) values (vector_as_f32(?))", [json_encode(array_fill(0, $dimensions, 1.0))]);
}

function quantize(string $table): void
{
    $pdo = DB::connection('vectors')->getPdo();
    app(VectorColumns::class)->quantize($pdo, app(VectorColumns::class)->find($pdo, $table, 'embedding'));
}

beforeEach(function () {
    needsExtension();
    $this->file = tempnam(sys_get_temp_dir(), 'lodestone');
    config([
        'database.connections.vectors' => ['driver' => 'sqlite', 'database' => $this->file],
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'),
    ]);
    $this->schema = Schema::connection('vectors');
    $this->docs = fn (int $dimensions = 3) => $this->schema->create('docs', function (Blueprint $table) use ($dimensions) {
        $table->id();
        $table->string('title')->nullable();
        $table->vector('embedding', $dimensions)->nullable();
    });
});

afterEach(function () {
    if (isset($this->file)) {
        DB::purge('vectors');
        @unlink($this->file);
    }
});

it('creates a blob column that is searchable at once and on later connections', function () {
    ($this->docs)();
    insertVector('docs', 3);

    expect($this->schema->getColumnType('docs', 'embedding'))->toBe('blob')
        ->and(meta())->toBe(['docs.embedding:3'])
        ->and(scanCount('docs', 3))->toBe(1);

    DB::purge('vectors');

    expect(scanCount('docs', 3))->toBe(1);
});

it('requires dimensions before touching the database', function () {
    expect(fn () => $this->schema->create('docs', fn (Blueprint $table) => $table->vector('embedding')))
        ->toThrow(InvalidArgumentException::class, 'needs its dimensions')
        ->and($this->schema->hasTable('docs'))->toBeFalse();
});

it('runs pgvector index migrations unchanged', function () {
    Log::spy();
    $this->schema->create('docs', function (Blueprint $table) {
        $table->id();
        $table->vector('embedding', 3)->index();
    });
    $this->schema->table('docs', fn (Blueprint $table) => $table->dropVectorIndex(['embedding']));

    expect($this->schema->getIndexes('docs'))->toHaveCount(1); // the primary key
    Log::shouldHaveReceived('debug')->once();
});

it('follows added, renamed, changed and dropped columns', function () {
    $this->schema->create('docs', fn (Blueprint $table) => $table->id());
    expect(meta())->toBe([]);

    $this->schema->table('docs', fn (Blueprint $table) => $table->vector('embedding', 3)->nullable());
    expect(meta())->toBe(['docs.embedding:3']);

    $this->schema->table('docs', fn (Blueprint $table) => $table->renameColumn('embedding', 'vec'));
    expect(meta())->toBe(['docs.vec:3'])->and(scanCount('docs', 3, 'vec'))->toBe(0);

    $this->schema->table('docs', fn (Blueprint $table) => $table->vector('vec', 5)->nullable()->change());
    expect(meta())->toBe(['docs.vec:5'])->and(scanCount('docs', 5, 'vec'))->toBe(0);

    $this->schema->table('docs', fn (Blueprint $table) => $table->dropColumn('vec'));
    expect(meta())->toBe([]);
});

it('follows renamed and dropped tables and clears their quantized data', function () {
    ($this->docs)();
    insertVector('docs', 3);
    quantize('docs');

    $this->schema->rename('docs', 'articles');

    expect(meta())->toBe(['articles.embedding:3'])
        ->and(scanCount('articles', 3))->toBe(1)
        ->and(DB::connection('vectors')->table('vector_meta')->value('quantized_at'))->toBeNull();

    quantize('articles');
    $this->schema->drop('articles');

    expect(meta())->toBe([])
        ->and(array_column($this->schema->getTables(), 'name'))->toEqualCanonicalizing(['_sqliteai_vector', 'vector_meta']);
});

it('drops a quantized column', function () {
    ($this->docs)();
    insertVector('docs', 3);
    quantize('docs');

    $this->schema->table('docs', fn (Blueprint $table) => $table->dropColumn('embedding'));

    expect(meta())->toBe([])->and($this->schema->hasTable('vector0_docs_embedding'))->toBeFalse();
});

it('keeps vectors when another column change rebuilds the table', function () {
    ($this->docs)();
    insertVector('docs', 3);
    quantize('docs');

    $this->schema->table('docs', fn (Blueprint $table) => $table->text('title')->nullable()->change());

    expect(meta())->toBe(['docs.embedding:3'])
        ->and(scanCount('docs', 3))->toBe(1)
        ->and(DB::connection('vectors')->table('vector_meta')->value('quantized_at'))->toBeNull();
});

it('recreates a table with other dimensions', function () {
    ($this->docs)(3);
    $this->schema->drop('docs');
    ($this->docs)(4);
    insertVector('docs', 4);

    expect(meta())->toBe(['docs.embedding:4'])->and(scanCount('docs', 4))->toBe(1);
});

it('explains why an in-memory column cannot change dimensions', function () {
    config(['database.connections.vectors.database' => ':memory:']);
    DB::purge('vectors');
    $schema = Schema::connection('vectors');
    $schema->create('docs', fn (Blueprint $table) => $table->vector('embedding', 3));
    $schema->drop('docs');

    $schema->create('docs', fn (Blueprint $table) => $table->vector('embedding', 4));
})->throws(ExtensionException::class, 'needs a new connection');

it('records the real table name when there is a prefix', function () {
    config(['database.connections.vectors.prefix' => 'app_']);
    DB::purge('vectors');
    Schema::connection('vectors')->create('docs', fn (Blueprint $table) => $table->vector('embedding', 3));

    expect(array_column(app(VectorColumns::class)->all(DB::connection('vectors')->getPdo()), 'table'))->toBe(['app_docs']);
});

it('writes nothing when pretending', function () {
    DB::connection('vectors')->pretend(fn () => ($this->docs)());

    expect($this->schema->hasTable('docs'))->toBeFalse()->and($this->schema->hasTable('vector_meta'))->toBeFalse();
});

it('wipes a memory-mapped file safely while another connection reads it', function (string $database) {
    config(['database.connections.vectors.database' => $database === 'file' ? $this->file : $database]);
    DB::purge('vectors');
    $schema = Schema::connection('vectors');
    $create = fn (int $dimensions) => $schema->create('docs', function (Blueprint $table) use ($dimensions) {
        $table->id();
        $table->vector('embedding', $dimensions);
    });
    $create(500);
    DB::connection('vectors')->transaction(function () {
        foreach (range(1, 100) as $i) {
            insertVector('docs', 500);
        }
    });
    config(['database.connections.reader' => config('database.connections.vectors'), 'lodestone.connections' => ['vectors', 'reader']]);
    $reads = $database === 'file';
    $reads && DB::connection('reader')->table('docs')->get();
    $reader = $reads ? DB::connection('reader')->getPdo() : null;

    $schema->dropAllTables();

    expect($schema->hasTable('docs'))->toBeFalse();
    $create(4);
    insertVector('docs', 4);
    quantize('docs');

    expect(scanCount('docs', 4, fn: 'vector_quantize_scan'))->toBe(1);
    $reads && expect((int) $reader->query('select count(*) from docs')->fetchColumn())->toBe(100) // the old handle
        ->and(DB::connection('reader')->table('docs')->count())->toBe(1); // the connection moves on
    DB::purge('reader');
})->with(['file', ':memory:']);

it('survives a missing table and has the doctor report it', function () {
    ($this->docs)();
    DB::connection('vectors')->statement('drop table docs');
    DB::purge('vectors');

    expect(DB::connection('vectors')->scalar('select 1'))->toBe(1);
    $this->artisan('vector:doctor')->expectsOutputToContain('docs.embedding')->expectsOutputToContain('Fix: Rebuild the index')->assertFailed();
});

it('rolls vector_meta back with a failed transaction', function () {
    $this->schema->create('docs', fn (Blueprint $table) => $table->id());
    DB::connection('vectors')->beginTransaction();
    $this->schema->table('docs', fn (Blueprint $table) => $table->vector('embedding', 3)->nullable());
    DB::connection('vectors')->rollBack();

    expect(meta())->toBe([]);
});
