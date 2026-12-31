<?php

use Codewithkyrian\Transformers\Transformers;
use Divoto\Lodestone\Casts\AsVector;
use Divoto\Lodestone\Ingest\Record;
use Divoto\Lodestone\Ingest\Sinks\EloquentModel;
use Divoto\Lodestone\Ingest\Sources\CallbackSource;
use Divoto\Lodestone\Lodestone;
use Divoto\Lodestone\Tests\Fixtures\HelpIndex;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

class Guide extends Model
{
    use SoftDeletes;

    protected $connection = 'vectors';

    protected $guarded = [];

    protected $casts = ['embedding' => AsVector::class, 'metadata' => 'array'];
}

beforeEach(function () {
    needsExtension();
    Sleep::fake();
    config([
        'database.connections.vectors' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'),
        'lodestone.indexes' => ['help' => HelpIndex::class],
    ]);
    HelpIndex::$contents = ['a' => 'apple', 'b' => str_repeat('banana ', 10)];
    HelpIndex::$model = 'test:length';
});

it('ingests an index by name', function () {
    $this->artisan('vector:ingest help --dry-run')->expectsOutputToContain('Dry run')->expectsOutputToContain('Texts embedded: 3')->assertSuccessful();
    expect(Schema::connection('vectors')->hasTable('documents'))->toBeFalse();

    $this->artisan('vector:ingest help')->expectsOutputToContain('Done')->assertSuccessful();
    expect(DB::connection('vectors')->table('documents')->pluck('source_key')->all())->toBe(['a#0', 'b#0', 'b#1']);

    HelpIndex::$contents = ['a' => 'apple'];
    $this->artisan('vector:ingest help --prune')->assertSuccessful();
    expect(DB::connection('vectors')->table('documents')->count())->toBe(1);
});

it('reports problems and failed records', function () {
    $this->artisan('vector:ingest nope')->expectsOutputToContain('Defined: help')->assertFailed();
    $this->artisan('vector:ingest help --batch=x')->expectsOutputToContain('--batch must be')->assertFailed();
    $this->artisan('vector:ingest help --prune --limit=1')->expectsOutputToContain('limit')->assertFailed();

    HelpIndex::$contents = ['a' => 'apple', 'z' => 'fail'];
    $this->artisan('vector:ingest help --batch=1')->expectsOutputToContain('1 records failed')->assertFailed();
    expect(DB::connection('vectors')->table('documents')->count())->toBe(1);
});

it('embeds in real queued jobs', function () {
    config(['cache.default' => 'array', 'queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database', 'connection' => 'jobs', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90], 'database.connections.jobs' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::connection('jobs')->create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    HelpIndex::$contents = ['a' => 'apple', 'b' => 'berry', 'c' => 'cherry'];

    $this->artisan('vector:ingest help --queue --batch=2')->assertSuccessful();
    $ready = new Record('ready', 'has a vector', embedding: [0.1, 0.2]);
    Lodestone::ingest(CallbackSource::make(fn () => [$ready]))->embedUsing((new HelpIndex)->embedder())->queue()->run();

    expect(DB::connection('jobs')->table('jobs')->count())->toBe(3)
        ->and(DB::connection('vectors')->table('documents')->count())->toBe(0);

    $this->artisan('queue:work --stop-when-empty --sleep=0')->assertSuccessful();

    expect(DB::connection('jobs')->table('jobs')->count())->toBe(0)
        ->and(DB::connection('vectors')->table('documents')->orderBy('source_key')->pluck('source_key')->all())->toBe(['a#0', 'b#0', 'c#0', 'ready']);
});

it('has the doctor compare the index with its embedder', function () {
    touch($file = tempnam(sys_get_temp_dir(), 'lodestone'));
    config(['database.connections.vectors.database' => $file]);
    $this->artisan('vector:doctor')->expectsOutputToContain('Index [help]: not ingested yet')->assertSuccessful();
    $this->artisan('vector:ingest help')->assertSuccessful();
    $this->artisan('vector:doctor')->expectsOutputToContain('Index [help]: test:length')->assertSuccessful();

    HelpIndex::$model = 'test:other';
    $this->artisan('vector:doctor')->expectsOutputToContain('made by test:length, but it is now set to test:other')->assertFailed();
    DB::purge('vectors');
    unlink($file);
});

it('has the doctor check what a model inside PHP needs', function () {
    class_exists(Transformers::class) ?: require __DIR__.'/../Fixtures/transformers.php';
    touch($file = tempnam(sys_get_temp_dir(), 'lodestone'));
    config(['database.connections.vectors.database' => $file]);
    $this->artisan('vector:doctor')->doesntExpectOutputToContain('FFI')->assertSuccessful();

    config(['lodestone.embedder.driver' => 'transformers']);
    $doctor = $this->artisan('vector:doctor')
        ->expectsOutputToContain('PASS Transformers package: installed')
        ->expectsOutputToContain('WARN FFI for web pages')
        ->expectsOutputToContain('ffi.enable=true');
    extension_loaded('ffi')
        ? $doctor->expectsOutputToContain('PASS FFI on the command line')->assertSuccessful()
        : $doctor->expectsOutputToContain('FAIL FFI on the command line')->assertFailed();
    unset($doctor); // it runs now, while the file is there
    DB::purge('vectors');
    unlink($file);
});

it('stores into your own model, casts and events included', function () {
    Schema::connection('vectors')->create('guides', function (Blueprint $table) {
        $table->id();
        $table->string('source_key')->unique();
        $table->string('content');
        $table->string('content_hash', 64);
        $table->json('metadata');
        $table->vector('embedding', 2);
        $table->softDeletes();
        $table->timestamps();
    });
    $saved = 0;
    Guide::saved(function () use (&$saved) {
        $saved++;
    });
    $run = fn (array $records, ?Closure $change = null) => (function () use ($records, $change) {
        $pipeline = Lodestone::ingest(CallbackSource::make(fn () => $records))->embedUsing((new HelpIndex)->embedder())->into(Guide::class);

        return ($change ? $change($pipeline) : $pipeline)->run();
    })();

    $run([new Record('a', 'apple', ['z' => 1, 'lang' => 'en']), new Record('b', 'pears')]);
    expect($saved)->toBe(2)->and(Guide::first()->metadata)->toBe(['z' => 1, 'lang' => 'en'])->and(Guide::first()->embedding)->toBe([5.0, 1.0])
        ->and($run([new Record('a', 'apple', ['lang' => 'en', 'z' => 1])])->skipped)->toBe(1);

    $changed = $run([new Record('a', 'apple', ['lang' => 'fr'])]);
    expect([$changed->updated, $changed->embedded])->toBe([1, 0])->and(Guide::first()->metadata)->toBe(['lang' => 'fr']);

    expect($run([new Record('c', 'pears')])->embedded)->toBe(0);
    Guide::firstWhere('source_key', 'b')->delete(); // soft delete keeps the key taken
    expect($run([new Record('b', 'plums!')])->updated)->toBe(1)
        ->and($run([new Record('a', 'apple', ['lang' => 'fr'])], fn ($pipeline) => $pipeline->prune())->pruned)->toBe(2)
        ->and(Guide::withTrashed()->pluck('source_key')->all())->toBe(['a']);

    $custom = EloquentModel::make(Guide::class, static fn (Record $record) => ['content' => strtoupper($record->content)]);
    Lodestone::ingest(CallbackSource::make(fn () => [new Record('d', 'dates')]))->embedUsing((new HelpIndex)->embedder())->into(unserialize(serialize($custom)))->run();
    expect(Guide::firstWhere('source_key', 'd')->content)->toBe('DATES');
});
