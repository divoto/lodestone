<?php

namespace Divoto\Lodestone\Index;

use Divoto\Lodestone\Ingest\Chunkers\NoChunker;
use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Pipeline;
use Divoto\Lodestone\Ingest\Sinks\DocumentsTable;
use Illuminate\Database\Schema\Builder;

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
     * Create the index's own table in a new file. Only needed when sink() stores into your own model.
     */
    public function createTable(Builder $schema): void {}

    public function pipeline(): Pipeline
    {
        return (new Pipeline($this->source()))->chunk($this->chunker())->embedUsing($this->embedder())->into($this->sink());
    }
}
