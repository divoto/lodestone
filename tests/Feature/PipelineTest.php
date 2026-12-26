<?php

use Divoto\Lodestone\Ingest\BatchEmbedder;
use Divoto\Lodestone\Ingest\Contracts\Chunker;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Embedders\CallbackEmbedder;
use Divoto\Lodestone\Ingest\Embedders\LaravelAiEmbedder;
use Divoto\Lodestone\Ingest\Embedders\PrecomputedEmbedder;
use Divoto\Lodestone\Ingest\Events\BatchEmbedded;
use Divoto\Lodestone\Ingest\Events\IngestFinished;
use Divoto\Lodestone\Ingest\Events\IngestStarted;
use Divoto\Lodestone\Ingest\IngestRecords;
use Divoto\Lodestone\Ingest\IngestResult;
use Divoto\Lodestone\Ingest\Pipeline;
use Divoto\Lodestone\Ingest\Record;
use Divoto\Lodestone\Ingest\Sinks\DocumentsTable;
use Divoto\Lodestone\Ingest\Sources\CallbackSource;
use Divoto\Lodestone\Ingest\Sources\EloquentSource;
use Divoto\Lodestone\Lodestone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Embeddings;

class Article extends Model
{
    protected $connection = 'plain';

    protected $guarded = [];

    public $timestamps = false;
}

/** Turns text into a repeatable vector and remembers what it was asked. */
class FakeEmbedder implements Embedder
{
    public array $requests = [];

    public function __construct(private string $model = 'fake', private int $dimensions = 8, private int $failures = 0) {}

    public function embed(array $texts): array
    {
        $this->requests[] = $texts;

        if ($this->failures-- > 0) {
            throw new RuntimeException('provider is down');
        }

        return array_map(fn (string $text) => array_map(fn (int $i) => hexdec(substr(md5($text), $i * 2, 2)) - 127.5, range(0, $this->dimensions - 1)), $texts);
    }

    public function texts(): array
    {
        return array_merge(...$this->requests);
    }

    public function model(): string
    {
        return $this->model;
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }
}

class SentenceChunker implements Chunker
{
    public function chunk(Record $record): iterable
    {
        foreach (array_filter(explode('. ', $record->content)) as $n => $sentence) {
            yield $record->chunk($n, $sentence, ['sentence' => $n]);
        }
    }
}

function ingest(array $contents, Embedder $embedder, ?Closure $change = null): IngestResult
{
    $source = CallbackSource::make(function () use ($contents) {
        foreach ($contents as $key => $content) {
            yield $content instanceof Record ? $content : new Record($key, $content);
        }
    });
    $pipeline = Lodestone::ingest($source)->embedUsing($embedder);

    return ($change ? $change($pipeline) : $pipeline)->run();
}

function counts(IngestResult $result): array
{
    return [$result->added, $result->updated, $result->skipped, $result->pruned, $result->failed, $result->embedded];
}

function stored(): Builder
{
    return DB::connection('vectors')->table('documents');
}

beforeEach(function () {
    needsExtension();
    Sleep::fake();
    config([
        'database.connections.vectors' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'database.connections.plain' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'),
    ]);
    $this->embedder = new FakeEmbedder;
});

it('stores new records, ready to search', function () {
    $result = ingest(['a' => 'apple', 'b' => new Record('b', 'banana', ['lang' => 'en'])], $this->embedder);

    expect(counts($result))->toBe([2, 0, 0, 0, 0, 2])
        ->and(stored()->where('metadata->lang', 'en')->value('source_key'))->toBe('b')
        ->and(stored()->orderByVectorDistance('embedding', $this->embedder->embed(['banana'])[0])->limit(1)->value('source_key'))->toBe('b')
        ->and(DB::connection('vectors')->table('vector_meta')->value('embedder'))->toBe('fake');
});

it('embeds only what changed', function () {
    ingest(['a' => 'apple', 'b' => 'banana', 'c' => 'cherry'], $this->embedder);
    $this->embedder->requests = [];

    $result = ingest(['a' => 'apple', 'b' => 'blueberry', 'c' => 'cherry', 'd' => 'date'], $this->embedder);

    expect(counts($result))->toBe([1, 1, 2, 0, 0, 2])
        ->and($this->embedder->texts())->toBe(['blueberry', 'date'])
        ->and(stored()->where('source_key', 'b')->value('content'))->toBe('blueberry');
});

it('updates metadata without embedding again', function () {
    ingest([new Record('a', 'apple', ['lang' => 'en'])], $this->embedder);
    $this->embedder->requests = [];
    $vector = stored()->value('embedding');

    expect(counts(ingest([new Record('a', 'apple', ['lang' => 'fr'])], $this->embedder)))->toBe([0, 1, 0, 0, 0, 0])
        ->and($this->embedder->requests)->toBe([])
        ->and(stored()->where('metadata->lang', 'fr')->value('embedding'))->toBe($vector);
});

