<?php

use Divoto\Lodestone\Casts\AsVector;
use Divoto\Lodestone\Concerns\HasVectorSearch;
use Divoto\Lodestone\Registry\VectorColumns;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Stringable;

class SearchDocument extends Model
{
    use HasVectorSearch, SoftDeletes;

    protected $table = 'docs';

    protected $connection = 'vectors';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['embedding' => AsVector::class];
}

function docs(): Illuminate\Database\Query\Builder
{
    return DB::connection('vectors')->table('docs');
}

function quantizeDocs(): void
{
    $columns = app(VectorColumns::class);
    $pdo = DB::connection('vectors')->getPdo();
    $columns->quantize($pdo, $columns->find($pdo, 'docs', 'embedding'));
}

beforeEach(function () {
    needsExtension();
    config([
        'database.connections.vectors' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'),
    ]);
    Schema::connection('vectors')->create('docs', function (Blueprint $table) {
        $table->id();
        $table->string('title');
        $table->integer('distance')->default(7); // must not clash with the scan
        $table->softDeletes();
        $table->vector('embedding', 2)->nullable();
    });
    // Cosine distance from [1, 0]: east 0, north-east 0.29, north 1, west 2.
    foreach (['west' => [-1, 0], 'north' => [0, 1], 'east' => [1, 0], 'none' => null, 'north-east' => [1, 1]] as $title => $vector) {
        docs()->insert(['title' => $title, 'embedding' => $vector ? PackedVector::from($vector) : null]);
    }
});

it('asks the scan for the nearest rows when nothing else filters', function () {
    $query = docs()->whereVectorSimilarTo('embedding', [1, 0], 0.5)->limit(3)->offset(1);
    $alias = 'vs_'.substr(md5('embedding|'.pack('g*', 1, 0)), 0, 12);

    expect($query->toSql())->toBe(
        "select \"docs\".* from \"docs\" inner join (select rowid as \"{$alias}_rowid\", distance as \"{$alias}_distance\""
        ." from vector_full_scan('docs', 'embedding', ?, 4)) as \"{$alias}\" on \"{$alias}_rowid\" = \"docs\".\"rowid\""
        ." where \"{$alias}_distance\" <= cast(? as real) order by \"{$alias}_distance\" asc nulls last limit 3 offset 1"
    )->and($query->getBindings())->toEqual([PackedVector::from([1, 0]), 0.5])
        ->and($query->pluck('title')->all())->toBe(['north-east']);
});

it('streams every row when something else decides the result', function (Closure $change) {
    $query = docs()->whereVectorSimilarTo('embedding', [1, 0], 0.1)->limit(2);

    expect($query->toSql())->toContain('?, 2)')->and($change($query)->toSql())->not->toContain('?, 2)');
})->with([
    'where' => [fn ($q) => $q->where('title', 'east')],
    'or where' => [fn ($q) => $q->orWhere('title', 'east')],
    'second order' => [fn ($q) => $q->orderBy('id')],
    'join' => [fn ($q) => $q->join('docs as d2', 'd2.id', '=', 'docs.id')],
    'group' => [fn ($q) => $q->groupBy('title')],
    'distinct' => [fn ($q) => $q->distinct()],
    'union' => [fn ($q) => $q->union(docs())],
    'no limit' => [fn ($q) => $q->limit(null)->offset(null)],
    'second vector' => [fn ($q) => $q->whereVectorDistanceLessThan('embedding', [0, 1], 1)],
]);

it('returns only table columns, in order', function () {
    $rows = docs()->whereVectorSimilarTo('embedding', [1, 0], 0.5)->get();

    expect($rows->pluck('title')->all())->toBe(['east', 'north-east'])
        ->and(array_keys((array) $rows[0]))->toBe(['id', 'title', 'distance', 'deleted_at', 'embedding']);
});

it('filters before limiting', function () {
    expect(docs()->where('distance', 7)->where('title', 'like', 'n%')->orderByVectorDistance('embedding', [1, 0])->limit(1)->value('title'))->toBe('north-east');
});

it('selects the distance under the name core uses, or your own', function () {
    $row = docs()->where('title', 'north')->selectVectorDistance('embedding', [1, 0])->selectVectorDistance('embedding', [1, 0], 'far')->first();

    expect((array) $row)->toBe(['embedding_distance' => 1.0, 'far' => 1.0])
        ->and(substr_count(docs()->selectVectorDistance('embedding', [1, 0])->whereVectorSimilarTo('embedding', [1, 0])->toSql(), 'vector_full_scan'))->toBe(1);
});

