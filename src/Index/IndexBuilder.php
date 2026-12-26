<?php

namespace Divoto\Lodestone\Index;

use Closure;
use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Ingest\IngestResult;
use Divoto\Lodestone\Ingest\Pipeline;
use Divoto\Lodestone\Ingest\Sinks\DocumentsTable;
use Divoto\Lodestone\Registry\VectorColumn;
use Divoto\Lodestone\Registry\VectorColumns;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use PDO;
use Pdo\Sqlite;
use RuntimeException;

/** Builds an index in a separate file, so the live one keeps serving until the swap. */
class IndexBuilder
{
    public function __construct(private DatabaseManager $db, private Repository $config, private VectorColumns $columns) {}

    public function file(VectorIndex $index): IndexFile
    {
        return IndexFile::of($this->connection($index));
    }

    public function connection(VectorIndex $index): VectorSqliteConnection
    {
        $connection = $this->db->connection($index->connection);

        return $connection instanceof VectorSqliteConnection
            ? $connection
            : throw new InvalidArgumentException("[{$index->connection}] is not a vector connection. List it in config/lodestone.php.");
    }

    /**
     * @param  bool  $fresh  Embed everything again, instead of only what is new or changed.
     * @param  (Closure(Pipeline): Pipeline)|null  $configure
     */
    public function build(VectorIndex $index, bool $fresh = false, ?Closure $configure = null): IngestResult
    {
        $file = $this->file($index);

        return $file->lock(function () use ($index, $file, $fresh, $configure) {
            $file->startBuild();

            $result = $this->onBuildFile($index, $file, function (VectorSqliteConnection $connection) use ($index, $file, $fresh, $configure) {
                $result = $this->ingest($index, $connection, $fresh, $configure);

                try {
                    $this->finish($connection->getPdo());
                } catch (BrokenBuild $e) {
                    $connection->disconnect();
                    $file->discardBuild();

                    throw $e;
                }

                return $result;
            });

            // Rename is only safe once the contents are on disk.
            if (($handle = @fopen($file->build, 'r+')) !== false) {
                fsync($handle);
                fclose($handle);
            }

            return $result;
        });
    }

    /**
     * Point the index's own connection at the build file, so any sink or model writes there.
     *
     * @template T
     *
     * @param  Closure(VectorSqliteConnection): T  $work
     * @return T
     */
    private function onBuildFile(VectorIndex $index, IndexFile $file, Closure $work): mixed
    {
        $key = "database.connections.{$index->connection}";
        $original = $this->config->get($key);
        $config = array_diff_key((array) $this->connection($index)->getConfig(), array_flip(['name', 'url', 'read', 'write']));

        $config['database'] = $file->build;
        $config['journal_mode'] = 'delete'; // one file, with nothing beside it
        unset($config['options'][Sqlite::ATTR_OPEN_FLAGS], $config['pragmas']['journal_mode']);

        try {
            $this->config->set($key, $config);
            $this->db->purge($index->connection);

            return $work($this->connection($index));
        } finally {
            $this->db->purge($index->connection);
            $this->config->set($key, $original);
        }
    }

    /** @param  (Closure(Pipeline): Pipeline)|null  $configure */
    private function ingest(VectorIndex $index, VectorSqliteConnection $connection, bool $fresh, ?Closure $configure): IngestResult
    {
        $schema = $connection->getSchemaBuilder();
        $columns = $this->columnsOf($index, $connection);
        $dimensions = $index->embedder()->dimensions();

        // Other indexes may share the file, so only this table starts over.
        if ($fresh || ($columns !== [] && ! array_any($columns, fn (VectorColumn $column) => $column->dimensions === $dimensions))) {
            $schema->dropIfExists($index->table);
        }

        if (! $schema->hasTable($index->table)) {
            $index->createTable($schema);

            if (! $schema->hasTable($index->table) && ! $index->sink() instanceof DocumentsTable) {
                throw new RuntimeException("The build needs a new [{$index->table}] table. Create it in createTable() of ".$index::class.', and check its $table.');
            }
        }

        $pipeline = $index->pipeline();
        $pipeline = $configure === null ? $pipeline : $configure($pipeline);
        $result = $pipeline->queue(false)->dryRun(false)->limit(null)->prune()->run();

        if ($result->failed > 0) {
            throw new RuntimeException("{$result->failed} records could not be embedded, so the build is not finished. Run it again to continue where it stopped. Last error: {$result->error}");
        }

        if ($this->columnsOf($index, $connection) === []) {
            throw new RuntimeException("[{$index->table}] has no vector column. Check the \$table of ".$index::class.'.');
        }

        if (! $connection->table($index->table)->exists()) {
            throw new RuntimeException('The source returned nothing, so there is no index to build.');
        }

        return $result;
    }

