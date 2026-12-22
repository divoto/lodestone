<?php

/*
 * Pins the sqlite-vector behaviour the package design relies on.
 * Needs LODESTONE_EXTENSION_PATH to point at a vector binary.
 */

use Pdo\Sqlite;

const SCAN_JOIN = "select docs.id, vs0_distance from docs
    inner join (select rowid as vs0_rowid, distance as vs0_distance from %s('docs', 'embedding', ?)) as vs0
    on vs0_rowid = docs.rowid %s order by vs0_distance limit 10";

function openVectorDb(string $file, bool $readonly = false): Sqlite
{
    $pdo = new Sqlite("sqlite:{$file}", options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        Sqlite::ATTR_OPEN_FLAGS => $readonly ? Sqlite::OPEN_READONLY : Sqlite::OPEN_READWRITE | Sqlite::OPEN_CREATE,
    ]);
    $pdo->loadExtension((string) getenv('LODESTONE_EXTENSION_PATH'));

    return $pdo;
}

function initVectors(Sqlite $pdo): void
{
    $pdo->exec("select vector_init('docs', 'embedding', 'type=FLOAT32,dimension=8,distance=COSINE')");
}

/** @return array<int, float> id => distance */
function scanVectors(Sqlite $pdo, string $function, string $query, string $where = ''): array
{
    $statement = $pdo->prepare(sprintf(SCAN_JOIN, $function, $where));
    $statement->bindValue(1, $query, PDO::PARAM_LOB);
    $statement->execute();

    return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
}

beforeEach(function () {
    if (! is_file((string) getenv('LODESTONE_EXTENSION_PATH'))) {
        $this->markTestSkipped('Set LODESTONE_EXTENSION_PATH to run extension tests.');
    }

    $this->file = tempnam(sys_get_temp_dir(), 'lodestone');
    $this->pdo = openVectorDb($this->file);
    $this->pdo->exec('create table docs (id integer primary key, tenant int, distance int, embedding blob)');

    $this->pdo->beginTransaction(); // one fsync instead of 200
    mt_srand(1);
    $insert = $this->pdo->prepare('insert into docs values (?, ?, 50, ?)');
    foreach (range(1, 200) as $id) {
        $this->vectors[$id] = array_map(fn () => mt_rand() / mt_getrandmax() * 2 - 1, range(1, 8));
        $insert->bindValue(1, $id, PDO::PARAM_INT);
        $insert->bindValue(2, $id % 4, PDO::PARAM_INT);
        $insert->bindValue(3, pack('g*', ...$this->vectors[$id]), PDO::PARAM_LOB);
        $insert->execute();
    }
    $this->pdo->commit();
    initVectors($this->pdo);

    $this->query = pack('g*', ...$this->vectors[7]);
    $norm = fn (array $v) => sqrt(array_sum(array_map(fn ($x) => $x * $x, $v)));
    foreach ($this->vectors as $id => $vector) {
        $dot = array_sum(array_map(fn ($a, $b) => $a * $b, $this->vectors[7], $vector));
        $this->exact[$id] = 1 - $dot / ($norm($this->vectors[7]) * $norm($vector));
    }
    asort($this->exact);
});

afterEach(function () {
    if (isset($this->file)) {
        unset($this->pdo);
        @unlink($this->file);
    }
});

it('stores a LOB binding as a float32 blob', function () {
    [$type, $bytes] = $this->pdo->query('select typeof(embedding), embedding from docs where id = 1')->fetch(PDO::FETCH_NUM);

    expect($type)->toBe('blob')->and($bytes)->toBe(pack('g*', ...$this->vectors[1]));
});

it('returns exactly one minus cosine similarity', function () {
    $result = scanVectors($this->pdo, 'vector_full_scan', $this->query);

    expect(array_keys($result))->toBe(array_slice(array_keys($this->exact), 0, 10));
    foreach ($result as $id => $distance) {
        expect($distance)->toEqualWithDelta($this->exact[$id], 1e-6);
    }
});

it('applies filters to the whole scan, even on a column called distance', function () {
    $result = scanVectors($this->pdo, 'vector_full_scan', $this->query, 'where tenant = 3 and distance = 50');
    $expected = array_filter($this->exact, fn ($id) => $id % 4 === 3, ARRAY_FILTER_USE_KEY);

    expect(array_keys($result))->toBe(array_slice(array_keys($expected), 0, 10));
});

it('scans on a read-only connection, quantized and not', function () {
    $this->pdo->query("select vector_quantize('docs', 'embedding', 'qtype=INT8')")->fetchAll();
    $readonly = openVectorDb($this->file, readonly: true);
    initVectors($readonly);

    $full = scanVectors($readonly, 'vector_full_scan', $this->query);
    $quantized = scanVectors($readonly, 'vector_quantize_scan', $this->query);

    expect(array_key_first($full))->toBe(7)
        ->and(array_key_first($quantized))->toBe(7)
        ->and(count(array_intersect_key($full, $quantized)))->toBeGreaterThanOrEqual(9);
});