it('embeds the same text once, within a run and across runs', function () {
    expect(ingest(['a' => 'same', 'b' => 'same', 'c' => 'other'], $this->embedder)->embedded)->toBe(2)
        ->and(ingest(['moved' => 'same'], $this->embedder)->embedded)->toBe(0)
        ->and(stored()->where('content', 'same')->distinct()->count('embedding'))->toBe(1)
        ->and(stored()->count())->toBe(4);
});

it('re-embeds everything for another model, and refuses another size', function () {
    ingest(['a' => 'apple'], $this->embedder);

    expect(counts(ingest(['a' => 'apple'], new FakeEmbedder('other'))))->toBe([0, 1, 0, 0, 0, 1])
        ->and(fn () => ingest(['a' => 'apple'], new FakeEmbedder('big', 16)))->toThrow(InvalidArgumentException::class, 'stores 8 dimensions, but big makes 16');
});

it('accepts precomputed embeddings and notices when they change', function () {
    $record = fn (float $x) => new Record('a', 'apple', embedding: [$x, 0, 0, 0, 0, 0, 0, 1]);

    expect(counts(ingest([$record(1)], $this->embedder)))->toBe([1, 0, 0, 0, 0, 0])
        ->and(counts(ingest([$record(1)], $this->embedder)))->toBe([0, 0, 1, 0, 0, 0])
        ->and(counts(ingest([$record(2)], $this->embedder)))->toBe([0, 1, 0, 0, 0, 0])
        ->and($this->embedder->requests)->toBe([]);
});

it('removes chunks left behind when a record gets shorter', function () {
    $chunked = fn (Pipeline $pipeline) => $pipeline->chunk(new SentenceChunker);
    ingest(['a' => 'one. two. three', 'ab' => 'four. five'], $this->embedder, $chunked);
    expect(stored()->orderBy('source_key')->pluck('source_key')->all())->toBe(['a#0', 'a#1', 'a#2', 'ab#0', 'ab#1']);

    expect(counts(ingest(['a' => 'one. TWO'], $this->embedder, $chunked)))->toBe([0, 1, 1, 1, 0, 1])
        ->and(stored()->orderBy('source_key')->pluck('source_key')->all())->toBe(['a#0', 'a#1', 'ab#0', 'ab#1'])
        ->and(counts(ingest(['a' => 'one'], $this->embedder)))->toBe([1, 0, 0, 2, 0, 0])
        ->and(stored()->where('source_key', 'like', 'a%')->orderBy('source_key')->pluck('source_key')->all())->toBe(['a', 'ab#0', 'ab#1']);
});

it('prunes only when asked, and never everything by accident', function () {
    $prune = fn (Pipeline $pipeline) => $pipeline->prune();
    ingest(['a' => 'apple', 'b' => 'banana'], $this->embedder);

    ingest(['a' => 'apple'], $this->embedder);
    expect(stored()->count())->toBe(2);

    expect(fn () => ingest([], $this->embedder, $prune))->toThrow(RuntimeException::class, 'returned nothing')
        ->and(fn () => ingest(['a' => 'apple'], $this->embedder, fn ($pipeline) => $pipeline->prune()->limit(1)))->toThrow(InvalidArgumentException::class)
        ->and(stored()->count())->toBe(2)
        ->and(ingest(['a' => 'apple'], $this->embedder, $prune)->pruned)->toBe(1)
        ->and(stored()->pluck('source_key')->all())->toBe(['a']);
});

it('skips blank content', function () {
    ingest(['a' => 'apple'], $this->embedder);

    expect(counts(ingest(['a' => ' ', 'b' => ''], $this->embedder)))->toBe([0, 0, 0, 1, 0, 0])->and(stored()->count())->toBe(0);
});

it('counts a dry run exactly, without embedding or writing', function () {
    $dry = fn (Pipeline $pipeline) => $pipeline->dryRun()->prune()->batch(2);
    $contents = ['a' => 'apple', 'b' => 'same text', 'c' => 'same text', 'd' => 'same text'];

    $planned = ingest($contents, $this->embedder, $dry);
    expect($this->embedder->requests)->toBe([])
        ->and(Schema::connection('vectors')->hasTable('documents'))->toBeFalse()
        ->and($planned->estimatedTokens)->toBe(2 + 3);

    $real = ingest($contents, $this->embedder, fn ($pipeline) => $pipeline->batch(2));
    expect(counts($planned))->toBe(counts($real))
        ->and(counts(ingest(['a' => 'avocado', 'e' => 'egg'], $this->embedder, $dry)))->toBe([1, 1, 0, 3, 0, 2])
        ->and(stored()->count())->toBe(4);
});

