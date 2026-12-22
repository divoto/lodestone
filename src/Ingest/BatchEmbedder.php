<?php

namespace Divoto\Lodestone\Ingest;

use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Illuminate\Support\Facades\Concurrency;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Sends texts in batches, with retries, and several at a time when asked. */
final readonly class BatchEmbedder
{
    public function __construct(private Embedder $embedder, private int $batch = 64, private int $concurrency = 1) {}

    /**
     * @param  list<string>  $texts
     * @return array{array<int, array<int, float>>, array<int, string>} vectors and errors, both by text index
     */
    public function embed(array $texts): array
    {
        $batches = array_chunk($texts, $this->batch, preserve_keys: true);
        $results = $this->concurrency > 1 && count($batches) > 1
            ? $this->inParallel($batches)
            : array_map(fn (array $batch) => self::attempt($this->embedder, array_values($batch)), $batches);

        [$vectors, $errors] = [[], []];

        foreach ($batches as $number => $batch) {
            foreach (array_keys($batch) as $position => $index) {
                if (is_string($results[$number])) {
                    $errors[$index] = $results[$number];
                } else {
                    $vectors[$index] = $results[$number][$position];
                }
            }
        }

        return [$vectors, $errors];
    }

    /**
     * Laravel hands work to its processes in an environment variable, which Linux caps
     * at 128 KB. A batch of long texts is larger, so the texts travel in files.
     *
     * @param  array<int, array<int, string>>  $batches
     * @return array<int, array<int, array<int, float>>|string>
     */
    private function inParallel(array $batches): array
    {
        $embedder = $this->embedder;
        $results = $files = [];

        try {
            foreach (array_chunk($batches, $this->concurrency, preserve_keys: true) as $group) {
                $tasks = [];

                foreach ($group as $number => $batch) {
                    $file = $files[] = (string) tempnam(sys_get_temp_dir(), 'lodestone');
                    file_put_contents($file, json_encode(array_values($batch), JSON_THROW_ON_ERROR));
                    $tasks[$number] = static fn () => BatchEmbedder::attempt($embedder, json_decode((string) file_get_contents($file), true));
                }

                try {
                    $results += Concurrency::run($tasks, 600);
                } catch (Throwable $e) {
                    if ($e instanceof InvalidArgumentException) {
                        throw $e;
                    }

                    $results += array_fill_keys(array_keys($group), $e->getMessage());
                }
            }
        } finally {
            array_map(unlink(...), $files);
        }

        return $results;
    }

    /**
     * @internal Public because it runs in other processes.
     *
     * @param  list<string>  $texts
     * @return array<int, array<int, float>>|string the vectors, or why it failed
     */
    public static function attempt(Embedder $embedder, array $texts): array|string
    {
        try {
            return retry([500, 2000, 8000], function () use ($embedder, $texts) {
                $vectors = array_values($embedder->embed($texts));

                if (count($vectors) !== count($texts)) {
                    throw new RuntimeException("{$embedder->model()} returned ".count($vectors).' vectors for '.count($texts).' texts.');
                }

                return $vectors;
            }, when: fn (Throwable $e) => ! $e instanceof InvalidArgumentException);
        } catch (InvalidArgumentException $e) {
            throw $e; // a mistake in the setup, which no other batch will survive either
        } catch (Throwable $e) {
            return $e->getMessage() ?: $e::class;
        }
    }
}
