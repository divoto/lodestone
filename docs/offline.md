# Completely offline

Lodestone can run the embedding model inside PHP. You need no Ollama and no `laravel/ai`, and no question or text leaves the machine. You need internet once, to download the package and the model.

## Requirements

- The `ffi` extension, which lets PHP call system libraries. Web pages also need [permission to use it](#allow-ffi-for-web-pages).
- About 90 MB for the package, plus the model. `nomic-embed-text-v1.5` is about 140 MB.

Tested on Linux x86-64 only.

## Set it up

**1. Install the package.** Its plugin downloads the native libraries for your platform.

```bash
composer config allow-plugins.codewithkyrian/platform-package-installer true
composer require codewithkyrian/transformers
```

**2. Choose the model** in `.env`:

```ini
LODESTONE_EMBEDDER_DRIVER=transformers
LODESTONE_EMBEDDER_MODEL=nomic-ai/nomic-embed-text-v1.5
```

Without a model you get `Xenova/all-MiniLM-L6-v2`, which is smaller and needs no [prefixes](#models-that-want-a-prefix). If you published `config/lodestone.php` before this setting existed, add it there:

```php
'embedder' => [
    'driver' => env('LODESTONE_EMBEDDER_DRIVER', 'laravel-ai'),
    // ...
],
```

**3. Build the index.** The first run downloads the model to `storage/lodestone/models`.

```bash
php artisan vector:build help --swap
```

Always rebuild after changing the model. Vectors from different models cannot be compared.

## Allow FFI for web pages

PHP allows FFI on the command line, but blocks it for web pages by default. Set this in the `php.ini` of PHP-FPM or your web server, and restart it:

```ini
ffi.enable=true
```

This lets all PHP code on that server call system libraries, so check that this is acceptable to you.

`vector:doctor` runs on the command line and cannot see this setting. Try a search in the browser too.

## Models that want a prefix

Some models want to be told what is a document and what is a question. For `nomic-embed-text` that is `search_document: ` and `search_query: `. Add the first in an embedder of your own:

```php
namespace App\VectorIndexes;

use Divoto\Lodestone\Ingest\Contracts\Embedder;

final readonly class NomicDocumentEmbedder implements Embedder
{
    public function __construct(private Embedder $embedder) {}

    public function embed(array $texts): array
    {
        return $this->embedder->embed(array_map(fn (string $text) => "search_document: {$text}", $texts));
    }

    public function model(): string
    {
        return $this->embedder->model().' (search_document)'; // a new name embeds everything again
    }

    public function dimensions(): int
    {
        return $this->embedder->dimensions();
    }
}
```

And use both in your index:

```php
public function embedder(): Embedder
{
    return new NomicDocumentEmbedder(parent::embedder());
}

public function embedQuestion(string $question): array
{
    return parent::embedder()->embed(["search_query: {$question}"])[0];
}
```

The chat uses `embedQuestion()`. Searching by text in your own queries does not, so pass the vector there:

```php
$vector = (new HelpCentre)->embedQuestion('How do I get my money back?');

Document::similarTo($vector, limit: 3)->get();
```

## A server without internet

Build on a machine with the same platform, for example Linux x86-64. Then copy:

- `vendor`, with the native libraries in it
- `storage/lodestone`, with the sqlite-vector binary and the `models` folder
- the database file of the index, such as `database/vectors.sqlite`. Never copy it [over a live one](installation.md#deploying).

Allow FFI for web pages, run `php artisan vector:doctor`, and ask a question in the browser.

## Good to know

- **Building is slower than with Ollama on a graphics card,** because it runs on the processor.
- **`--concurrency=4` can build about twice as fast,** if there is memory for it. With `nomic-embed-text-v1.5` each process needed 1 to 2 GB, and together they keep the processor busy.
- **Under PHP-FPM each question loads the model again.** Workers that keep running, such as Octane, load it once.
- **Set `embedder.dimensions`** to save parallel builds from loading the model once more just to find its size: 768 for `nomic-embed-text-v1.5`, 384 for `all-MiniLM-L6-v2`.
- **Set `minSimilarity` when you use `whereVectorSimilarTo()`.** Its default of 0.6 hides good matches of small models such as `all-MiniLM-L6-v2`. Try 0.35 first. [More](searching.md#when-a-search-finds-nothing)
- **Check `chat.min_similarity` again** after changing the model.
- **"Search is not available" in the chat** usually means that FFI is blocked, or that the model or the index file is missing. The log has the reason.
