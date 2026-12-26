<?php

/**
 * Measures searches through Laravel, including loading the rows.
 *
 *   LODESTONE_EXTENSION_PATH=/path/to/vector.so php benchmarks/run.php 10000 100000
 *   (--build only creates the files, --dir=PATH says where they go)
 *
 * The vectors are random, 768 dimensions. Speed does not depend on their contents.
 */

use Divoto\Lodestone\LodestoneServiceProvider;
use Divoto\Lodestone\Query\VectorBuilder;
use Divoto\Lodestone\Registry\VectorColumns;
use Divoto\Lodestone\Support\PackedVector;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

const DIMENSIONS = 768;
const SEARCHES = 30;

$options = getopt('', ['build', 'dir:'], $rest);
$sizes = array_map(intval(...), array_slice($argv, $rest)) ?: [10_000, 100_000];
$folder = $options['dir'] ?? sys_get_temp_dir().'/lodestone-benchmark';
@mkdir($folder, recursive: true);

Application::create(options: ['extra' => ['providers' => [LodestoneServiceProvider::class]]]);
config(['lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH') ?: null]);
mt_srand(1);
$pool = pack('g*', ...array_map(fn () => mt_rand() / mt_getrandmax() - 0.5, range(1, 1_000_000)));
$vector = fn () => PackedVector::fromBytes(substr($pool, 4 * mt_rand(0, 1_000_000 - DIMENSIONS), 4 * DIMENSIONS));

function open(string $file): void
{
    config(['database.connections.vectors' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
    DB::purge('vectors');
}

function build(string $file, int $size, Closure $vector): void
{
    touch("{$file}.tmp");
    open("{$file}.tmp");
    $connection = DB::connection('vectors');
    Schema::connection('vectors')->create('documents', function (Blueprint $table) {
        $table->id();
        $table->integer('tenant');
        $table->text('content');
        $table->vector('embedding', DIMENSIONS);
    });

    foreach (array_chunk(range(1, $size), 5000) as $ids) {
        $connection->transaction(function () use ($connection, $ids, $vector) {
            foreach (array_chunk($ids, 200) as $some) {
                $connection->table('documents')->insert(array_map(fn (int $id) => [
                    'id' => $id, 'tenant' => $id % 10, 'content' => "Text number {$id}", 'embedding' => $vector(),
                ], $some));
            }
        });
    }

    $columns = app(VectorColumns::class);
    $columns->quantize($connection->getPdo(), $columns->all($connection->getPdo())[0]);
    DB::purge('vectors');
    rename("{$file}.tmp", $file);
}

/** @return array{float, list<list<int>>} median milliseconds, and the ids found */
function measure(string $search, bool $preload, Closure $change, array $queries, bool $reconnect = false): array
{
    config(['lodestone.search' => $search, 'lodestone.preload' => $preload]);
    DB::purge('vectors');
    $times = $found = [];

    foreach ([$queries[0], $queries[0], ...$queries] as $query) { // two to warm up
        $reconnect && DB::purge('vectors');
        $started = hrtime(true);
        /** @var VectorBuilder $builder */
        $builder = DB::connection('vectors')->table('documents')->select(['id', 'content']);
        $found[] = $change($builder->orderByVectorDistance('embedding', $query)->limit(10))->pluck('id')->all();
        $times[] = (hrtime(true) - $started) / 1e6;
    }

    $times = array_slice($times, 2);
    sort($times);

    return [$times[intdiv(count($times), 2)], array_slice($found, 2)];
}

foreach ($sizes as $size) {
    $file = "{$folder}/{$size}.sqlite";
    $started = microtime(true);

    if (! is_file($file)) {
        build($file, $size, $vector);
        fprintf(STDERR, "Built %s rows in %.1f s\n", number_format($size), microtime(true) - $started);
    }

    if (isset($options['build'])) {
        continue;
    }

    open($file);
    $queries = array_map(fn () => $vector()->toArray(), range(1, SEARCHES));
    $all = fn (Builder $query) => $query;
    $filtered = fn (Builder $query) => $query->where('tenant', 3);

    [$full, $exact] = measure('full', false, $all, $queries);
    [$fast, $close] = measure('quantized', false, $all, $queries);
    [$preloaded] = measure('quantized', true, $all, $queries);
    [$fullFiltered] = measure('full', false, $filtered, $queries);
    [$fastFiltered] = measure('quantized', false, $filtered, $queries);
    [$newConnection] = measure('quantized', false, $all, $queries, reconnect: true);
    $same = array_sum(array_map(fn (array $a, array $b) => count(array_intersect($a, $b)), $exact, $close)) / count($exact);

    printf(
        "%s rows, %d MB: full %.1f | quantized %.1f | preloaded %.1f | filtered full %.1f | filtered quantized %.1f | new connection each time %.1f ms | %.1f of the exact top 10\n",
        number_format($size), filesize($file) / 1e6, $full, $fast, $preloaded, $fullFiltered, $fastFiltered, $newConnection, $same,
    );
}