    private function finish(PDO $pdo): void
    {
        $columns = $this->columns->all($pdo);

        foreach ($columns as $column) {
            $this->columns->clearQuantization($pdo, $column->table, $column->column);
        }

        // Quantized data points at rows by rowid, which vacuuming may change. So that comes first.
        $pdo->exec('analyze');
        $pdo->exec('vacuum');

        foreach ($columns as $column) {
            $rows = $this->columns->quantize($pdo, $column, $this->config->get('lodestone.quantize.qtype', 'INT8'), $this->config->get('lodestone.quantize.max_memory', '30MB'));
            $stored = (int) $this->value($pdo, "select count({$this->name($column->column)}) from {$this->name($column->table)}");

            if ($rows !== $stored) {
                throw new BrokenBuild("Only {$rows} of {$stored} vectors in [{$column->table}] were quantized. The build was thrown away and the live file is untouched.");
            }

            $this->checkSearch($pdo, $column);
        }

        if (($problem = $this->value($pdo, 'pragma integrity_check')) !== 'ok') {
            throw new BrokenBuild("The built file is damaged: {$problem}. It was thrown away and the live file is untouched.");
        }

        BuildInfo::finish($pdo);
    }

    /** A stored vector must find itself, or one just like it. */
    private function checkSearch(PDO $pdo, VectorColumn $column): void
    {
        [$table, $name] = [$this->name($column->table), $this->name($column->column)];
        $samples = $pdo->query("select {$name} from {$table} where rowid in (select rowid from {$table} where {$name} is not null order by random() limit 5)");
        $search = $pdo->prepare("select {$name} from {$table} where rowid = (select rowid from vector_quantize_scan({$pdo->quote($column->table)}, {$pdo->quote($column->column)}, ?, 1))");

        foreach ($samples === false ? [] : $samples->fetchAll(PDO::FETCH_COLUMN) as $bytes) {
            $search->bindValue(1, $bytes, PDO::PARAM_LOB);
            $search->execute();
            $found = $search->fetchColumn();
            $search->closeCursor();

            if ($found !== $bytes && ! $this->isAlike($bytes, $found)) {
                throw new BrokenBuild("A test search in [{$column->table}] did not find the vector it searched for. The build was thrown away and the live file is untouched.");
            }
        }
    }

    private function isAlike(string $bytes, mixed $found): bool
    {
        $a = PackedVector::fromBytes($bytes)->toArray();
        $length = fn (array $vector) => sqrt(array_sum(array_map(fn (float $x) => $x * $x, $vector)));

        if ($length($a) === 0.0) {
            return true; // has no direction, so it is not near anything
        }

        if (! is_string($found)) {
            return false;
        }

        $b = PackedVector::fromBytes($found)->toArray();

        return array_sum(array_map(fn (float $x, float $y) => $x * $y, $a, $b)) > 0.99 * $length($a) * $length($b);
    }

    /** @return list<VectorColumn> */
    public function columnsOf(VectorIndex $index, VectorSqliteConnection $connection): array
    {
        $table = $connection->getTablePrefix().$index->table;

        return array_values(array_filter($this->columns->all($connection->getPdo()), fn (VectorColumn $column) => $column->table === $table));
    }

    private function name(string $name): string
    {
        return VectorColumns::quoteName($name);
    }

    private function value(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        $value = $statement === false ? null : $statement->fetchColumn();
        $statement === false ?: $statement->closeCursor();

        return $value;
    }
}
