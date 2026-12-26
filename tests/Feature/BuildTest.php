<?php

use Divoto\Lodestone\Index\IndexFile;
use Divoto\Lodestone\Index\VectorIndex;
use Divoto\Lodestone\Ingest\Chunkers\NoChunker;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Embedders\CallbackEmbedder;
use Divoto\Lodestone\Ingest\Sinks\DocumentsTable;
use Divoto\Lodestone\Ingest\Sources\CallbackSource;
use Divoto\Lodestone\Registry\VectorColumn;
use Divoto\Lodestone\Registry\VectorColumns;
use Divoto\Lodestone\Tests\Fixtures\HelpIndex;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use Laravel\Ai\AiServiceProvider;
use Pdo\Sqlite;

class NotesIndex extends HelpIndex
{
    public string $table = 'notes';
}

function useDatabase(string $path, bool $readOnly = true, array $extra = []): void
{
    config(['database.connections.vectors' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', ...$extra] + ($readOnly ? ['options' => [Sqlite::ATTR_OPEN_FLAGS => Sqlite::OPEN_READONLY]] : [])]);
    DB::purge('vectors');
}

function liveKeys(string $table = 'documents'): array
{
    return DB::connection('vectors')->table($table)->orderBy('source_key')->pluck('source_key')->all();
}

function files(): array
{
    return array_values(array_diff(scandir(test()->folder), ['.', '..']));
}

beforeEach(function () {
    needsExtension();
    Sleep::fake();
    File::ensureDirectoryExists($this->folder = sys_get_temp_dir().'/lodestone-build-'.getmypid().'-'.uniqid());
    config([
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'),
        'lodestone.indexes' => ['help' => HelpIndex::class, 'notes' => NotesIndex::class],
    ]);
    useDatabase($this->live = "{$this->folder}/vectors.sqlite");
    HelpIndex::$contents = ['a' => 'apple', 'b' => 'banana split', 'c' => 'cherry and cream'];
    [HelpIndex::$model, HelpIndex::$dimensions, HelpIndex::$embedded] = ['test:one', 8, 0];
});

afterEach(function () {
    HelpIndex::$dimensions = 2;

    if (isset($this->folder)) {
        DB::purge('vectors');
        File::deleteDirectory($this->folder);
    }
});

it('builds beside the live file, then swaps it in for a read-only connection', function () {
    $this->artisan('vector:build help')->expectsOutputToContain('vector:swap help')->assertSuccessful();
    expect(is_file($this->live))->toBeFalse()->and(files())->toBe(['vectors.build.sqlite', 'vectors.sqlite.lock']);

    $this->artisan('vector:swap help')->expectsOutputToContain('Now live')->assertSuccessful();
    expect(files())->toBe(['vectors.sqlite', 'vectors.sqlite.lock'])->and(liveKeys())->toBe(['a#0', 'b#0', 'c#0']);

    $query = DB::connection('vectors')->table('documents')->orderByVectorDistance('embedding', HelpIndex::vector('banana split'))->limit(1);
    expect($query->toSql())->toContain('vector_quantize_scan')->and($query->value('source_key'))->toBe('b#0');
    DB::connection('vectors')->table('documents')->delete();
})->throws(QueryException::class, 'readonly');

it('embeds only what changed, and everything with --fresh', function () {
    $this->artisan('vector:build help --swap')->assertSuccessful();
    HelpIndex::$embedded = 0;
    HelpIndex::$contents = ['a' => 'apple', 'b' => 'blueberry'];

    $this->artisan('vector:build help --swap')->assertSuccessful();
    expect(HelpIndex::$embedded)->toBe(1)->and(liveKeys())->toBe(['a#0', 'b#0']);

    $this->artisan('vector:build help --fresh --swap')->assertSuccessful();
    expect(HelpIndex::$embedded)->toBe(3);
});

it('starts the table over when the dimensions change', function () {
    $this->artisan('vector:build help --swap')->assertSuccessful();
    [HelpIndex::$dimensions, HelpIndex::$model] = [16, 'test:two'];
    $this->artisan('vector:build help --swap')->assertSuccessful();

    expect(json_decode(DB::connection('vectors')->table('vector_meta')->get()->toJson(), true)[0])->toMatchArray(['dimensions' => 16, 'embedder' => 'test:two']);
});

it('keeps other indexes in the same file, also with --fresh and before a swap', function () {
    $this->artisan('vector:build help')->assertSuccessful();
    $this->artisan('vector:build notes')->assertSuccessful();
    $this->artisan('vector:build help --fresh --swap')->assertSuccessful();

    expect(liveKeys())->toHaveCount(3)->and(liveKeys('notes'))->toHaveCount(3)
        ->and(DB::connection('vectors')->table('vector_meta')->whereNull('quantized_at')->count())->toBe(0);
});

it('continues a failed build without paying twice, and never swaps it in', function () {
    HelpIndex::$contents = ['a' => 'apple', 'b' => 'fail'];
    $this->artisan('vector:build help --batch=1 --swap')->expectsOutputToContain('Run it again to continue')->assertFailed();
    $this->artisan('vector:swap help')->expectsOutputToContain('not finished')->assertFailed();
    $this->artisan('vector:status')->expectsOutputToContain('unfinished')->assertSuccessful();

    HelpIndex::$embedded = 0;
    HelpIndex::$contents['b'] = 'fine now';
    $this->artisan('vector:build help --swap')->assertSuccessful();
    expect(HelpIndex::$embedded)->toBe(1)->and(liveKeys())->toBe(['a#0', 'b#0']);
});

it('refuses an empty source', function () {
    HelpIndex::$contents = [];
    $this->artisan('vector:build help')->expectsOutputToContain('returned nothing')->assertFailed();
});

it('restores the connection after a build, whatever happens', function () {
    $before = config('database.connections.vectors');
    $this->artisan('vector:build help')->assertSuccessful();
    HelpIndex::$contents = ['a' => 'fail'];
    $this->artisan('vector:build help')->assertFailed();

    expect(config('database.connections.vectors'))->toBe($before);
});

it('does not lose what was written to the live file since', function () {
    useDatabase($this->live, readOnly: false);
    $this->artisan('vector:build help --swap')->assertSuccessful();
    $this->artisan('vector:build help')->assertSuccessful();
    DB::connection('vectors')->table('documents')->where('source_key', 'a#0')->update(['content' => 'edited']);

    $this->artisan('vector:status')->expectsOutputToContain('outdated')->assertSuccessful();
    $this->artisan('vector:swap help')->expectsOutputToContain('would lose')->assertFailed();
    expect(DB::connection('vectors')->table('documents')->where('content', 'edited')->exists())->toBeTrue();
    $this->artisan('vector:swap help --force')->assertSuccessful();
    expect(DB::connection('vectors')->table('documents')->where('content', 'edited')->exists())->toBeFalse();
});

it('rolls back, and forward again', function () {
    $this->artisan('vector:swap help --rollback')->expectsOutputToContain('no previous file')->assertFailed();
    $this->artisan('vector:build help --swap')->assertSuccessful();
    HelpIndex::$contents = ['new' => 'new'];
    $this->artisan('vector:build help --swap')->assertSuccessful();
    expect(liveKeys())->toBe(['new#0']);

    $this->artisan('vector:swap help --rollback')->assertSuccessful();
    expect(liveKeys())->toBe(['a#0', 'b#0', 'c#0']);
    $this->artisan('vector:swap help --rollback')->assertSuccessful();
    expect(liveKeys())->toBe(['new#0'])->and(files())->toBe(['vectors.previous.sqlite', 'vectors.sqlite', 'vectors.sqlite.lock']);
});

it('keeps an open transaction on the file it began with', function () {
    useDatabase($this->live, readOnly: false);
    $this->artisan('vector:build help --swap')->assertSuccessful();
    HelpIndex::$contents = ['new' => 'new'];
    $this->artisan('vector:build help')->assertSuccessful();
    config(['database.connections.reader' => config('database.connections.vectors'), 'lodestone.connections' => ['vectors', 'reader']]);
    $reader = DB::connection('reader');

    $reader->transaction(function () use ($reader) {
        $reader->table('documents')->count();
        (new IndexFile($this->live))->swap();
        expect($reader->table('documents')->count())->toBe(3);
    });
    expect($reader->table('documents')->count())->toBe(1);
});

it('takes a live file out of WAL mode, or refuses while others have it open', function () {
    useDatabase($this->live, readOnly: false, extra: ['journal_mode' => 'wal']);
    touch($this->live);
    $this->artisan('vector:ingest help')->assertSuccessful();
    $this->artisan('vector:build help')->assertSuccessful();

    $other = new Sqlite("sqlite:{$this->live}");
    $other->query('select count(*) from documents')->fetchAll();
    DB::purge('vectors');
    $this->artisan('vector:swap help')->expectsOutputToContain('Stop those processes')->assertFailed();
    unset($other);

    $this->artisan('vector:swap help')->assertSuccessful();
    expect(liveKeys())->toHaveCount(3)->and(DB::connection('vectors')->scalar('pragma integrity_check'))->toBe('ok');
})->skip(PHP_OS_FAMILY === 'Windows');

it('does not take opening a live file in WAL mode for a write', function () {
    useDatabase($this->live, readOnly: false, extra: ['journal_mode' => 'wal']);
    touch($this->live);
    $this->artisan('vector:ingest help')->assertSuccessful();
    $file = new IndexFile($this->live);
    $file->startBuild();
    DB::purge('vectors');

    touch("{$this->live}-wal", time() + 5); // what opening it later leaves behind
    expect($file->liveHasChanged($file->buildInfo()))->toBeFalse();
})->skip(PHP_OS_FAMILY === 'Windows');

it('notices a write to a live file in WAL mode right after the build began', function () {
    useDatabase($this->live, readOnly: false, extra: ['journal_mode' => 'wal']);
    touch($this->live);
    $this->artisan('vector:ingest help')->assertSuccessful();
    DB::purge('vectors');
    $file = new IndexFile($this->live);
    time_sleep_until(floor(microtime(true)) + 1.02); // the start of a second, so everything fits in it
    (new Sqlite("sqlite:{$this->live}"))->exec("update documents set content = 'before' where source_key = 'a#0'");
    $file->startBuild();

    (new Sqlite("sqlite:{$this->live}"))->exec("update documents set content = 'edited' where source_key = 'a#0'");
    expect($file->liveHasChanged($file->buildInfo()))->toBeTrue();
})->skip(PHP_OS_FAMILY === 'Windows');

it('allows one build at a time', function () {
    (new IndexFile($this->live))->lock(function () {
        $this->artisan('vector:build help')->expectsOutputToContain('Another build')->assertFailed();
    });
});

it('writes the file elsewhere for another machine', function () {
    $this->artisan("vector:build help --output={$this->folder}/upload.sqlite")->assertSuccessful();
    expect(files())->toBe(['upload.sqlite', 'vectors.sqlite.lock']);

    rename("{$this->folder}/upload.sqlite", (new IndexFile($this->live))->build);
    $this->artisan('vector:swap help')->assertSuccessful();
    expect(liveKeys())->toHaveCount(3);
    $this->artisan("vector:build help --output={$this->live}")->expectsOutputToContain('live file')->assertFailed();
});

it('quantizes a writable index in place, and preloaded searches notice', function () {
    config(['lodestone.preload' => true]);
    useDatabase($this->live, readOnly: false);
    touch($this->live);
    $this->artisan('vector:quantize help')->expectsOutputToContain('no vector column')->assertFailed();
    $this->artisan('vector:ingest help')->assertSuccessful();
    $search = fn () => DB::connection('vectors')->table('documents')->orderByVectorDistance('embedding', HelpIndex::vector('dates'))->limit(1);

    expect($search()->toSql())->toContain('vector_full_scan');
    $this->artisan('vector:quantize help')->expectsOutputToContain('3 vectors quantized as INT8')->assertSuccessful();
    expect($search()->toSql())->toContain('vector_quantize_scan')->and($search()->value('source_key'))->not->toBe('d#0');

    HelpIndex::$contents['d'] = 'dates';
    $this->artisan('vector:ingest help')->assertSuccessful();
    expect($search()->value('source_key'))->toBe('d#0');
    $this->artisan('vector:quantize help --qtype=turbo4')->expectsOutputToContain('4 vectors')->assertSuccessful();
    expect($search()->toSql())->toContain('vector_quantize_scan')->and($search()->value('source_key'))->toBe('d#0');
    $this->artisan('vector:quantize help --qtype=INT8,x=1')->expectsOutputToContain('Use a type')->assertFailed();
});

it('sends you to vector:build when the connection is read-only', function () {
    $this->artisan('vector:build help --swap')->assertSuccessful();
    $this->artisan('vector:ingest help')->expectsOutputToContain('vector:build help --swap')->assertFailed();
    $this->artisan('vector:quantize help')->expectsOutputToContain('vector:build help --swap')->assertFailed();
    $this->artisan('vector:doctor')->expectsOutputToContain('Index [help]: test:one')->assertSuccessful();
});

it('shows the status, also as json', function () {
    $this->artisan('vector:status')->expectsOutputToContain('empty: run vector:build')->assertSuccessful();
    $this->artisan('vector:build help --swap')->assertSuccessful();
    $this->artisan('vector:build help')->assertSuccessful();
    $this->artisan('vector:status')->expectsOutputToContain('ready: run vector:swap help')->assertSuccessful();

    Artisan::call('vector:status --json');
    expect(json_decode(Artisan::output(), true)['help'])->toMatchArray(['rows' => 3, 'model' => 'test:one', 'dimensions' => 8, 'quantized' => true, 'build' => 'ready', 'can_roll_back' => false, 'file' => $this->live]);
});

it('throws a build away when it fails its checks', function () {
    $this->artisan('vector:build help --swap')->assertSuccessful();
    app()->instance(VectorColumns::class, new class extends VectorColumns
    {
        public function quantize(PDO $pdo, VectorColumn $column, string $type = 'INT8', string $maxMemory = '30MB'): int
        {
            return parent::quantize($pdo, $column, $type, $maxMemory) - 1;
        }
    });
    $this->artisan('vector:build help --swap')->expectsOutputToContain('Only 2 of 3 vectors')->assertFailed();
    expect(files())->toBe(['vectors.sqlite', 'vectors.sqlite.lock'])->and(liveKeys())->toHaveCount(3);
});

it('leaves the live file alone when quantizing fails', function () {
    $this->artisan('vector:build help --swap')->assertSuccessful();
    config(['lodestone.quantize.qtype' => 'NOPE']);
    $this->artisan('vector:build help --swap')->assertFailed();
    expect(liveKeys())->toHaveCount(3);
});

/** Without the right to write, which root always has. */
function withoutWriting(string $path, Closure $work): void
{
    if (PHP_OS_FAMILY === 'Windows' || posix_geteuid() === 0) {
        test()->markTestSkipped('File permissions do not stop this user.');
    }

    $mode = fileperms($path) & 0777;
    chmod($path, $mode & 0555);

    try {
        $work();
    } finally {
        chmod($path, $mode);
    }
}

it('only builds indexes that are in a file', function (string $database) {
    new IndexFile($database);
})->with([':memory:', 'file:x?mode=memory'])->throws(InvalidArgumentException::class, 'in a database file');

it('starts over when a build file was cut off', function () {
    $file = new IndexFile($this->live);
    file_put_contents($file->build, str_repeat('not a database ', 100));
    expect($file->buildInfo())->toBeNull();

    $this->artisan('vector:build help --swap')->assertSuccessful();
    expect(liveKeys())->toHaveCount(3);
});

it('keeps the build when it cannot be written elsewhere', function () {
    $this->artisan("vector:build help --output={$this->folder}/missing/upload.sqlite")->expectsOutputToContain('The build is still at')->assertFailed();
    expect(files())->toBe(['vectors.build.sqlite', 'vectors.sqlite.lock']);
});

it('leaves the live file alone when the folder cannot be written to', function () {
    $this->artisan('vector:build help --swap')->assertSuccessful();
    HelpIndex::$contents = ['new' => 'new'];
    $this->artisan('vector:build help')->assertSuccessful();

    withoutWriting($this->folder, fn () => $this->artisan('vector:swap help')->expectsOutputToContain('Cannot write beside')->assertFailed());
    expect(liveKeys())->toHaveCount(3);
    $this->artisan('vector:swap help')->assertSuccessful();
    expect(liveKeys())->toBe(['new#0']);
});

it('swaps a live file it may not write to, unless changes are waiting beside it', function (string $suffix) {
    $this->artisan('vector:build help --swap')->assertSuccessful();
    HelpIndex::$contents = ['new' => 'new'];
    $this->artisan('vector:build help')->assertSuccessful();

    withoutWriting($this->live, function () use ($suffix) {
        file_put_contents($this->live.$suffix, 'changes');
        expect(fn () => (new IndexFile($this->live))->swap(force: true))->toThrow(RuntimeException::class, "{$suffix} holds unsaved changes");
        unlink($this->live.$suffix);
        (new IndexFile($this->live))->swap();
    });
    DB::purge('vectors');
    expect(liveKeys())->toBe(['new#0']);
})->with(['-wal', '-journal']);

it('replaces a file that holds other tables only when nothing in it changed', function () {
    $live = new Sqlite("sqlite:{$this->live}");
    $live->exec('create table other (a); insert into other values (1); drop table other');
    unset($live);

    $this->artisan('vector:build help')->assertSuccessful();
    expect((new IndexFile($this->live))->buildInfo()->base)->toBe('none');
    $this->artisan('vector:swap help')->assertSuccessful();
});

it('says what is wrong with an index definition', function (VectorIndex $index, string $problem) {
    app()->instance($index::class, $index);
    config(['lodestone.indexes' => ['help' => $index::class]]);
    $this->artisan('vector:build help --swap')->expectsOutputToContain($problem)->assertFailed();
    expect(is_file($this->live))->toBeFalse();
})->with([
    'a table that is not created' => fn () => [new class extends HelpIndex
    {
        public function sink(): Sink
        {
            return Mockery::mock(Sink::class);
        }
    }, 'needs a new [documents] table'],
    'a table that nothing was stored in' => fn () => [new class extends HelpIndex
    {
        public string $table = 'wrong';

        public function sink(): Sink
        {
            return DocumentsTable::make('right', $this->connection);
        }
    }, '[wrong] has no vector column'],
]);

it('accepts vectors that are alike, and vectors without a direction', function () {
    $index = new class extends HelpIndex
    {
        public function embedder(): Embedder
        {
            $vectors = ['zero' => [0.0, 0.0], 'short' => [1.0, 2.0], 'long' => [2.0, 4.0], 'longer' => [3.0, 6.0]];

            return CallbackEmbedder::make(static fn (array $texts) => array_map(static fn (string $text) => $vectors[$text], $texts), 'fixed', 2);
        }
    };
    config(['lodestone.indexes' => ['help' => $index::class]]);
    HelpIndex::$contents = array_combine($words = ['zero', 'short', 'long', 'longer'], $words);

    $this->artisan('vector:build help --swap')->assertSuccessful();
    expect(liveKeys())->toHaveCount(4);
});

it('throws a build away when a vector does not find itself', function () {
    $this->artisan('vector:build help --swap')->assertSuccessful();
    app()->instance(VectorColumns::class, new class extends VectorColumns
    {
        public function quantize(PDO $pdo, VectorColumn $column, string $type = 'INT8', string $maxMemory = '30MB'): int
        {
            $rows = parent::quantize($pdo, $column, $type, $maxMemory);

            // Every row gets the vector of another one, which the quantized copy does not know about.
            $pdo->exec('create temp table shuffled as select rowid as id, coalesce(lead(embedding) over (order by rowid), first_value(embedding) over (order by rowid)) as v from documents');
            $pdo->exec('update documents set embedding = (select v from shuffled where id = documents.rowid)');

            return $rows;
        }
    });
    $this->artisan('vector:build help --swap')->expectsOutputToContain('did not find the vector')->assertFailed();
    expect(files())->toBe(['vectors.sqlite', 'vectors.sqlite.lock'])->and(liveKeys())->toHaveCount(3);
});

it('does not split texts by default, and embeds with laravel/ai', function () {
    app()->register(AiServiceProvider::class);
    config(['lodestone.embedder' => ['provider' => 'ollama', 'model' => 'some-model', 'dimensions' => 4]]);
    $index = new class extends VectorIndex
    {
        public function source(): Source
        {
            return CallbackSource::make(fn () => []);
        }
    };

    expect($index->chunker())->toBeInstanceOf(NoChunker::class)->and($index->embedder()->model())->toBe('ollama:some-model');
});