it('keeps bindings in order with selects, joins, wheres and havings', function () {
    $titles = docs()
        ->selectRaw('? as label', ['x'])->addSelect('docs.title')
        ->join('docs as twin', fn ($join) => $join->on('twin.id', '=', 'docs.id')->where('twin.distance', '=', 7))
        ->where('docs.title', '!=', 'east')
        ->whereVectorSimilarTo('docs.embedding', [1, 0], -1)
        ->join('docs as third', fn ($join) => $join->on('third.id', '=', 'docs.id')->where('third.title', '!=', 'west'))
        ->groupBy('docs.id')->havingRaw('count(*) = cast(? as integer)', [1])
        ->get();

    expect($titles->pluck('title')->all())->toBe(['north-east', 'north'])->and($titles[0]->label)->toBe('x');
});

it('works in nested closures, or-wheres and negations', function () {
    $near = fn ($query) => $query->whereVectorDistanceLessThan('embedding', [1, 0], 0.1);

    expect(docs()->where('title', 'none')->orWhereVectorDistanceLessThan('embedding', [1, 0], 0.1)->orderBy('id')->pluck('title')->all())->toBe(['east', 'none'])
        ->and(docs()->where('title', 'none')->orWhere($near)->orderBy('id')->pluck('title')->all())->toBe(['east', 'none'])
        ->and(docs()->where($near)->pluck('title')->all())->toBe(['east'])
        ->and(docs()->whereNot($near)->orderBy('id')->pluck('title')->all())->toBe(['west', 'north', 'north-east'])
        ->and(SearchDocument::query()->where('title', 'none')->orWhere(fn (Builder $query) => $near($query))->orderBy('id')->pluck('title')->all())->toBe(['east', 'none']);
});

it('puts rows without a vector last when there is no limit', function () {
    expect(docs()->orderByVectorDistance('embedding', [1, 0])->pluck('title')->all())->toBe(['east', 'north-east', 'north', 'west', 'none'])
        ->and(docs()->orderByVectorDistance('embedding', [1, 0])->limit(9)->pluck('title')->all())->toBe(['east', 'north-east', 'north', 'west']);
});

it('counts, paginates, checks existence, chunks and unions', function () {
    $similar = fn () => docs()->whereVectorSimilarTo('embedding', [1, 0], 0);
    $page = $similar()->paginate(2, page: 2);

    expect($similar()->count())->toBe(3)
        ->and($page->total())->toBe(3)->and($page->pluck('title')->all())->toBe(['north'])
        ->and($similar()->exists())->toBeTrue()
        ->and($similar()->lazy(1)->pluck('title')->all())->toBe(['east', 'north-east', 'north'])
        ->and(docs()->select('title')->where('title', 'west')->union(docs()->select('title')->whereVectorDistanceLessThan('embedding', [1, 0], 0.1))->pluck('title')->all())->toEqualCanonicalizing(['west', 'east'])
        ->and(docs()->whereExists(fn ($query) => $query->selectRaw('1')->from('docs as inner_docs')->whereColumn('inner_docs.id', 'docs.id')->whereVectorDistanceLessThan('embedding', [1, 0], 0.1))->pluck('title')->all())->toBe(['east']);
});

it('updates and deletes by similarity', function () {
    docs()->whereVectorDistanceLessThan('embedding', [1, 0], 0.5)->update(['title' => 'near', 'embedding' => PackedVector::from([1, 0])]);
    expect(docs()->where('title', 'near')->count())->toBe(2);

    docs()->whereVectorDistanceLessThan('embedding', [1, 0], 0.5)->delete();
    expect(docs()->orderBy('id')->pluck('title')->all())->toBe(['west', 'north', 'none']);
});

