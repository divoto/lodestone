<?php

namespace Divoto\Lodestone\Extension;

use Closure;
use Codewithkyrian\Transformers\Transformers;
use Divoto\Lodestone\Connection\ExtensionLocator;
use Divoto\Lodestone\Connection\VectorConnections;
use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Connection\VectorSqliteConnector;
use Divoto\Lodestone\Exceptions\ExtensionException;
use Divoto\Lodestone\Index\IndexRegistry;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Embedders\LaravelAiEmbedder;
use Divoto\Lodestone\Ingest\Embedders\TransformersEmbedder;
use Divoto\Lodestone\Registry\VectorColumn;
use Divoto\Lodestone\Registry\VectorColumns;
use FFI;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use PDO;
use Pdo\Sqlite;
use Throwable;

class Doctor
{
    public function __construct(
        private ExtensionLocator $locator,
        private VectorConnections $connections,
        private DatabaseManager $db,
        private Repository $config,
        private VectorColumns $columns,
        private IndexRegistry $indexes,
    ) {}

    /**
     * Setup checks run in order and stop at the first failure, because each depends on the one before.
     *
     * @return list<CheckResult>
     */
    public function run(?string $connection = null): array
    {
        $results = [];

        foreach ($this->setupChecks() as [$name, $check, $fix]) {
            $results[] = $result = $this->check($name, $check, $fix);

            if (! $result->passed) {
                return $results;
            }
        }

        $names = $connection === null ? $this->connections->names() : [$connection];

        if ($names === []) {
            $results[] = new CheckResult('Vector connections', false, 'None are listed.', "Add a connection name to 'connections' in config/lodestone.php.");
        }

        foreach ($names as $name) {
            $results[] = $result = $this->checkConnection($name);

            if ($result->passed) {
                array_push($results, ...$this->checkColumns($name));
            }
        }

        return [...$results, ...($connection === null ? [...$this->checkTransformers(), ...$this->checkIndexes()] : [])];
    }

    /**
     * Only when a model runs inside PHP.
     *
     * @return list<CheckResult>
     */
    private function checkTransformers(): array
    {
        $embedders = [
            fn () => app(Embedder::class),
            ...array_map(fn (string $name) => fn () => $this->indexes->get($name)->embedder(), array_keys($this->indexes->all())),
        ];

        // One that cannot be made is not ours to report. The index checks do that.
        if (! array_any($embedders, fn (Closure $embedder) => rescue($embedder, report: false) instanceof TransformersEmbedder)) {
            return [];
        }

        $ffi = $this->check('FFI on the command line', function () {
            extension_loaded('ffi') || throw new ExtensionException('The extension is not loaded.');
            FFI::cdef('int abs(int);');

            return 'yes';
        }, 'Install the ffi extension for this PHP version, and do not set ffi.enable to false.');

        return [
            $this->check('Transformers package', fn () => class_exists(Transformers::class)
                ? 'installed' : throw new ExtensionException('It is not installed.'), 'Run: composer require codewithkyrian/transformers'),
            $ffi,
            new CheckResult('FFI for web pages', true, 'This command cannot see the settings of web PHP, which blocks FFI by default.', 'Make sure that ffi.enable=true is in the php.ini of PHP-FPM or your web server, and restart it.', warning: true),
        ];
    }

    /** @return list<array{string, Closure(): string, string}> */
    private function setupChecks(): array
    {
        return [
            ['PHP 8.4 or newer', fn () => version_compare(PHP_VERSION, '8.4.0', '>=')
                ? PHP_VERSION : throw new ExtensionException('Found '.PHP_VERSION.'.'), 'Upgrade PHP to 8.4 or newer.'],
            ['pdo_sqlite enabled', fn () => extension_loaded('pdo_sqlite')
                ? 'SQLite '.(new PDO('sqlite::memory:'))->query('select sqlite_version()')->fetchColumn()
                : throw new ExtensionException('The extension is not loaded.'), 'Install the SQLite extension for this PHP version (php-sqlite3 on Debian and Ubuntu).'],
            ['Extension loading allowed', fn () => VectorSqliteConnector::canLoadExtensions()
                ? 'yes' : throw new ExtensionException('PHP was built without SQLite extension loading.'), 'Use the system PHP on Linux, Docker or Sail. Herd and Homebrew builds often block this.'],
            ['sqlite-vector binary present', fn () => $this->locator->path(), 'Run: php artisan vector:install (or correct LODESTONE_EXTENSION_PATH).'],
            ['sqlite-vector loads', fn () => $this->probe($this->locator->path()), 'Run: php artisan vector:install --force to fetch the binary for '.php_uname('m').'.'],
        ];
    }

