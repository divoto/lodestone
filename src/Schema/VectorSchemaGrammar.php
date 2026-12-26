<?php

namespace Divoto\Lodestone\Schema;

use Divoto\Lodestone\Registry\VectorColumns;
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

        if (strtoupper((string) config('lodestone.defaults.type', 'FLOAT32')) !== 'FLOAT32') {
            throw new InvalidArgumentException('Lodestone stores vectors as FLOAT32. Quantization makes scans smaller and faster.');
        }

        return $this->vectorType($column->get('name'), (int) $column->get('dimensions'));
    }

    /**
     * SQLite accepts any value in any column, and sqlite-vector does not check what it scans.
     * The constraint's name is what the user sees when a value is refused.
     */
    private function vectorType(string $column, int $dimensions): string
    {
        $name = $this->wrap($column);
        $bytes = $dimensions * 4;

        return "blob constraint \"expected a packed vector of {$dimensions} dimensions\" "
            ."check ({$name} is null or (typeof({$name}) = 'blob' and length({$name}) = {$bytes}))";
    }

    /**
     * Laravel rebuilds the table from what SQLite reports, which leaves out constraints.
     *
     * @param  Fluent<string, mixed>  $command
     * @return array<int, string>
     */
    public function compileAlter(Blueprint $blueprint, Fluent $command)
    {
        [, $table] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($blueprint->getTable());
        $table = $this->connection->getTablePrefix().$table;
        $dimensions = [];

        foreach (app(VectorColumns::class)->all($this->connection->getPdo()) as $vector) {
            if ($vector->table === $table) {
                $dimensions[$vector->column] = $vector->dimensions;
            }
        }

        foreach ($blueprint->getState()->getColumns() as $column) {
            if ($column->get('full_type_definition') !== null && isset($dimensions[$column->get('name')])) {
                $column->offsetSet('full_type_definition', $this->vectorType($column->get('name'), $dimensions[$column->get('name')]));
            }
        }

        return parent::compileAlter($blueprint, $command);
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
