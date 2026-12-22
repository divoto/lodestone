<?php

namespace Divoto\Lodestone\Connection;

use Divoto\Lodestone\Schema\VectorSchemaGrammar;
use Divoto\Lodestone\Schema\VectorSqliteBuilder;
use Illuminate\Database\SQLiteConnection;

/** A SQLite connection with the vector extension loaded. */
class VectorSqliteConnection extends SQLiteConnection
{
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
