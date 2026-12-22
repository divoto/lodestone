<?php

/*
 * The package's main promise: the same query gives the same answer as on pgvector.
 * Needs LODESTONE_PGVECTOR_URL, a disposable database whose user may create extensions.
 */

use Divoto\Lodestone\Casts\AsVector;
use Divoto\Lodestone\Registry\VectorColumns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ParityDocument extends Model
{
    protected $table = 'lodestone_parity_docs';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['embedding' => AsVector::class];
}

function parityVector(): array
{
    return array_map(fn () => mt_rand() / mt_getrandmax() * 2 - 1, range(1, 32));
}

beforeEach(function () {
    needsExtension();

    if (! getenv('LODESTONE_PGVECTOR_URL')) {
        $this->markTestSkipped('Set LODESTONE_PGVECTOR_URL to compare with pgvector.');
    }

    config([
        'database.connections.vectors' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'database.connections.pgvector' => ['driver' => 'pgsql', 'url' => getenv('LODESTONE_PGVECTOR_URL'), 'charset' => 'utf8', 'search_path' => 'public'],
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'),
    ]);
    DB::connection('pgvector')->statement('create extension if not exists vector');

    foreach (['vectors', 'pgvector'] as $connection) {
        mt_srand(42);
        Schema::connection($connection)->dropIfExists('lodestone_parity_docs');
        Schema::connection($connection)->create('lodestone_parity_docs', function (Blueprint $table) {
            $table->id();
            $table->integer('tenant');
            $table->vector('embedding', 32)->nullable(); // no index: pgvector's is approximate and skips nulls
        });
        DB::connection($connection)->transaction(function () use ($connection) {
            foreach (range(1, 300) as $i) {
                ParityDocument::on($connection)->create(['tenant' => $i % 5, 'embedding' => $i % 25 === 0 ? null : parityVector()]);
            }
        });
    }

    $this->queries = array_map(fn () => parityVector(), range(1, 10));
});

afterEach(function () {
    if (getenv('LODESTONE_PGVECTOR_URL') && isset($this->queries)) {
        Schema::connection('pgvector')->dropIfExists('lodestone_parity_docs');
        DB::purge('pgvector');
    }
});

it('matches pgvector exactly on full scans', function (Closure $query) {
    foreach ($this->queries as $vector) {
        $expected = $query(ParityDocument::on('pgvector'), $vector);

        expect($expected)->not->toBeEmpty()
            ->and($query(ParityDocument::on('vectors'), $vector))->toBe($expected);
    }
})->with([
    'similar' => [fn (Builder $q, array $v) => $q->whereVectorSimilarTo('embedding', $v, 0.1)->limit(10)->pluck('id')->all()],
    'nearest' => [fn (Builder $q, array $v) => $q->orderByVectorDistance('embedding', $v)->limit(10)->pluck('id')->all()],
    'second page' => [fn (Builder $q, array $v) => $q->orderByVectorDistance('embedding', $v)->forPage(3, 10)->pluck('id')->all()],
    'filtered' => [fn (Builder $q, array $v) => $q->where('tenant', 3)->whereVectorSimilarTo('embedding', $v, 0)->limit(10)->pluck('id')->all()],
    'unordered count' => [fn (Builder $q, array $v) => [$q->whereVectorSimilarTo('embedding', $v, 0.05, order: false)->count()]],
    'or where' => [fn (Builder $q, array $v) => $q->where('tenant', 0)->orWhereVectorDistanceLessThan('embedding', $v, 0.8)->orderBy('id')->pluck('id')->all()],
    'nested or' => [fn (Builder $q, array $v) => $q->where('tenant', '<', 3)->where(fn ($q) => $q->where('id', '<', 60)->orWhereVectorDistanceLessThan('embedding', $v, 0.8))->orderBy('id')->pluck('id')->all()],
    'not similar' => [fn (Builder $q, array $v) => $q->whereNot(fn ($q) => $q->whereVectorDistanceLessThan('embedding', $v, 1))->orderBy('id')->pluck('id')->all()],
    'all, no limit' => [fn (Builder $q, array $v) => $q->orderByVectorDistance('embedding', $v)->orderBy('id')->pluck('id')->all()],
    'paginated' => [fn (Builder $q, array $v) => (fn ($page) => [$page->total(), $page->pluck('id')->all()])($q->whereVectorSimilarTo('embedding', $v, 0)->paginate(7, page: 2))],
]);

it('selects the same distances as pgvector', function () {
    $distances = fn (string $connection, array $vector) => ParityDocument::on($connection)
        ->select('id')->selectVectorDistance('embedding', $vector)->orderBy('id')->pluck('embedding_distance', 'id')->all();

    foreach ($this->queries as $vector) {
        $actual = $distances('vectors', $vector);

        foreach ($distances('pgvector', $vector) as $id => $distance) {
            $distance === null
                ? expect($actual[$id])->toBeNull()
                : expect($actual[$id])->toEqualWithDelta($distance, 1e-6);
        }
    }
});

it('finds at least 9 of pgvector\'s top 10 when quantized', function () {
    $pdo = DB::connection('vectors')->getPdo();
    $columns = app(VectorColumns::class);
    $columns->quantize($pdo, $columns->find($pdo, 'lodestone_parity_docs', 'embedding'));

    foreach ($this->queries as $vector) {
        $top = fn (string $connection) => ParityDocument::on($connection)->orderByVectorDistance('embedding', $vector)->limit(10)->pluck('id')->all();

        expect(count(array_intersect($top('vectors'), $top('pgvector'))))->toBeGreaterThanOrEqual(9);
    }
});
