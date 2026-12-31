# Problems and answers

Run `php artisan vector:doctor` first. It finds most problems and says how to fix them.

| Message or problem | What to do |
| --- | --- |
| `This PHP build cannot load SQLite extensions` | Use the PHP of your Linux distribution, Docker or Sail. Herd and Homebrew builds often block this. |
| `The sqlite-vector binary was not found` | Run `php artisan vector:install`, also on every deploy. |
| `... is not a vector connection` | Add the connection to `connections` in `config/lodestone.php`. |
| `The database has no _sqliteai_vector table and it could not be created` | A read-only connection points to a new, empty file. Fill it with `vector:build {index} --swap`. |
| `... is read-only. Use: php artisan vector:build` | `vector:ingest` and `vector:quantize` need a writable connection. Build and swap instead. |
| `... stores 768 dimensions, but ... makes 1536` | The model changed. Run `vector:build {index} --swap`, which starts over. |
| `... has 768 dimensions, but the query vector has 1536` | You search with another model than you indexed with. Check your `.env`. |
| `The live file is not the one this build started from` | Something wrote to the live file. Run `vector:build` again to include it. |
| `The live file is being written to, or is open in WAL mode` | Stop those processes, or give them a read-only connection, and swap again. |
| `Another build or swap ... is running` | Wait for it. The lock ends with the process, so it cannot get stuck. |
| `The source returned nothing` | Check the folder, disk or query in `source()`. The index was left as it was. |
| `Searching by text needs the laravel/ai package` | Install it, set `embedder.driver` to `transformers` to [work without it](offline.md), or pass a vector. |
| `PHP may not use FFI here` | Web PHP blocks FFI by default, even when the command line works. [Allow it](offline.md#allow-ffi-for-web-pages). |
| `The chat may not search [...]` | Add the index to `chat.indexes` in `config/lodestone.php`. |
| A search finds nothing | `whereVectorSimilarTo()` hides matches below 0.6. [Pass a lower `minSimilarity`](searching.md#when-a-search-finds-nothing). |
| Results are poor | Split long pages with a chunker. Some models, such as `nomic-embed-text`, want to be told whether a text is a question or a document: see [the chat](chat.md#models-that-treat-questions-differently). |
| Searches are slow | `vector:status` says whether the index is quantized. Use a limit, and few other filters. |

Still stuck? [Open an issue](https://github.com/divoto/lodestone/issues) with the output of `vector:doctor`.
