<?php

namespace Divoto\Lodestone\Ingest;

/** What a sink already holds for a key: enough to tell whether it changed. */
final readonly class StoredRecord
{
    /** @param  array<string, mixed>|null  $metadata  Null when the sink does not keep it. */
    public function __construct(public string $hash, public ?array $metadata) {}

    public function hasMetadataOf(Record $record): bool
    {
        // Databases may reorder JSON keys, so compare without regard to order.
        return $this->metadata === null
            || self::sorted($this->metadata) === self::sorted(json_decode($record->metadataJson(), true));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function sorted(array $data): array
    {
        array_is_list($data) ?: ksort($data);

        return array_map(fn ($value) => is_array($value) ? self::sorted($value) : $value, $data);
    }
}
