# Lodestone

Laravel's vector search on SQLite. No Postgres, no vector database, just a file.

Laravel 13 can search by meaning with `whereVectorSimilarTo()`, but only on databases such as Postgres. Lodestone makes the same methods work on SQLite, and adds what you need around them: reading your data, embedding it, and putting a new index live without downtime.

```php
Document::query()
    ->whereVectorSimilarTo('embedding', 'How do I get my money back?', minSimilarity: 0.35)
    ->limit(5)
    ->get();
```

Without `minSimilarity`, Laravel hides everything below 0.6. That is too strict for many models, so [try a few values](docs/searching.md#when-a-search-finds-nothing).

- **Fast:** about 7 ms for the 10 nearest of 100,000 rows. See the [benchmarks](#benchmarks).
- **Matches pgvector:** the test suite runs the same queries on both. Exact search gives the same results, and the faster default finds at least 9 of the same top 10.
- **Any source:** files, databases, CSV, JSON, web APIs or your own code. Only new and changed text is embedded.
- **Runs offline** with Ollama, or [inside PHP](docs/offline.md) with no other server at all.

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

## What else it does

**Keep it up to date without downtime.** A build works on a copy, embeds only what changed and is checked before it goes live. [More](docs/updating.md)

```bash
php artisan vector:build help --swap
php artisan vector:swap help --rollback
```

**Fill it from anywhere.** Files, models, SQL, CSV, JSON, web APIs or your own code. [More](docs/indexes.md)

```php
return new MultiSource([
    'docs' => FilesystemSource::make('help', '**/*.{md,pdf}'),
    'faq' => CsvSource::make('faq.csv', key: 'id', content: ['question', 'answer']),
    'posts' => EloquentSource::make(Post::class, fn (Post $post) => new Record((string) $post->id, $post->body)),
]);
```

**Run completely offline, without Ollama.** The model runs inside PHP, and no question or text leaves the machine. [More](docs/offline.md)

```ini
LODESTONE_EMBEDDER_DRIVER=transformers
```

**Put a chat on your site.** It shows the closest pieces of an index, in the page or behind a button. It is off until you list an index for it. [More](docs/chat.md)

```blade
<x-lodestone::chat index="help" floating />
```

## Documentation

- [Installation](docs/installation.md)
- [Configuration](docs/configuration.md)
- [Filling an index](docs/indexes.md)
- [Searching](docs/searching.md)
- [Keeping an index up to date](docs/updating.md)
- [The chat](docs/chat.md)
- [Completely offline](docs/offline.md)
- [Commands](docs/commands.md)
- [Problems and answers](docs/troubleshooting.md)

## Before version 1.0

Lodestone is new. Names and options may still change in a 0.x version, and the [changelog](CHANGELOG.md) will say so. The [upgrade advice of Composer](https://getcomposer.org/doc/articles/versions.md#caret-version-range-) applies: `^0.9` never installs 0.10. Tell us what is missing or unclear in the [issues](https://github.com/divoto/lodestone/issues).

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

## Testing

```bash
composer test
```

Set `LODESTONE_EXTENSION_PATH` to a sqlite-vector binary, and `LODESTONE_PGVECTOR_URL` to a Postgres with pgvector, to run everything. Tests that need them are skipped otherwise.

## Support Lodestone

Lodestone is free and open source. If it is useful to you, you can [buy me a coffee](https://buymeacoffee.com/divoton).

## Credits

The search engine is [sqlite-vector](https://github.com/sqliteai/sqlite-vector) by [SQLite Cloud](https://sqlitecloud.io). Lodestone downloads its official binary, which has its own [licence](https://github.com/sqliteai/sqlite-vector/blob/main/LICENSE.md) (Apache 2.0). Lodestone is not made or endorsed by SQLite Cloud.

## Licence

Lodestone is open source under the [MIT licence](LICENSE).
