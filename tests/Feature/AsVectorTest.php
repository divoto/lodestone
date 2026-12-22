<?php

use Divoto\Lodestone\Casts\AsVector;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Database\Eloquent\Casts\AsVector as CoreAsVector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VectorDocument extends Model
{
    protected $table = 'docs';

    protected $connection = 'vectors';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['embedding' => AsVector::class];
}

class CoreCastDocument extends VectorDocument
{
    protected $casts = ['embedding' => CoreAsVector::class];
}

beforeEach(function () {
    config([
        'database.connections.vectors' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'database.connections.plain' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'),
    ]);
    $this->createDocs = fn () => Schema::connection('vectors')->create('docs', function (Blueprint $table) {
        $table->id();
        $table->string('title')->nullable();
        $table->vector('embedding', 3)->nullable();
    });
});

it('stores blobs and reads float arrays', function () {
    needsExtension();
    ($this->createDocs)();

    $created = VectorDocument::create(['embedding' => [1, 0.5, -2]]);
    $found = VectorDocument::find($created->id);

    expect($created->embedding)->toBe([1.0, 0.5, -2.0])
        ->and($found->embedding)->toBe([1.0, 0.5, -2.0])
        ->and($found->toArray()['embedding'])->toBe([1.0, 0.5, -2.0])
        ->and($found->toJson())->toBeJson()
        ->and(DB::connection('vectors')->scalar('select typeof(embedding) from docs'))->toBe('blob')
        ->and(DB::connection('vectors')->scalar("select distance from vector_full_scan('docs', 'embedding', '[1, 0.5, -2]')"))->toEqualWithDelta(0, 1e-6);
});

it('is dirty only when the stored vector would change', function () {
    needsExtension();
    ($this->createDocs)();
    $document = VectorDocument::create(['embedding' => [0.1, 0.2, 0.3]])->fresh();

    $document->embedding = [0.1, 0.2, 0.3];
    expect($document->isDirty())->toBeFalse();

    $document->embedding = [0.1, 0.2, 0.4];
    expect($document->isDirty('embedding'))->toBeTrue();
    $document->save();
    expect($document->isDirty())->toBeFalse()->and($document->fresh()->embedding[2])->toEqualWithDelta(0.4, 1e-6);

    $document->update(['embedding' => null]);
    expect($document->fresh()->embedding)->toBeNull();

    $document->update(['embedding' => [1, 2, 3]]);
    expect($document->fresh()->embedding)->toBe([1.0, 2.0, 3.0]);
});

it('works with query builder inserts, updates, upserts and wheres', function () {
    needsExtension();
    ($this->createDocs)();
    $docs = fn () => DB::connection('vectors')->table('docs');
    [$a, $b] = [PackedVector::from([1, 0, 0]), PackedVector::from([0, 1, 0])];

    $docs()->insert([['id' => 1, 'title' => 'a', 'embedding' => $a], ['id' => 2, 'title' => null, 'embedding' => $a]]);
    $docs()->where('id', 2)->update(['title' => 'b', 'embedding' => $b]);
    $docs()->upsert([['id' => 1, 'title' => 'c', 'embedding' => $b]], 'id');

    expect($docs()->where('embedding', $b)->orderBy('id')->pluck('title', 'id')->all())->toBe([1 => 'c', 2 => 'b'])
        ->and(DB::connection('vectors')->select($docs()->where('embedding', $b)->toRawSql()))->toHaveCount(2);
});

it('refuses anything but a vector of the right size, however it is written', function (Closure $write) {
    needsExtension();
    ($this->createDocs)();

    expect($write)->toThrow(QueryException::class, 'expected a packed vector of 3 dimensions')
        ->and(DB::connection('vectors')->table('docs')->count())->toBe(0);
})->with([
    'model' => [fn () => VectorDocument::create(['embedding' => [1, 2]])],
    'query builder' => [fn () => DB::connection('vectors')->table('docs')->insert(['embedding' => PackedVector::from([1, 2, 3, 4])])],
    'json text from the core cast' => [fn () => CoreCastDocument::create(['embedding' => [1, 2, 3]])],
    'bytes bound as text' => [fn () => DB::connection('vectors')->table('docs')->insert(['embedding' => pack('g*', 1, 2, 3)])],
]);

it('keeps refusing wrong sizes after the table is rebuilt', function () {
    needsExtension();
    ($this->createDocs)();
    VectorDocument::create(['embedding' => [1, 2, 3]]);
    Schema::connection('vectors')->table('docs', fn (Blueprint $table) => $table->text('title')->nullable()->change());

    expect(VectorDocument::first()->embedding)->toBe([1.0, 2.0, 3.0])
        ->and(fn () => VectorDocument::create(['embedding' => [1, 2]]))->toThrow(QueryException::class, '3 dimensions');
});

it('rejects a value that is not an array', function () {
    new VectorDocument(['embedding' => 'text']);
})->throws(InvalidArgumentException::class, 'must be an array of floats');

it('behaves like the core cast on other connections', function () {
    Schema::connection('plain')->create('docs', function (Blueprint $table) {
        $table->id();
        $table->text('embedding')->nullable();
    });
    $document = (new VectorDocument)->setConnection('plain');
    $document->embedding = PackedVector::from([1, 0.5]);
    $document->save();

    expect(DB::connection('plain')->table('docs')->value('embedding'))->toBeJson()
        ->and($document->fresh()->embedding)->toBe([1.0, 0.5])
        ->and($document->fresh()->fill(['embedding' => [1, 0.5]])->isDirty())->toBeFalse();
});
