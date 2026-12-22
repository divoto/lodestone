<?php

namespace Divoto\Lodestone\Connection;

use Divoto\Lodestone\Exceptions\ExtensionException;
use Divoto\Lodestone\Registry\VectorColumns;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connectors\SQLiteConnector;
use PDO;
use Pdo\Sqlite;
use PDOException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;

class VectorSqliteConnector extends SQLiteConnector
{
    public function __construct(
        private VectorConnections $connections,
        private ExtensionLocator $locator,
        private Repository $config,
        private VectorColumns $columns,
        private LoggerInterface $log,
    ) {}

    /** @param  array<string, mixed>  $config */
    public function connect(array $config)
    {
        $pdo = parent::connect($config);

        if ($this->connections->includes($config)) {
            $this->loadExtension($pdo, $this->locator->path());
            $this->configureMmap($pdo, $config);
            $this->initializeColumns($pdo);
        }

        return $pdo;
    }

    /** PHP leaves the method out when built with SQLITE_OMIT_LOAD_EXTENSION. */
    public static function canLoadExtensions(): bool
    {
        return (new ReflectionClass(Sqlite::class))->hasMethod('loadExtension');
    }

    private function loadExtension(PDO $pdo, string $path): void
    {
        if (! $pdo instanceof Sqlite || ! self::canLoadExtensions()) {
            throw new ExtensionException('This PHP build cannot load SQLite extensions. Run: php artisan vector:doctor');
        }

        try {
            $pdo->loadExtension($path);
        } catch (Throwable $e) {
            throw new ExtensionException($this->explain($pdo, $path, $e), previous: $e);
        }
    }

    private function explain(Sqlite $pdo, string $path, Throwable $e): string
    {
        $message = "Could not load {$path}: ".rtrim($e->getMessage(), ': "').'.';

        // On first load sqlite-vector creates this table, which a read-only file cannot do.
        if (str_contains($e->getMessage(), 'error during initialization')
            && ! $this->hasExtensionTable($pdo)) {
            return $message.' The database has no _sqliteai_vector table and it could not be created. '
                .'If the database is read-only, open it once on a writable vector connection first.';
        }

        return $message.' Run: php artisan vector:doctor';
    }

    private function hasExtensionTable(Sqlite $pdo): bool
    {
        $statement = $pdo->query("select 1 from sqlite_master where name = '_sqliteai_vector'");

        return $statement !== false && $statement->fetchColumn() !== false;
    }

    /** One bad column must not lock you out of the database you need to repair. */
    private function initializeColumns(PDO $pdo): void
    {
        foreach ($this->columns->all($pdo) as $column) {
            try {
                $this->columns->initialize($pdo, $column);
            } catch (PDOException $e) {
                $this->log->warning("Lodestone could not set up {$column->table}.{$column->column}: {$e->getMessage()}. Run: php artisan vector:doctor");
            }
        }
    }

    /** @param  array<string, mixed>  $config */
    private function configureMmap(PDO $pdo, array $config): void
    {
        $size = (int) $this->config->get('lodestone.mmap_size', 0);

        if ($size > 0 && ! isset($config['pragmas']['mmap_size'])) {
            $pdo->exec("pragma mmap_size = {$size}");
        }
    }
}