it('follows table aliases, joined tables and prefixes', function () {
    expect(DB::connection('vectors')->table('docs as d')->where('d.title', '!=', 'east')->whereVectorSimilarTo('d.embedding', [1, 0], 0.5)->pluck('d.title')->all())->toBe(['north-east']);

    Schema::connection('vectors')->create('posts', function (Blueprint $table) {
        $table->id();
        $table->foreignId('doc_id');
    });
    DB::connection('vectors')->table('posts')->insert(['doc_id' => 3]);
    $row = DB::connection('vectors')->table('posts')->whereVectorSimilarTo('docs.embedding', [1, 0], 0.5)->join('docs', 'docs.id', '=', 'posts.doc_id')->first();
    expect($row->title)->toBe('east')->and($row->doc_id)->toBe(3);

    config(['database.connections.vectors.prefix' => 'app_']);
    DB::purge('vectors');
    Schema::connection('vectors')->create('docs', fn (Blueprint $table) => $table->vector('embedding', 2));
    docs()->insert(['embedding' => PackedVector::from([1, 0])]);
    expect(docs()->whereVectorSimilarTo('embedding', [1, 0])->limit(1)->get())->toHaveCount(1);
});

it('embeds text through laravel/ai, and says so when it is missing', function () {
    Stringable::flushMacros();
    expect(fn () => docs()->whereVectorSimilarTo('embedding', 'going east'))->toThrow(LogicException::class, 'laravel/ai');

    Stringable::macro('toEmbeddings', fn ($provider = null, $dimensions = null, $model = null, $cache = null) => [1, 0]);

    try {
        expect(docs()->whereVectorSimilarTo('embedding', 'going east')->first()->title)->toBe('east')
            ->and(SearchDocument::similarTo('going east', 1)->value('title'))->toBe('east');
    } finally {
        Stringable::flushMacros();
    }
});

it('explains bad queries', function (Closure $query, string $message) {
    expect($query)->toThrow($message);
})->with([
    'not a vector column' => [fn () => docs()->whereVectorSimilarTo('title', [1, 0])->get(), 'not a vector column'],
    'unknown table' => [fn () => docs()->whereVectorSimilarTo('nope.embedding', [1, 0])->get(), 'not a vector column'],
    'wrong dimensions' => [fn () => docs()->whereVectorSimilarTo('embedding', [1, 0, 0])->get(), 'has 2 dimensions, but the query vector has 3'],
    'ordering a union' => [fn () => docs()->union(docs())->orderByVectorDistance('embedding', [1, 0]), 'Order each part of a union'],
]);

it('uses quantized data until a vector changes', function (Closure $write, bool $stale) {
    quantizeDocs();
    $sql = fn () => docs()->whereVectorSimilarTo('embedding', [1, 0])->limit(5)->toSql();
    expect($sql())->toContain('vector_quantize_scan')
        ->and(docs()->whereVectorSimilarTo('embedding', [1, 0], 0.5)->limit(5)->pluck('title')->all())->toBe(['east', 'north-east']);

    $write();
    expect(str_contains($sql(), 'vector_full_scan'))->toBe($stale);

    quantizeDocs();
    expect($sql())->toContain('vector_quantize_scan');

    config(['lodestone.search' => 'full']);
    expect($sql())->toContain('vector_full_scan');
})->with([
    'insert' => [fn () => docs()->insert(['title' => 'new', 'embedding' => PackedVector::from([1, 0])]), true],
    'upsert' => [fn () => docs()->upsert([['id' => 1, 'title' => 'new', 'embedding' => PackedVector::from([1, 0])]], 'id'), true],
    'delete' => [fn () => docs()->where('id', 1)->delete(), true],
    'vector update' => [fn () => docs()->where('id', 1)->update(['embedding' => PackedVector::from([1, 0])]), true],
    'title update' => [fn () => docs()->where('id', 1)->update(['title' => 'renamed']), false],
]);

it('searches models with scopes and shortcuts', function () {
    SearchDocument::where('title', 'east')->delete(); // soft delete
    $north = SearchDocument::firstWhere('title', 'north');

    expect(SearchDocument::whereVectorSimilarTo('embedding', [1, 0], 0.1)->limit(1)->first()->title)->toBe('north-east')
        ->and(SearchDocument::similarTo([1, 0], limit: 2)->pluck('title')->all())->toBe(['north-east', 'north'])
        ->and(SearchDocument::similarTo([1, 0], minSimilarity: 0.5)->get()->pluck('title')->all())->toBe(['north-east'])
        ->and($north->nearest(2)->pluck('title')->all())->toBe(['north-east', 'west'])
        ->and($north->nearest(1)[0]->distance)->toEqualWithDelta(1 - 1 / sqrt(2), 1e-6)
        ->and(SearchDocument::firstWhere('title', 'none')->nearest())->toBeEmpty();
});
