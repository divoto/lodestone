<?php

namespace Divoto\Lodestone\Index;

use PDO;

/** What a built file knows about itself. It stays in the file after the swap. */
final readonly class BuildInfo
{
    public const TABLE = 'vector_build';

    /**
     * @param  string  $base  The state of the live file when the build began.
     * @param  string|null  $finishedAt  In UTC. Null while the build is not done.
     */
    public function __construct(public string $base, public ?string $finishedAt) {}

    public static function read(PDO $pdo): ?self
    {
        $exists = $pdo->query("select 1 from sqlite_master where name = '".self::TABLE."'");
        $row = $exists !== false && $exists->fetchColumn() !== false
            ? $pdo->query('select base, finished_at from '.self::TABLE)
            : false;
        $row = $row === false ? false : $row->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? new self($row['base'], $row['finished_at']) : null;
    }

    public static function finish(PDO $pdo): void
    {
        $pdo->exec('update '.self::TABLE." set finished_at = datetime('now')");
    }
}