it('retries, then carries on without the records that failed', function () {
    $embedder = new FakeEmbedder(failures: 1);
    expect(counts(ingest(['a' => 'apple'], $embedder)))->toBe([1, 0, 0, 0, 0, 1]);
    Sleep::assertSleptTimes(1);

    $embedder = new FakeEmbedder(failures: 4); // the first request and its three retries
    $result = ingest(['b' => 'banana', 'c' => 'cherry'], $embedder, fn ($pipeline) => $pipeline->batch(1));
    expect(counts($result))->toBe([1, 0, 0, 0, 1, 1])->and($result->error)->toBe('provider is down');

    expect(counts(ingest(['b' => 'banana', 'c' => 'cherry'], $embedder)))->toBe([1, 0, 1, 0, 0, 1]);
});

it('stops when the provider stays down', function () {
    $embedder = new FakeEmbedder(failures: 1000);
    $contents = array_combine(range('a', 'z'), range('a', 'z'));

    expect(fn () => ingest($contents, $embedder, fn ($pipeline) => $pipeline->batch(1)))->toThrow(RuntimeException::class, 'provider is down')
        ->and($embedder->requests)->toHaveCount(12);
});

it('batches requests and announces progress', function () {
    Event::fake([IngestStarted::class, BatchEmbedded::class, IngestFinished::class]);
    ingest(array_combine(range('a', 'e'), range('a', 'e')), $this->embedder, fn ($pipeline) => $pipeline->batch(2)->limit(5));

    expect(array_map(count(...), $this->embedder->requests))->toBe([2, 2, 1]);
    Event::assertDispatched(IngestStarted::class, fn ($event) => $event->model === 'fake');
    Event::assertDispatchedTimes(BatchEmbedded::class, 3);
    Event::assertDispatched(IngestFinished::class, fn ($event) => $event->result->added === 5);
});

/** Runs the parallel work here, or fails it, and returns the files that carried the texts. */
function inThisProcess(?Throwable $failure = null): ArrayObject
{
    $files = new ArrayObject;
    Concurrency::shouldReceive('run')->andReturnUsing(function (array $tasks) use ($files, $failure) {
        foreach ($tasks as $task) {
            $files[] = $file = (new ReflectionFunction($task))->getStaticVariables()['file'];
            expect(is_file($file))->toBeTrue();
        }

        return $failure === null ? array_map(fn (Closure $task) => $task(), $tasks) : throw $failure;
    });

    return $files;
}

it('gives the same result in parallel', function () {
    $texts = array_map(fn (int $i) => "text {$i}", range(1, 20));
    $embedder = CallbackEmbedder::make(fn (array $texts) => (new FakeEmbedder)->embed($texts), 'fake', 8);
    $files = inThisProcess();

    expect(counts(ingest(array_combine($texts, $texts), $embedder, fn ($pipeline) => $pipeline->batch(3)->concurrency(4))))->toBe([20, 0, 0, 0, 0, 20])
        ->and(stored()->orderByVectorDistance('embedding', (new FakeEmbedder)->embed(['text 17'])[0])->limit(1)->value('content'))->toBe('text 17')
        ->and($files)->toHaveCount(7)
        ->and(array_filter((array) $files, is_file(...)))->toBe([]);
});

it('works with the concurrency of Laravel', function () {
    config(['concurrency.default' => 'sync']);

    expect((new BatchEmbedder(new FakeEmbedder, 1, 2))->embed(['a', 'b', 'c']))->toEqual([(new FakeEmbedder)->embed(['a', 'b', 'c']), []]);
});

it('reports a batch whose process died', function () {
    $files = inThisProcess(new RuntimeException('process died'));

    expect((new BatchEmbedder(new FakeEmbedder, 1, 2))->embed(['a', 'b']))->toBe([[], ['process died', 'process died']])
        ->and($files)->toHaveCount(2)
        ->and(array_filter((array) $files, is_file(...)))->toBe([]);
});

it('stops for a mistake in the setup, and still cleans up', function () {
    $files = inThisProcess(new InvalidArgumentException('wrong setup'));

    expect(fn () => (new BatchEmbedder(new FakeEmbedder, 1, 2))->embed(['a', 'b']))->toThrow(InvalidArgumentException::class, 'wrong setup')
        ->and(array_filter((array) $files, is_file(...)))->toBe([]);
});

it('does not accept fewer vectors than texts', function () {
    $embedder = CallbackEmbedder::make(fn () => [[1.0, 2.0]], 'short', 2);

    expect(BatchEmbedder::attempt($embedder, ['a', 'b']))->toBe('short returned 1 vectors for 2 texts.');
});

