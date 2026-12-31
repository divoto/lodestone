# Installation

## Requirements

- PHP 8.4 or newer, with `pdo_sqlite`, `zlib` and permission to load SQLite extensions
- Laravel 13
- Linux on x86-64 or ARM

macOS and Windows binaries exist and `vector:install` fetches them, but Lodestone is only tested on Linux. The binaries for Alpine are untested too. Herd and Homebrew builds of PHP often block SQLite extensions, so use Docker or Sail there.

These packages are optional:

| Package | For |
| --- | --- |
| `laravel/ai` | Embedding through Ollama, OpenAI and others, and searching by text |
| `codewithkyrian/transformers` | Embedding [inside PHP](offline.md), without a server or internet |
| `smalot/pdfparser` | Reading PDF files |

## Install

```bash
composer require divoto/lodestone laravel/ai
php artisan vendor:publish --tag=lodestone-config
php artisan vector:install
```

`vector:install` downloads the [sqlite-vector](https://github.com/sqliteai/sqlite-vector) binary for this machine into `storage/lodestone` and checks it against a known checksum. Add `/storage/lodestone` to `.gitignore`.

To use a binary that you got in another way, set its path:

```ini
LODESTONE_EXTENSION_PATH=/opt/sqlite-vector/vector.so
```

## Connection

Give the index a database file of its own, in `config/database.php`:

```php
'vectors' => [
    'driver' => 'sqlite',
    'database' => database_path('vectors.sqlite'),
    'prefix' => '',
    'options' => [Pdo\Sqlite::ATTR_OPEN_FLAGS => Pdo\Sqlite::OPEN_READONLY],
],
```

Read-only is the safest choice when you [build and swap](updating.md#build-and-swap). Leave `options` out if you want to [update in place](updating.md#update-in-place).

Lodestone only touches the connections listed under `connections` in `config/lodestone.php`. That is `vectors` to begin with.

## Check it

```bash
php artisan vector:doctor
```

It checks PHP, SQLite, the binary, every connection and every index, and says how to fix what is wrong.

## Deploying

- Run `php artisan vector:install` on every deploy. It does nothing when the binary is there already.
- If each deploy gets a new folder, keep the database file in a shared one. Lodestone writes a few files beside it, so the folder must be writable for the user that builds.
- Each web server needs its own copy of the index on a local disk. Network drives are not supported.

> **Never copy a file over a live index** with `cp` or an upload. Searches that are running can crash. Use `vector:swap`, or upload under another name and rename it.