    /** Load a binary into an in-memory database and report its version and SIMD backend. */
    public function probe(string $path): string
    {
        $pdo = new Sqlite('sqlite::memory:');
        $pdo->loadExtension($path);
        [$version, $backend] = $pdo->query('select vector_version(), vector_backend()')->fetch(PDO::FETCH_NUM);

        return "{$version} ({$backend})";
    }

    private function checkConnection(string $name): CheckResult
    {
        $label = "Connection [{$name}]";
        $config = $this->config->get("database.connections.{$name}");

        return match (true) {
            ! in_array($name, $this->connections->names(), true) => new CheckResult($label, false, 'Not a vector connection.', "Add '{$name}' to 'connections' in config/lodestone.php."),
            $config === null => new CheckResult($label, false, 'Not defined.', "Add a '{$name}' connection with the sqlite driver to config/database.php."),
            ($config['driver'] ?? null) !== 'sqlite' => new CheckResult($label, false, 'Does not use the sqlite driver.', "Set its driver to 'sqlite', or remove it from config/lodestone.php."),
            default => $this->check($label, function () use ($name) {
                $connection = $this->db->connection($name);

                if (! $connection instanceof VectorSqliteConnection) {
                    throw new ExtensionException('Another package has replaced the SQLite connection class.');
                }

                return 'sqlite-vector '.$connection->scalar('select vector_version()');
            }, 'Check that the database file exists and that this user can read it. A new file must be opened once on a writable connection before it is used read-only.'),
        };
    }

    /** @return list<CheckResult> */
    private function checkColumns(string $name): array
    {
        $pdo = $this->db->connection($name)->getPdo();

        return array_map(fn (VectorColumn $column) => $this->check(
            "Vector column [{$name}] {$column->table}.{$column->column}",
            function () use ($pdo, $column) {
                $this->columns->initialize($pdo, $column);

                return "{$column->dimensions} dimensions, {$column->distance}";
            },
            'Rebuild the index, or restore the missing table or column with a migration.',
        ), $this->columns->all($pdo));
    }

    /**
     * Vectors from different models cannot be compared, and nothing fails when you try.
     *
     * @return list<CheckResult>
     */
    private function checkIndexes(): array
    {
        return array_map(fn (string $name) => $this->check("Index [{$name}]", function () use ($name) {
            $index = $this->indexes->get($name);
            $connection = $this->db->connection($index->connection);
            $stored = array_filter(
                $this->columns->all($connection->getPdo()),
                fn (VectorColumn $column) => $column->table === $connection->getTablePrefix().$index->table && $column->embedder !== null,
            );
            $embedder = $index->embedder();

            foreach ($stored as $column) {
                if ($column->embedder !== $embedder->model()) {
                    throw new ExtensionException("Its vectors were made by {$column->embedder}, but it is now set to {$embedder->model()}.");
                }
            }

            // The other embedders are for code that makes its own query vectors.
            $searchesByText = $embedder instanceof LaravelAiEmbedder
                || ($embedder instanceof TransformersEmbedder && $this->config->get('lodestone.embedder.driver') === 'transformers');

            if ($searchesByText && ($search = app(Embedder::class)->model()) !== $embedder->model()) {
                throw new ExtensionException("It uses {$embedder->model()}, but text searches use {$search}.");
            }

            return $stored === [] ? 'not ingested yet' : $embedder->model();
        }, 'Run vector:ingest again to re-embed, or set the embedder in config/lodestone.php to the model of the index.'), array_keys($this->indexes->all()));
    }

    /** @param  Closure(): string  $check */
    private function check(string $name, Closure $check, string $fix): CheckResult
    {
        try {
            return new CheckResult($name, true, $check());
        } catch (Throwable $e) {
            return new CheckResult($name, false, $e->getMessage(), $fix);
        }
    }
}
