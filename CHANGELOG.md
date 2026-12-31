# Changelog

## 0.9.1

Nothing breaks: `composer update` is enough. If you published `config/lodestone.php`, add `embedder.driver` to it to use the new setting.

- Embedding inside PHP is now a setting: `LODESTONE_EMBEDDER_DRIVER=transformers`. It needs no service provider code and no `laravel/ai`, also for searching by text. See [Completely offline](docs/offline.md).
- Fixed a crash (segmentation fault) of parallel builds with `TransformersEmbedder` when `dimensions` was not set.
- A model that runs inside PHP is loaded once in each process, not once for each embedder. Octane and queue workers keep it in memory.
- `vector:doctor` checks the package and FFI when a model runs inside PHP, and warns that web PHP has its own FFI setting. When FFI is blocked, the error now says so.
- `TransformersEmbedder` has now been used with real models, on Linux x86-64. macOS and Windows are still untested.

## 0.9.0

First public version. Names and options may still change before 1.0.

- Laravel's vector search methods on SQLite, tested against pgvector.
- `vector()` columns, an `AsVector` cast and a `HasVectorSearch` trait.
- Sources for files, databases, CSV, JSON Lines, APIs and your own code, embedding only what changed.
- `vector:build` and `vector:swap` for updates without downtime, with rollback.
- `vector:install`, `vector:doctor`, `vector:ingest`, `vector:quantize` and `vector:status`.
- A chat for Blade pages that searches an index, in the page or behind a button.

Not tested yet: macOS, Windows, and `TransformersEmbedder` with a real model.
