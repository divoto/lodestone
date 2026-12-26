# Filling an index

An index is a class that says where the texts come from, how they are split, which model embeds them and where they are stored. List it in `config/lodestone.php`:

```php
'indexes' => ['help' => App\VectorIndexes\HelpCentre::class],
```

```php
class HelpCentre extends VectorIndex
{
    public string $connection = 'vectors'; // the default
    public string $table = 'documents';    // the default

    public function source(): Source
    {
        return FilesystemSource::make('help', '**/*.md');
    }
}
```

Only `source()` is required. This is everything you can change:

| Method or property | Default | |
| --- | --- | --- |
| `$connection` | `vectors` | The database connection |
| `$table` | `documents` | The table. Several indexes can share a file if their tables differ. |
| `source()` | | [Where the texts come from](#sources) |
| `chunker()` | `NoChunker` | [How long texts are split](#splitting-long-texts) |
| `embedder()` | The model in your `.env` | [What makes the vectors](#embedding) |
| `sink()` | A table that Lodestone creates | [Where they are stored](#your-own-model) |
| `createTable()` | Nothing | Creates the table for your own model |
| `narrow()`, `chatResult()`, `embedQuestion()` | | Only for [the chat](chat.md#what-it-finds-and-shows) |

## Records

Every source gives records:

```php
new Record(
    key: 'posts:42',              // stays the same between runs
    content: $post->body,         // what is embedded
    metadata: ['lang' => 'en'],   // anything to filter on or show later
    embedding: null,              // set it to skip the embedder
)
```

The key is how Lodestone knows what is new, changed or gone. Only new and changed texts are embedded, and the same text is never embedded twice. A key may not end in `#` and a number, because that is how split pieces are named.

## Sources

### FilesystemSource

Text, Markdown, HTML and PDF files on a Laravel disk. PDF needs `composer require smalot/pdfparser`.

```php
FilesystemSource::make('help', '**/*.{md,pdf}', disk: 's3', prefix: 'help:')
    ->map(fn (Record $record) => str_starts_with($record->key, 'draft/') ? null : $record);
```

| Option | Default | |
| --- | --- | --- |
| `folder` | The whole disk | A folder on the disk |
| `glob` | `**/*.{md,txt,html,htm,pdf}` | `*` stays in a folder, `**` crosses folders, `{a,b}` is a choice |
| `disk` | Your default disk | |
| `prefix` | None | Put before each key |
| `->map()` | | Change a record, or return `null` to leave the file out |

The key is the path inside the folder. It is also in the metadata as `path`.

### EloquentSource

Your models, read in pages.

```php
EloquentSource::make(
    Post::where('published', true),   // or Post::class
    fn (Post $post) => new Record("posts:{$post->id}", $post->body, ['lang' => $post->lang]),
    pageSize: 500,
);
```

Return `null` to leave a model out.

### Rows: DatabaseSource, CsvSource, JsonLinesSource, HttpSource

These four read rows, and you say which fields to use:

```php
DatabaseSource::make('mysql', 'select id, title, body from posts where lang = ?', key: 'id', content: ['title', 'body'], bindings: ['en']);
CsvSource::make('faq.csv', key: 'id', content: ['question', 'answer'], metadata: ['lang'], delimiter: ';');
JsonLinesSource::make('articles.jsonl', key: 'id', content: 'text.body');
HttpSource::make('https://example.com/api/articles', key: 'id', content: 'body');
```

| Option | For | |
| --- | --- | --- |
| `key` | All | The field with a stable id |
| `content` | All | One field or several, joined with line breaks |
| `metadata` | All | Fields to keep |
| `embedding` | All | A field with a ready-made vector, as an array or JSON |
| `prefix` | All | Put before each key |
| `->map()` | All | Turn a row into a record yourself, or return `null` to leave it out. Then `key` and `content` are not needed. |
| `bindings` | `DatabaseSource` | Values for the `?` in the query |
| `disk` | `CsvSource`, `JsonLinesSource` | A Laravel disk. Without it, the path is tried on this machine first. |
| `delimiter` | `CsvSource` | A comma by default |

Use dots to reach into nested fields. The first row of a CSV file must name the columns.

`HttpSource` has three more:

```php
HttpSource::make('https://example.com/api/articles', key: 'id', content: 'body')
    ->items('result.articles')                // where the list is. Default: "data", else the whole response
    ->paginate('links.next')                  // where the address of the next page is
    ->request(fn ($http) => $http->withToken($token)->timeout(60));
```

If the API gives a cursor instead of an address, name its parameter: `->paginate('meta.next_cursor', 'cursor')`. Lodestone does not follow a next page to another server, because your token would go with it.

### CallbackSource

Anything else:

```php
CallbackSource::make(function () {
    foreach (Http::get('https://example.com/feed')->json() as $item) {
        yield new Record($item['id'], $item['text']);
    }
});
```

### MultiSource

Several sources in one index. Their names keep the keys apart: `faq:1`, `posts:1`.

```php
new MultiSource(['faq' => $faq, 'posts' => $posts]);
```

## Splitting long texts

A search finds whole pieces, so a long page is better split.

| Chunker | |
| --- | --- |
| `new NoChunker` | Every record is one piece. The default. |
| `new MarkdownChunker(maxSize: 1200)` | One piece for each section. The headings above it are kept in the metadata as `headings`. Longer sections are cut between paragraphs. |
| `new FixedSizeChunker(size: 800, overlap: 100)` | Pieces of about the same length, each repeating the end of the one before |

Sizes are in characters.

## Embedding

| Embedder | |
| --- | --- |
| `LaravelAiEmbedder::make('openai', 'text-embedding-3-small', dimensions: null, timeout: 60)` | Any provider that [laravel/ai](https://laravel.com/docs/ai-sdk) supports, including a local Ollama. The default, with the model in your `.env`. |
| `TransformersEmbedder::make('Xenova/all-MiniLM-L6-v2', dimensions: null, cacheDirectory: null)` | Runs the model inside PHP. Needs `codewithkyrian/transformers`. The model is downloaded on first use. |
| `PrecomputedEmbedder::make('my-model', 768)` | Your records bring their own vectors |
| `CallbackEmbedder::make(fn (array $texts) => $vectors, 'my-model', 768)` | Your own code |

> `TransformersEmbedder` is experimental. Its tests use a stand-in for the package it needs.

Searching by text uses the model in your `.env`. If the index uses another one, pass a vector to your searches instead.

Changing the model embeds everything again on the next build.

## Your own model

By default records go into a table that Lodestone creates, with `source_key`, `content`, `metadata`, `content_hash` and `embedding`. To use a model of your own:

```php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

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

| Option of `EloquentModel::make()` | Default | |
| --- | --- | --- |
| `model` | | Your model. It needs the [`AsVector` cast](searching.md#models). |
| `attributes` | Fills `content` | A function from a record to your columns |
| `vectorColumn` | `embedding` | |
| `metadataColumn` | `metadata` | `null` if the table has none. Then changes in only the metadata go unnoticed. |

`source_key` and `content_hash` are required. Models are saved in the normal way, so casts and events work.

`createTable()` is for `vector:build`, which starts with a new file. If you only update in place, a migration does the same.

## Your own parts

Sources, chunkers, embedders and sinks are small interfaces in `Divoto\Lodestone\Ingest\Contracts`. For example:

```php
class SentenceChunker implements Chunker
{
    public function chunk(Record $record): iterable
    {
        foreach (explode('. ', $record->content) as $number => $sentence) {
            yield $record->chunk($number, $sentence, ['sentence' => $number]);
        }
    }
}
```

## Without an index class

The same pipeline can run from your own code, on a writable connection:

```php
$result = Lodestone::ingest(EloquentSource::make(Post::class, $toRecord))
    ->chunk(new MarkdownChunker)
    ->embedUsing(LaravelAiEmbedder::make('ollama', 'nomic-embed-text'))
    ->into(Article::class)      // or a sink such as DocumentsTable::make('posts', 'vectors')
    ->batch(64)                 // texts in one request
    ->concurrency(4)            // requests at the same time
    ->prune()                   // delete what the source no longer has
    ->run();

$result->added; // also updated, skipped, pruned, failed, queued, embedded, estimatedTokens and error
```

There are also `->limit(100)`, `->queue()` and `->dryRun()`. Pruning cannot be combined with a limit.

## Events

All in `Divoto\Lodestone\Ingest\Events`:

| Event | Holds |
| --- | --- |
| `IngestStarted` | `model`, `dryRun` |
| `BatchEmbedded` | `texts`, `result` |
| `IngestFinished` | `result`, `dryRun` |
