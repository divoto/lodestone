<?php

namespace Divoto\Lodestone\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Fluent;
use InvalidArgumentException;

class VectorSchemaGrammar extends SQLiteGrammar
{
    /** @param  Fluent<string, mixed>  $column */
    protected function typeVector(Fluent $column): string
    {
        if ((int) $column->get('dimensions') < 1) {
            throw new InvalidArgumentException("The vector column [{$column->get('name')}] needs its dimensions, for example vector('embedding', 768).");
        }

        return 'blob';
    }

    /**
     * sqlite-vector scans instead of using an index, so pgvector migrations run unchanged.
     *
     * @param  Fluent<string, mixed>  $command
     */
    public function compileVectorIndex(Blueprint $blueprint, Fluent $command): null
    {
        Log::debug("Lodestone skipped the vector index on [{$blueprint->getTable()}]: SQLite does not use one.");

        return null;
    }

    /** @param  Fluent<string, mixed>  $command */
    public function compileDropVectorIndex(Blueprint $blueprint, Fluent $command): null
    {
        return null;
    }
}
