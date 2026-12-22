<?php

namespace Divoto\Lodestone\Connection;

use Closure;
use Divoto\Lodestone\Query\VectorBuilder;
use Divoto\Lodestone\Query\VectorQueryGrammar;
use Divoto\Lodestone\Registry\VectorColumn;
use Divoto\Lodestone\Registry\VectorColumns;
use Divoto\Lodestone\Schema\VectorSchemaGrammar;
use Divoto\Lodestone\Schema\VectorSqliteBuilder;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Database\SQLiteConnection;
use PDO;
use Pdo\Sqlite;
use WeakMap;

/** A SQLite connection with the vector extension loaded. */
class VectorSqliteConnection extends SQLiteConnection
{
    /** Which file the open handle reads, as opposed to what its path points at now. */
    private ?string $openedFile = null;

    /** @var WeakMap<PDO, array<string, string|null>>|null when each preloaded column was quantized */
    private ?WeakMap $preloaded = null;

    public function getPdo()
    {
        $this->followSwap();

        return parent::getPdo();
    }

    public function getReadPdo()
    {
        $this->followSwap();

        return parent::getReadPdo();
    }

    /**
     * An open handle keeps reading the file it opened. Long-running workers would
     * serve the old index forever after a swap, so they reconnect.
     */
    private function followSwap(): void
    {
        if ($this->transactions > 0 || $this->pdo === null) {
            return;
        }

        $file = $this->currentFile();

        if ($this->pdo instanceof Closure || $this->openedFile === null) {
            $this->openedFile = $file;
        } elseif ($file !== null && $file !== $this->openedFile) {
            $this->openedFile = $file;
            $this->reconnect();
        }
    }

    private function currentFile(): ?string
    {
        $path = (string) $this->getConfig('database');

        if ($path === '' || str_contains($path, ':memory:') || str_starts_with($path, 'file:')) {
            return null;
        }

        clearstatcache();
        $stat = @stat($path) ?: @stat(base_path($path));

        return $stat === false ? null : "{$stat['dev']}:{$stat['ino']}";
    }

    public function isReadOnly(): bool
    {
        return (((int) ($this->getConfig('options')[Sqlite::ATTR_OPEN_FLAGS] ?? 0)) & Sqlite::OPEN_READONLY) !== 0;
    }

    /** Load a column's quantized data into memory, once per handle and again after it is requantized. */
    public function preload(VectorColumn $column): void
    {
        $pdo = $this->getReadPdo();
        $this->preloaded ??= new WeakMap;
        $known = $this->preloaded[$pdo] ?? [];
        $name = "{$column->table}.{$column->column}";

        if (($known[$name] ?? null) !== $column->quantizedAt) {
            app(VectorColumns::class)->preload($pdo, $column);
            $this->preloaded[$pdo] = [$name => $column->quantizedAt] + $known;
        }
    }

    /**
     * SQLite keeps text and blobs apart, so packed vectors must be bound as blobs.
     *
     * @param  \PDOStatement  $statement
     * @param  array<array-key, mixed>  $bindings
     */
    public function bindValues($statement, $bindings)
    {
        $vectors = array_filter($bindings, fn ($value) => $value instanceof PackedVector);

        foreach ($vectors as $key => $vector) {
            $statement->bindValue(is_string($key) ? $key : $key + 1, $vector->bytes, PDO::PARAM_LOB);
        }

        parent::bindValues($statement, array_diff_key($bindings, $vectors));
    }

    /**
     * @param  mixed  $value
     * @param  bool  $binary
     */
    public function escape($value, $binary = false)
    {
        return $value instanceof PackedVector
            ? $this->escapeBinary($value->bytes)
            : parent::escape($value, $binary);
    }

    public function query()
    {
        return new VectorBuilder($this, $this->getQueryGrammar(), $this->getPostProcessor());
    }

    protected function getDefaultQueryGrammar()
    {
        return new VectorQueryGrammar($this);
    }

    public function getSchemaBuilder()
    {
        if ($this->schemaGrammar === null) {
            $this->useDefaultSchemaGrammar();
        }

        return new VectorSqliteBuilder($this);
    }

    protected function getDefaultSchemaGrammar()
    {
        return new VectorSchemaGrammar($this);
    }
}
