<?php

namespace Divoto\Lodestone\Chat;

use Divoto\Lodestone\Index\IndexBuilder;
use Divoto\Lodestone\Index\IndexRegistry;
use Divoto\Lodestone\Ingest\Sinks\EloquentModel;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use RuntimeException;

/** Finds the pieces of an index that are closest to a question. */
class ChatSearch
{
    public function __construct(private IndexRegistry $indexes, private IndexBuilder $builder, private Repository $config) {}

    /** Whether visitors may search this index. */
    public function allows(string $name): bool
    {
        return in_array($name, (array) $this->config->get('lodestone.chat.indexes'), true);
    }

    /** @return list<ChatResult> best first */
    public function search(string $name, string $question): array
    {
        $this->allows($name) || throw new InvalidArgumentException("The chat may not search [{$name}]. List it under 'chat' in config/lodestone.php.");

        $index = $this->indexes->get($name);
        $connection = $this->builder->connection($index);
        $column = $this->builder->columnsOf($index, $connection)[0]
            ?? throw new RuntimeException("The index [{$name}] is empty. Run: php artisan vector:build {$name} --swap");
        $vector = $index->embedQuestion($question);
        $sink = $index->sink();

        // A model keeps its scopes, so what it hides, such as soft-deleted rows, stays hidden here too.
        $query = $sink instanceof EloquentModel ? $sink->visible()->toBase() : $connection->table($index->table);
        $index->narrow($query);

        $rows = $query->select("{$index->table}.*")
            ->selectVectorDistance($column->column, $vector, 'distance')
            ->orderByVectorDistance($column->column, $vector)
            ->limit((int) $this->config->get('lodestone.chat.results'))
            ->get();
        $least = $this->config->get('lodestone.chat.min_similarity');

        return array_values($rows
            ->filter(fn (object $row) => $row->distance !== null && ($least === null || 1 - $row->distance >= $least))
            ->map($index->chatResult(...))
            ->all());
    }
}
