<?php

namespace Divoto\Lodestone\Index;

use Closure;
use Divoto\Lodestone\Connection\VectorSqliteConnection;
use InvalidArgumentException;
use PDO;
use Pdo\Sqlite;
use PDOException;
use RuntimeException;

/**
 * The live database file of a connection, the build that may replace it, and the one it replaced.
 *
 * Files are only ever renamed into place. Writing over a file that others have mapped crashes them.
 */
final readonly class IndexFile
{
    private const NOTHING = 'none';

    public string $live;

    public string $build;

    public string $previous;

    public function __construct(string $database)
    {
        if (str_contains($database, ':memory:') || str_starts_with($database, 'file:')) {
            throw new InvalidArgumentException('Only an index in a database file can be built and swapped.');
        }

        $isAbsolute = preg_match('~^([/\\\\]|[a-z]:)~i', $database) === 1;
        $this->live = realpath($database) ?: realpath(base_path($database)) ?: ($isAbsolute ? $database : base_path($database));

        ['dirname' => $folder, 'filename' => $name] = pathinfo($this->live);
        $extension = pathinfo($this->live, PATHINFO_EXTENSION) ?: 'sqlite';
        $this->build = "{$folder}/{$name}.build.{$extension}";
        $this->previous = "{$folder}/{$name}.previous.{$extension}";
    }

    public static function of(VectorSqliteConnection $connection): self
    {
        return new self((string) $connection->getConfig('database'));
    }

    /**
     * Only one build or swap at a time.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function lock(Closure $work): mixed
    {
        $handle = @fopen("{$this->live}.lock", 'c') ?: throw new RuntimeException("Cannot write beside {$this->live}.");

        try {
            return flock($handle, LOCK_EX | LOCK_NB)
                ? $work()
                : throw new RuntimeException("Another build or swap of {$this->live} is running.");
        } finally {
            fclose($handle);
        }
    }

    /**
     * Get a build file to work on. One that was left unfinished, or not swapped in yet, is
     * continued: its embeddings may have cost money. Otherwise it starts as a copy of the live file.
     */
    public function startBuild(): void
    {
        if ($this->usesWal() && is_writable($this->live)) {
            $this->open($this->live, writable: true)->query('pragma wal_checkpoint(truncate)')->fetchAll();
        }

        $this->waitForNewFileTime();

        // Taken before the copy, so a write in between is noticed at the swap.
        $base = $this->fingerprint();

        if ($this->buildInfo()?->base !== $base) {
            $this->discardBuild();

            if ($base !== self::NOTHING) {
                $live = $this->open($this->live, writable: is_writable($this->live));
                $live->exec('vacuum into '.$live->quote($this->build));
            }
        }

        $build = $this->open($this->build, writable: true, create: true);
        $build->exec('create table if not exists '.BuildInfo::TABLE.' (base text not null, finished_at text)');
        $build->exec('delete from '.BuildInfo::TABLE);
        $build->prepare('insert into '.BuildInfo::TABLE.' (base) values (?)')->execute([$base]);
    }

    public function buildInfo(): ?BuildInfo
    {
        if (! is_file($this->build)) {
            return null;
        }

        try {
            return BuildInfo::read($this->open($this->build, writable: true));
        } catch (PDOException) {
            return null; // cut off while it was being copied
        }
    }

    public function discardBuild(): void
    {
        array_map(fn (string $suffix) => @unlink($this->build.$suffix), ['', '-journal', '-wal', '-shm']);
    }

    /** Whether the live file was written to after the build began. */
    public function liveHasChanged(BuildInfo $build): bool
    {
        return $build->base !== $this->fingerprint();
    }

    public function swap(bool $force = false): void
    {
        $this->lock(function () use ($force) {
            $build = $this->buildInfo() ?? throw new RuntimeException("There is no build at {$this->build}. Run vector:build first.");

            if ($build->finishedAt === null) {
                throw new RuntimeException('The build is not finished. Run vector:build again to continue it.');
            }

            if (! $force && $this->liveHasChanged($build)) {
                throw new RuntimeException('The live file is not the one this build started from, so swapping would lose what is in it now. Run vector:build again, or use --force to replace it anyway.');
            }

            $this->replaceLive($this->build);
        });
    }

    /** Swap the live file with the previous one. Doing it twice brings you back. */
    public function rollback(): void
    {
        $this->lock(fn () => is_file($this->previous)
            ? $this->replaceLive($this->previous)
            : throw new RuntimeException("There is no previous file at {$this->previous}."));
    }

    /** Move the build elsewhere, for example to upload it. */
    public function moveBuildTo(string $path): void
    {
        if (realpath($path) === $this->live || $path === $this->live) {
            throw new InvalidArgumentException('That is the live file. Use --swap to replace it safely.');
        }

        if (! @copy($this->build, "{$path}.tmp") || ! @rename("{$path}.tmp", $path)) {
            @unlink("{$path}.tmp");

            throw new RuntimeException("Cannot write {$path}. The build is still at {$this->build}.");
        }

        $this->discardBuild();
    }

    private function replaceLive(string $new): void
    {
        if (! is_file($this->live)) {
            rename($new, $this->live) ?: throw new RuntimeException("Cannot create {$this->live}.");

            return;
        }

        $writers = $this->holdWriters();
        @chmod($new, fileperms($this->live) & 0777);
        @chown($new, (int) fileowner($this->live));
        @chgrp($new, (int) filegroup($this->live));

        // A second name for the live file, so there is no moment without one.
        $old = "{$this->live}.old";
        @unlink($old);

        if (! @link($this->live, $old) && ! @copy($this->live, $old)) {
            throw new RuntimeException("Cannot write beside {$this->live}.");
        }

        if (! @rename($new, $this->live)) {
            @unlink($old);

            throw new RuntimeException("Cannot replace {$this->live}.");
        }

        rename($old, $this->previous);
        $writers?->exec('rollback');
    }

    /**
     * Make sure no "-wal" or "-journal" file is left: SQLite would apply it to the new file and
     * corrupt it. Holding the write lock until after the rename keeps new ones from appearing.
     */
    private function holdWriters(): ?PDO
    {
        if (! is_writable($this->live)) {
            foreach (['-wal', '-journal'] as $suffix) {
                if ((int) @filesize($this->live.$suffix) > 0) {
                    throw new RuntimeException("{$this->live}{$suffix} holds unsaved changes. Swap as a user that can write to the live file.");
                }
            }

            return null;
        }

        try {
            $pdo = $this->open($this->live, writable: true);
            $pdo->query('pragma journal_mode = delete')->fetchAll();
            $pdo->exec('begin immediate');

            return $pdo;
        } catch (PDOException $e) {
            throw new RuntimeException("The live file is being written to, or is open in WAL mode: {$e->getMessage()}. Stop those processes, or use a read-only connection for them, and swap again.", previous: $e);
        }
    }

    /**
     * Changes whenever the live file is written to. It is read from the file itself, so
     * it stays the same when the file is copied to another machine.
     */
    private function fingerprint(): string
    {
        clearstatcache();

        if (! is_file($this->live) || filesize($this->live) === 0) {
            return self::NOTHING;
        }

        $tables = $this->open($this->live, writable: false)
            ->query("select count(*) from sqlite_master where name <> '_sqliteai_vector' and name not like 'sqlite_%'");

        if ($tables !== false && (int) $tables->fetchColumn() === 0) {
            return self::NOTHING; // opened once, never used
        }

        $header = (string) file_get_contents($this->live, length: 100);

        $wal = (int) @filesize("{$this->live}-wal");

        // Bytes 24-27 count the writes and 40-43 the schema changes. In WAL mode they lag behind, so
        // the file times count too. But not that of an empty "-wal" file: opening the file makes one.
        return implode('-', [
            filesize($this->live),
            bin2hex(substr($header, 24, 4)),
            bin2hex(substr($header, 40, 4)),
            ...($this->usesWal() ? [filemtime($this->live), $wal, $wal > 0 ? filemtime("{$this->live}-wal") : 0] : []),
        ]);
    }

    /**
     * File times are in whole seconds, and in WAL mode they may be all that shows a write. So let the
     * second of the last write pass, or another write in that same second would go unnoticed.
     */
    private function waitForNewFileTime(): void
    {
        if (! $this->usesWal()) {
            return;
        }

        clearstatcache();
        $written = max(filemtime($this->live), (int) @filemtime("{$this->live}-wal"));
        $wait = $written + 1.05 - microtime(true); // the system's clock for files runs a little behind

        if ($wait > 0) {
            usleep((int) (min($wait, 1.05) * 1e6));
        }
    }

    private function usesWal(): bool
    {
        return is_file($this->live) && file_get_contents($this->live, offset: 18, length: 1) === "\2";
    }

    private function open(string $path, bool $writable, bool $create = false): Sqlite
    {
        $flags = $writable ? Sqlite::OPEN_READWRITE | ($create ? Sqlite::OPEN_CREATE : 0) : Sqlite::OPEN_READONLY;

        return new Sqlite("sqlite:{$path}", options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
            Sqlite::ATTR_OPEN_FLAGS => $flags,
        ]);
    }
}
