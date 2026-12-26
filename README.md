# Lodestone

Laravel's vector search on SQLite. No Postgres, no vector database, just a file.

Laravel 13 can search by meaning with `whereVectorSimilarTo()`, but only on databases such as Postgres. Lodestone makes the same methods work on SQLite, and adds what you need around them: reading your data, embedding it, and putting a new index live without downtime.

```php
Document::query()
    ->whereVectorSimilarTo('embedding', 'How do I get my money back?')
    ->limit(5)
    ->get();
```

- **Fast:** about 7 ms for the 10 nearest of 100,000 rows. See the [benchmarks](#benchmarks).
- **Matches pgvector:** the test suite runs the same queries on both. Exact search gives the same results, and the faster default finds at least 9 of the same top 10.
- **Any source:** files, databases, CSV, JSON, web APIs or your own code. Only new and changed text is embedded.
- **Runs offline** with Ollama, or inside PHP with no server at all.

## Is it for you?

It fits data that is read often and changed now and then: help pages, products, documentation, support answers.

- **One server.** The index is a file on local disk. Each web server needs its own copy, and network drives are not supported.
- **Mostly reading.** Any number of processes can search at once, but SQLite allows one writer at a time.
- **Up to about 500,000 rows** stays comfortable. Every search looks at every vector, so time grows with size.

If you need more than that, use Postgres with pgvector. Your queries stay the same.

## Requirements

- PHP 8.4 or newer, with `pdo_sqlite` and permission to load SQLite extensions
- Laravel 13
- Linux on x86-64 or ARM

Tested on Linux only. macOS and Windows binaries exist and `vector:install` fetches them, but they are untested. Herd and Homebrew builds of PHP often block SQLite extensions, so use Docker or Sail there.

## Quick start

This makes a folder of Markdown files searchable, using a local [Ollama](https://ollama.com).

**1. Install**

```bash
composer require divoto/lodestone laravel/ai
php artisan vendor:publish --tag=lodestone-config
php artisan vector:install
ollama pull nomic-embed-text
```

`vector:install` downloads the sqlite-vector binary for your platform into `storage/lodestone` and checks it against a known checksum. Keep that folder out of git, and run the command on every deploy.

**2. Add a connection** to `config/database.php`. It is read-only, because new versions of the index are swapped in as a whole.

```php
'vectors' => [
    'driver' => 'sqlite',
    'database' => database_path('vectors.sqlite'),
    'prefix' => '',
    'options' => [Pdo\Sqlite::ATTR_OPEN_FLAGS => Pdo\Sqlite::OPEN_READONLY],
],
```

**3. Choose the embedding model** in `.env`. Indexing and searching must use the same one.

```ini
LODESTONE_EMBEDDER_PROVIDER=ollama
LODESTONE_EMBEDDER_MODEL=nomic-embed-text
```

**4. Describe the index**

```php
namespace App\VectorIndexes;

use Divoto\Lodestone\Index\VectorIndex;
use Divoto\Lodestone\Ingest\Chunkers\MarkdownChunker;
use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Sources\FilesystemSource;

class HelpCentre extends VectorIndex
{
    public function source(): Source
    {
        return FilesystemSource::make('help', '**/*.md'); // a folder on your default disk
    }

    public function chunker(): Chunker
    {
        return new MarkdownChunker; // one piece per section
    }
}
```

List it in `config/lodestone.php`:

```php
'indexes' => ['help' => App\VectorIndexes\HelpCentre::class],
```

**5. Add a model**

```php
namespace App\Models;

use Divoto\Lodestone\Casts\AsVector;
use Divoto\Lodestone\Concerns\HasVectorSearch;
use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    use HasVectorSearch;

    protected $connection = 'vectors';

    protected $casts = ['embedding' => AsVector::class, 'metadata' => 'array'];
}
```

> Use Lodestone's `AsVector`, not the one in Laravel. Laravel's stores text on SQLite, which cannot be searched. Lodestone's works on Postgres too.

**6. Build and search**

```bash
php artisan vector:build help --swap
```

```php
$answers = Document::similarTo('How do I get my money back?', limit: 3)->get();
```

If something does not work, `php artisan vector:doctor` checks every part of the setup and says how to fix what is wrong:

```
PASS PHP 8.4 or newer: 8.4.28
PASS pdo_sqlite enabled: SQLite 3.45.1
PASS Extension loading allowed: yes
FAIL sqlite-vector binary present: The sqlite-vector binary was not found at storage/lodestone/1.2.0/vector.so.
     Fix: Run: php artisan vector:install (or correct LODESTONE_EXTENSION_PATH).
```

## Searching

These are Laravel's own methods, on models and on the query builder. Pass a text, or a vector as an array. Texts need `laravel/ai`.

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

`HasVectorSearch` adds two shortcuts:

```php
Document::similarTo('refund', limit: 5)->get(); // each result has a "distance"
$document->nearest(5);                          // documents like this one
```

Good to know:

- **Set a limit, and avoid other filters where you can.** That is the fastest kind of search. Filters work, but take about twice as long.
- **Distance is cosine distance:** 0 is the same, and similarity is 1 minus the distance. What counts as similar differs by model, so try a few values for `minSimilarity`.

## Filling an index

### Sources

| Source | Reads |
| --- | --- |
| `FilesystemSource` | Text, Markdown, HTML and PDF files on a Laravel disk. PDF needs `smalot/pdfparser`. |
| `EloquentSource` | Your models |
| `DatabaseSource` | A query on any Laravel connection |
| `CsvSource`, `JsonLinesSource` | A file, by path or on a disk |
| `HttpSource` | A JSON API, page by page |
| `CallbackSource` | Anything, from a function that returns or yields records |
| `MultiSource` | Several of these together |

```php
return new MultiSource([
    'docs' => FilesystemSource::make('help', '**/*.{md,pdf}'),
    'posts' => EloquentSource::make(Post::class, fn (Post $post) => new Record((string) $post->id, $post->body, ['lang' => $post->lang])),
    'faq' => CsvSource::make('faq.csv', key: 'id', content: ['question', 'answer'], metadata: ['lang']),
    'api' => HttpSource::make('https://example.com/api/articles', key: 'id', content: 'body')->paginate('links.next'),
]);
```

Every record has a key that stays the same between runs. That is how Lodestone knows what is new, changed or gone. Metadata is what you want to filter on later.

### Splitting long texts

Return one of these from `chunker()`: `NoChunker` (the default), `MarkdownChunker(maxSize: 1200)` or `FixedSizeChunker(size: 800, overlap: 100)`. Sizes are in characters.

### Embedding

By default the index uses the model from your `.env`, through [laravel/ai](https://laravel.com/docs/ai-sdk). Return something else from `embedder()` to change that:

- `LaravelAiEmbedder::make('openai', 'text-embedding-3-small')`: any provider that laravel/ai supports.
- `TransformersEmbedder::make()`: runs the model inside PHP. Needs `codewithkyrian/transformers`.
- `PrecomputedEmbedder::make('my-model', 768)`: your records bring their own vectors.
- `CallbackEmbedder::make($function, 'my-model', 768)`: your own code.

Searching by text always uses the model from your `.env`. With the last three, pass a vector to your searches instead.

### Into your own model

By default records go into a `documents` table that Lodestone creates. Set `$table` in the index to change its name. To use a model of your own:

```php
class ArticleIndex extends VectorIndex
{
    public string $table = 'articles';

    public function source(): Source
    {
        return JsonLinesSource::make('articles.jsonl', key: 'id', content: 'body');
    }

    public function sink(): Sink
    {
        return EloquentModel::make(Article::class, fn (Record $record) => ['body' => $record->content]);
    }

    public function createTable(Builder $schema): void
    {
        $schema->create($this->table, function (Blueprint $table) {
            $table->id();
            $table->string('source_key')->unique();
            $table->string('content_hash', 64)->index();
            $table->json('metadata')->nullable();
            $table->text('body');
            $table->vector('embedding', 768);
            $table->timestamps();
        });
    }
}
```

`source_key`, `content_hash`, `metadata` and `embedding` are required. The rest is yours.

## Updating an index

### Build and swap

`vector:build` works on a copy of the live file, embeds what changed, removes what is gone, checks the result and makes it fast to search. `--swap` then puts it live in one step. Searches keep running, and long-running workers move to the new file by themselves.

```bash
php artisan vector:build help --swap      # run it from the scheduler, or on deploy
php artisan vector:swap help --rollback   # back to the previous file
```

- A build that fails can be run again and continues where it stopped. The live file is not touched.
- If the live file changed while you were building, the swap refuses, so nothing is lost.
- If each deploy gets a new folder, keep the database file in a shared one.
- To build on another machine, use `--output=vectors.sqlite`. Upload the file as `database/vectors.build.sqlite` and run `vector:swap help`. Add `--force` if that machine did not have a copy of the live file.

### Update in place

With a normal, writable connection you can also update the live file directly, for example during development. Create an empty `database/vectors.sqlite` first.

```bash
php artisan vector:ingest help --prune
php artisan vector:quantize help
```

Searches are always correct, but slower after a change until you run `vector:quantize`.

`vector:ingest --dry-run` shows what would be embedded, and about how many tokens, without doing it. Use it before a paid run.

## A chat for your website

A ready-made chat that searches one of your indexes and shows the closest pieces. It does not write answers of its own, so it needs no chat model and cannot make things up. Plain CSS and JavaScript, with nothing to build.

It is off until you list the indexes it may search in `config/lodestone.php`:

```php
'chat' => [
    'indexes' => ['help'],
    'middleware' => ['web', 'throttle:30,1'], // add 'auth' for signed-in users only
],
```

> Whoever gets past that middleware can read everything in those indexes, not only on the pages where you show the chat.

Then put it in any Blade file:

```blade
{{-- In the page, where you want it --}}
<x-lodestone::chat index="help" />

{{-- A round + button at the bottom right that opens the chat --}}
<x-lodestone::chat index="help" floating />

{{-- The same, as a directive --}}
@lodestoneChat('help', floating: true)
```

| Option | |
| --- | --- |
| `floating` | A button in a corner instead of the chat itself |
| `position` | Of the button: `bottom-right` (default) or `bottom-left` |
| `title`, `welcome`, `placeholder` | Your own words |
| `:examples="['How do I pay?']"` | Questions to start with |
| `<x-slot:icon>` | Your own icon in the button |
| The content of the tag | Your own welcome, as HTML |

### Styling

Set any of these variables on the chat, or on anything above it such as `:root`:

```css
.my-chat {
    --lodestone-chat-accent: #0f766e;
    --lodestone-chat-radius: 4px;
    --lodestone-chat-height: 40rem;
}
```

```blade
<x-lodestone::chat index="help" class="my-chat" />
```

There are also `-on-accent`, `-background`, `-surface`, `-text`, `-muted`, `-border` and `-font`, and for the button `-width`, `-offset` and `-z-index`. The colours follow the `color-scheme` of your page, so dark mode works if you set that. Every part has a class of its own, such as `.lodestone-chat__header`. To change the HTML too, run `php artisan vendor:publish --tag=lodestone-views`.

### What it finds and shows

These methods of your index are yours to change:

```php
// Only what this visitor may read.
public function narrow(Builder $query): void
{
    $query->where('metadata->lang', app()->getLocale());
}

// The title, the text (Markdown) and a link. By default they come from the metadata: headings or title, and url.
public function chatResult(object $row): ChatResult
{
    return new ChatResult($row->title, $row->body, route('articles.show', $row->id));
}

// Some models want to be told that a text is a question.
public function embedQuestion(string $question): array
{
    return $this->embedder()->embed(["search_query: {$question}"])[0];
}
```

`results` sets how many pieces are shown. Set `min_similarity` to hide weak matches; without it the closest pieces are shown even when none of them answers the question.

## Commands

| Command | What it does |
| --- | --- |
| `vector:install` | Download and check the sqlite-vector binary |
| `vector:doctor` | Check the setup and say how to fix problems |
| `vector:build {index}` | Build a new file: `--swap`, `--fresh`, `--output=`, `--batch=`, `--concurrency=` |
| `vector:swap {index}` | Put a build live: `--rollback`, `--force` |
| `vector:ingest {index}` | Update a writable index: `--prune`, `--queue`, `--dry-run`, `--limit=`, `--batch=`, `--concurrency=` |
| `vector:quantize {index}` | Make searches fast again after an update in place |
| `vector:status` | Size, model and state of every index: `--json` |

Add `-v` to `vector:build` or `vector:ingest` to see progress.

## Vector columns in your own migrations

`$table->vector()` works on vector connections, so migrations written for pgvector run as they are:

```php
Schema::connection('vectors')->create('products', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->vector('embedding', 768);
});
```

- The database refuses vectors with the wrong number of dimensions.
- With the query builder, wrap vectors when writing: `PackedVector::from($vector)`. Models with the cast do it for you.
- List each connection that needs vectors under `connections` in `config/lodestone.php`. Others are left alone.

> **Never copy a file over a live index** with `cp` or an upload. Searches that are running can crash. Use `vector:swap`, or upload under another name and rename it.

## Octane and queue workers

Set `preload` to `true` in `config/lodestone.php` to keep the search data in memory. Searches get 2 to 3 times faster on large indexes. Each worker uses about 1 byte per dimension per row: around 80 MB for 100,000 rows of 768 dimensions. Leave it off under PHP-FPM, where every request would load it again.

## Benchmarks

The 10 nearest rows, through Laravel and including loading them. 768 dimensions, the median of 30 searches, in milliseconds.

| Rows | File | Exact | Quantized (default) | Preloaded | Quantized, with a filter |
| --- | --- | --- | --- | --- | --- |
| 10,000 | 49 MB | 3.6 | 0.5 | 0.4 | 1.2 |
| 100,000 | 488 MB | 33.7 | 6.9 | 2.9 | 13.5 |
| 500,000 | 2.4 GB | 168.5 | 39.9 | 12.6 | 69.3 |

- Quantized search found at least 9.9 of the exact top 10 on average.
- With a new connection for every search, as under PHP-FPM, 100,000 rows took 11.9 ms.
- Measured on an AMD Ryzen AI Max+ 395, PHP 8.4, with the file already in the disk cache. A small server will be slower. The first search after a restart has to read the file from disk.
- The vectors are random. Embedding your query text comes on top.

Run them on your own machine from a clone of this repository: `php benchmarks/run.php 10000 100000`.

For exact results every time, set `search` to `full` in `config/lodestone.php`.

## Testing

```bash
composer test
```

Set `LODESTONE_EXTENSION_PATH` to a sqlite-vector binary, and `LODESTONE_PGVECTOR_URL` to a Postgres with pgvector, to run everything. Tests that need them are skipped otherwise.

## Credits

The search engine is [sqlite-vector](https://github.com/sqliteai/sqlite-vector) by [SQLite Cloud](https://sqlitecloud.io). Lodestone downloads its official binary, which has its own [licence](https://github.com/sqliteai/sqlite-vector/blob/main/LICENSE.md) (Apache 2.0). Lodestone is not made or endorsed by SQLite Cloud.

## Licence

Lodestone is open source under the [MIT licence](LICENSE).
