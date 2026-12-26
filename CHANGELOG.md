# Changelog

## 0.9.0

First public version. Names and options may still change before 1.0.

- Laravel's vector search methods on SQLite, tested against pgvector.
- `vector()` columns, an `AsVector` cast and a `HasVectorSearch` trait.
- Sources for files, databases, CSV, JSON Lines, APIs and your own code, embedding only what changed.
- `vector:build` and `vector:swap` for updates without downtime, with rollback.
- `vector:install`, `vector:doctor`, `vector:ingest`, `vector:quantize` and `vector:status`.
- A chat for Blade pages that searches an index, in the page or behind a button.

Not tested yet: macOS, Windows, and `TransformersEmbedder` with a real model.
