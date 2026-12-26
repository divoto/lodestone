# Keeping an index up to date

## Build and swap

```bash
php artisan vector:build help --swap
```

This works on a copy of the live file. It embeds what changed, removes what is gone, makes the fast copy and checks the result. Then it puts the new file live in one step. Searches keep running all the time.

Run it from the scheduler or on deploy:

```php
Schedule::command('vector:build help --swap')->hourly()->withoutOverlapping();
```

To look at a build first, leave `--swap` out:

```bash
php artisan vector:build help
php artisan vector:status
php artisan vector:swap help
```

Good to know:

- **A build that fails can be run again** and continues where it stopped. The live file is not touched.
- **If the live file changed while you were building, the swap refuses,** so nothing is lost. Build again, or use `--force` to replace it anyway.
- **Only one build or swap of a file runs at a time.**
- **An empty source does not empty the index.** The build stops instead.
- In WAL mode a build may wait up to a second before it starts. The swap needs other processes with the file open to use a read-only connection or to stop.

## Rolling back

The file that was replaced is kept beside the live one:

```bash
php artisan vector:swap help --rollback
```

Doing it twice brings you back to the new one.

## Building on another machine

```bash
php artisan vector:build help --output=vectors.sqlite
```

Upload the file as `database/vectors.build.sqlite` and run `php artisan vector:swap help`. Add `--force` if that machine did not start from a copy of the live file.

## Update in place

With a normal, writable connection you can also update the live file, for example during development. Create an empty `database/vectors.sqlite` first.

```bash
php artisan vector:ingest help --prune
php artisan vector:quantize help
```

Searches are always correct, but slower after a change until you run `vector:quantize`. `--prune` deletes what the source no longer has.

## Before a paid run

```bash
php artisan vector:ingest help --dry-run
```

This shows what would be embedded, and about how many tokens, without doing it.

## Queues and parallel requests

`vector:ingest help --queue` embeds in queued jobs, one for each batch. The source is still read by the command itself. Each job is tried three times.

`--concurrency=4` sends four requests at a time. That helps with hosted APIs. A local model is usually busy with one.

Failed requests are tried again three times, with pauses. When three batches in a row fail, the run stops, and the next one continues from there.

## The files

| File | |
| --- | --- |
| `vectors.sqlite` | The live index |
| `vectors.build.sqlite` | A build that is not live yet |
| `vectors.previous.sqlite` | The one before, for a rollback |
| `vectors.sqlite.lock` | Keeps two builds apart. Always empty. |
