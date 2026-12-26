<?php

namespace Divoto\Lodestone\Index;

use Divoto\Lodestone\Chat\ChatResult;
use Divoto\Lodestone\Ingest\Chunkers\NoChunker;
use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Pipeline;
use Divoto\Lodestone\Ingest\Sinks\DocumentsTable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** Everything needed to fill one index, so a single command can do it. */
abstract class VectorIndex
{
    public string $connection = 'vectors';

    public string $table = 'documents';

    abstract public function source(): Source;

    public function chunker(): Chunker
    {
        return new NoChunker;
    }

    public function embedder(): Embedder
    {
        return app(Embedder::class);
    }

    public function sink(): Sink
    {
        return DocumentsTable::make($this->table, $this->connection);
    }

    /**
     * The vector to search with. Change it for models that want to be told what is a question.
     *
     * @return array<int, float>
     */
    public function embedQuestion(string $question): array
    {
        return $this->embedder()->embed([$question])[0];
    }

    /** Limit what the chat may find, for example to what the current user may read. */
    public function narrow(Builder $query): void {}

    /** How the chat shows a found row. Change it for a link, or for columns of your own. */
    public function chatResult(object $row): ChatResult
    {
        $metadata = json_decode($row->metadata ?? '[]', true) ?: [];
        $heading = Arr::last((array) ($metadata['headings'] ?? []));
        $text = (string) ($row->content ?? '');

        return new ChatResult(
            (string) ($heading ?? $metadata['title'] ?? basename($metadata['path'] ?? Str::beforeLast($row->source_key, '#'))),
            $heading === null ? $text : (string) preg_replace('/\A\s*#{1,6}[ \t].*\n?/', '', $text), // the title says it already
            $metadata['url'] ?? null,
        );
    }

    /**
     * Create the index's own table in a new file. Only needed when sink() stores into your own model.
     */
    public function createTable(SchemaBuilder $schema): void {}

    public function pipeline(): Pipeline
    {
        return (new Pipeline($this->source()))->chunk($this->chunker())->embedUsing($this->embedder())->into($this->sink());
    }
}
