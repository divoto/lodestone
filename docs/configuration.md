# Configuration

Publish the file with `php artisan vendor:publish --tag=lodestone-config`. These are all the settings in `config/lodestone.php`.

| Setting | Default | Meaning |
| --- | --- | --- |
| `connections` | `['vectors']` | Database connections that get vector support. Others are left alone. |
| `engine` | `sqlite-vector` | The only engine so far. `.env`: `LODESTONE_ENGINE` |
| `extension_path` | `null` | Path to the binary. `null` means the one that `vector:install` writes. `.env`: `LODESTONE_EXTENSION_PATH` |
| `binary_dir` | `storage/lodestone` | Where `vector:install` puts the binary, in a folder for each version |
| `defaults.type` | `FLOAT32` | How vectors are stored. Nothing else is supported yet. |
| `defaults.distance` | `COSINE` | Keep this. Laravel's vector queries mean cosine distance, and refuse other columns. |
| `embedder.driver` | `laravel-ai` | `laravel-ai` asks a provider. `transformers` runs the model [inside PHP](offline.md). `.env`: `LODESTONE_EMBEDDER_DRIVER` |
| `embedder.provider` | `null` | Only for `laravel-ai`: the provider, such as `ollama` or `openai`. `.env`: `LODESTONE_EMBEDDER_PROVIDER` |
| `embedder.model` | `null` | The embedding model. `.env`: `LODESTONE_EMBEDDER_MODEL` |
| `embedder.dimensions` | `null` | For models that can make vectors of several sizes. `null` means the model's own size. With the `transformers` driver, give the size the model has. |
| `search` | `quantized` | `quantized` is fast and falls back to exact where it cannot be used. `full` is always exact. |
| `quantize.qtype` | `INT8` | The [type](https://github.com/sqliteai/sqlite-vector) of the fast copy. `INT8` is the one Lodestone is measured with. |
| `quantize.max_memory` | `30MB` | Memory used while making that copy |
| `preload` | `false` | Keep the fast copy in memory. See [long-running workers](searching.md#long-running-workers). |
| `mmap_size` | `2147418112` | Bytes of the file that SQLite may map into memory. It uses address space, not RAM. `0` leaves SQLite's own default. |
| `indexes` | `[]` | Your [indexes](indexes.md) by name: `'help' => HelpCentre::class` |
| `chat.indexes` | `[]` | Names of the indexes that the [chat](chat.md) may search. Empty means the chat is off. |
| `chat.middleware` | `['web', 'throttle:30,1']` | For the address that answers questions. Add `auth` for signed-in users only. |
| `chat.path` | `lodestone-chat` | Where the chat's addresses begin |
| `chat.results` | `3` | How many pieces an answer shows |
| `chat.min_similarity` | `null` | From 0 to 1. Hides weaker matches. |

When `embedder.provider` and `embedder.model` are `null`, the defaults of `laravel/ai` are used, or `Xenova/all-MiniLM-L6-v2` with the `transformers` driver. Indexing and searching must use the same model.

After changing `chat.path`, `chat.middleware` or `chat.indexes` in production, run `php artisan config:cache` and `php artisan route:cache` again.
