<?php

namespace Divoto\Lodestone\Ingest\Contracts;

use Divoto\Lodestone\Ingest\Record;
use Divoto\Lodestone\Ingest\StoredRecord;
use Divoto\Lodestone\Support\PackedVector;

interface Sink
{
    /** Called once before the first write. Fail here if the embedder does not fit. */
    public function prepare(Embedder $embedder): void;

    /**
     * What is stored for these source records, including their chunks ("key#0", "key#1", ...).
     *
     * @param  list<string>  $keys
     * @return array<string, StoredRecord> by stored key
     */
    public function existing(array $keys): array;

    /**
     * Vectors already stored for these hashes, so the same text is never embedded twice.
     *
     * @param  list<string>  $hashes
     * @return array<string, PackedVector> by hash
     */
    public function embeddings(array $hashes): array;

    /**
     * Insert or update. A record without an embedding only has new metadata.
     *
     * @param  list<Record>  $records
     * @param  array<string, string>  $hashes  by record key
     */
    public function write(array $records, array $hashes): void;

    /** @param  list<string>  $keys */
    public function delete(array $keys): void;

    /** @return iterable<string> every stored key */
    public function keys(): iterable;
}
