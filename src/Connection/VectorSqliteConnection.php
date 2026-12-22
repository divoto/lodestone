<?php

namespace Divoto\Lodestone\Connection;

use Divoto\Lodestone\Query\VectorBuilder;
use Divoto\Lodestone\Query\VectorQueryGrammar;
use Divoto\Lodestone\Schema\VectorSchemaGrammar;
use Divoto\Lodestone\Schema\VectorSqliteBuilder;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Database\SQLiteConnection;
use PDO;

/** A SQLite connection with the vector extension loaded. */
class VectorSqliteConnection extends SQLiteConnection
{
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
