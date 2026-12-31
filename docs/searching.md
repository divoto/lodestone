# Searching

These are Laravel's own methods, on models and on the query builder. Pass a text, or a vector as an array. Texts need `laravel/ai`, or a model that runs [inside PHP](offline.md).

```php
Document::query()
    ->where('metadata->lang', 'en')
    ->whereVectorSimilarTo('embedding', 'refund', minSimilarity: 0.5)
    ->limit(10)
    ->get();

DB::connection('vectors')->table('documents')
    ->select('content')
    ->selectVectorDistance('embedding', $vector, as: 'distance')
    ->whereVectorDistanceLessThan('embedding', $vector, 0.4)
    ->orderByVectorDistance('embedding', $vector)
    ->limit(10)
    ->get();
```

| Method | |
| --- | --- |
| `whereVectorSimilarTo($column, $vector, $minSimilarity = 0.6, $order = true)` | Only rows that are similar enough, nearest first |
| `whereVectorDistanceLessThan($column, $vector, $maxDistance)` | Only rows within a distance |
| `orderByVectorDistance($column, $vector)` | Nearest first |
| `selectVectorDistance($column, $vector, $as = null)` | Adds the distance as a column. By default it is called `embedding_distance`. |

Distance is cosine distance: 0 is the same, and similarity is 1 minus the distance. What counts as similar differs by model, so try a few values.

### When a search finds nothing

`whereVectorSimilarTo()` hides everything below a similarity of 0.6 unless you say otherwise. Many models score good matches lower than that. With `all-MiniLM-L6-v2`, "How do I get my money back?" and a section about refunds score about 0.5.

To see what your model gives, search without a limit on similarity and look at the distances:

```php
Document::similarTo('How do I get my money back?', limit: 5)->get()
    ->map(fn (Document $document) => [$document->source_key, 1 - $document->distance]);
```

Then pass a `minSimilarity` between the good matches and the bad ones.

## Models

```php
use Divoto\Lodestone\Casts\AsVector;
use Divoto\Lodestone\Concerns\HasVectorSearch;

class Document extends Model
{
    use HasVectorSearch;

    protected $connection = 'vectors';

    protected $casts = ['embedding' => AsVector::class, 'metadata' => 'array'];
}
```

> Use Lodestone's `AsVector`, not the one in Laravel. Laravel's stores text on SQLite, which cannot be searched. Lodestone's works on Postgres too.

`HasVectorSearch` adds two shortcuts:

```php
Document::similarTo('refund', limit: 5, minSimilarity: 0.5)->get(); // each result has a "distance"
$document->nearest(5);                                             // documents like this one
```

If the vector column is not called `embedding`, return its name from `vectorColumn()`.

## Fast searches

- **Set a limit, and avoid other filters where you can.** That is the fastest kind of search. Filters work, but take about twice as long.
- **Quantized searches read a smaller copy of the vectors.** They found at least 9.9 of the exact top 10 in the [benchmarks](../README.md#benchmarks). Set `search` to `full` for exact results every time.
- After a change in place, searches are exact and slower until you run `vector:quantize`.

## Long-running workers

Set `preload` to `true` for Octane and queue workers. The search data then stays in memory, and searches get 2 to 3 times faster on large indexes. Each worker uses about 1 byte per dimension per row: around 80 MB for 100,000 rows of 768 dimensions. Leave it off under PHP-FPM, where every request would load it again.

Workers notice a swap by themselves and move to the new file.

## Vector columns in your own migrations

`$table->vector()` works on vector connections, so migrations written for pgvector run as they are. Vector indexes in them are skipped, because SQLite does not use one.

```php
Schema::connection('vectors')->create('products', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->vector('embedding', 768);
});
```

- The database refuses vectors with the wrong number of dimensions.
- With the query builder, wrap vectors when writing: `PackedVector::from($vector)`. Models with the cast do it for you.

## Moving to Postgres

If you outgrow SQLite, use Postgres with pgvector. Your queries and the cast stay the same.