it('fails a queued batch whose texts could not be embedded, so it is tried again', function () {
    $sink = DocumentsTable::make('documents', 'vectors');
    (new IngestRecords(['a' => new Record('a', 'apple')], ['a' => true], new FakeEmbedder(failures: 1000), $sink, 1))->handle();
})->throws(RuntimeException::class, '1 records could not be embedded: provider is down');

it('can send its embedders to other processes', function () {
    $this->app->register(AiServiceProvider::class);
    $callback = CallbackEmbedder::make(static fn (array $texts) => array_map(static fn (string $text) => [strlen($text)], $texts), 'length', 1);
    $copy = unserialize(serialize($callback));

    expect($copy->embed(['four']))->toBe([[4]])->and($copy->model())->toBe('length')->and($copy->dimensions())->toBe(1)
        ->and(unserialize(serialize(LaravelAiEmbedder::make('ollama', 'some-model')))->model())->toBe('ollama:some-model');
});

it('does not mistake keys with a hash sign for chunks', function () {
    ingest(['/docs' => 'page', '/docs#install' => 'section'], $this->embedder);
    ingest(['/docs' => 'page changed'], $this->embedder);
    expect(stored()->orderBy('source_key')->pluck('source_key')->all())->toBe(['/docs', '/docs#install']);
});

it('keeps numeric keys apart from their chunks', function () {
    ingest(['1' => 'one. two', '10' => 'ten'], $this->embedder, fn ($pipeline) => $pipeline->chunk(new SentenceChunker));

    expect(ingest(['1' => 'one. two', '10' => 'ten'], $this->embedder, fn ($pipeline) => $pipeline->chunk(new SentenceChunker))->skipped)->toBe(3);
});

it('keeps numeric keys with their own text', function () {
    ingest(['1' => 'apple', '2' => 'bread', '7' => 'cheese'], $this->embedder);
    $hashes = stored()->pluck('content_hash', 'content');

    foreach ($hashes as $content => $hash) {
        expect($hash)->toBe((new Record('any', $content))->hash($this->embedder->model()));
    }

    expect(stored()->orderBy('source_key')->pluck('content', 'source_key')->all())->toBe([1 => 'apple', 2 => 'bread', 7 => 'cheese'])
        ->and(ingest(['1' => 'apple', '2' => 'bread', '7' => 'cheese'], $this->embedder)->skipped)->toBe(3)
        ->and(ingest(['2' => 'bread', '7' => 'changed'], $this->embedder, fn ($pipeline) => $pipeline->prune()))->toMatchObject(['skipped' => 1, 'updated' => 1, 'pruned' => 1]);
});

it('stops at once when a precomputed embedding is missing', function () {
    ingest(['a' => 'apple'], PrecomputedEmbedder::make('fake', 8));
})->throws(InvalidArgumentException::class, 'only takes precomputed');

it('rejects keys that look like chunks', function () {
    ingest(['page#3' => 'text'], $this->embedder);
})->throws(InvalidArgumentException::class, 'chunk number');

it('reads models from any connection in pages', function () {
    Schema::connection('plain')->create('articles', function (Blueprint $table) {
        $table->id();
        $table->string('body');
    });
    foreach (range(1, 7) as $i) {
        Article::create(['body' => "body {$i}"]);
    }
    $source = EloquentSource::make(Article::where('id', '>', 1), fn (Article $a) => $a->id === 4 ? null : new Record("articles:{$a->id}", $a->body), pageSize: 2);

    expect(Lodestone::ingest($source)->embedUsing($this->embedder)->run()->added)->toBe(5)
        ->and(EloquentSource::make(Article::class, fn (Article $a) => new Record((string) $a->id, $a->body))->records()->count())->toBe(7);
});

it('uses the real laravel/ai package for ingesting and searching', function () {
    $this->app->register(AiServiceProvider::class);
    config(['ai.caching.embeddings.store' => 'array', 'lodestone.embedder' => ['provider' => 'ollama', 'model' => 'nomic-embed-text', 'dimensions' => null]]);
    Embeddings::fake(fn ($prompt) => array_map(fn ($text) => (new FakeEmbedder)->embed([$text])[0], $prompt->inputs));

    expect(app(Embedder::class))->toBeInstanceOf(LaravelAiEmbedder::class)
        ->and(app(Embedder::class)->model())->toBe('ollama:nomic-embed-text')
        ->and(app(Embedder::class)->dimensions())->toBe(8);

    Lodestone::ingest(CallbackSource::make(fn () => [new Record('a', 'apple'), new Record('b', 'banana')]))->run();

    expect(stored()->whereVectorSimilarTo('embedding', 'banana', 0.99)->pluck('source_key')->all())->toBe(['b']);
    Embeddings::assertGenerated(fn ($prompt) => $prompt->model === 'nomic-embed-text' && $prompt->inputs === ['banana']);
});
