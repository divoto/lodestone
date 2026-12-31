<?php

use Codewithkyrian\Transformers\Pipelines\LoadedModel;
use Codewithkyrian\Transformers\Transformers;
use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Embedders\LaravelAiEmbedder;
use Divoto\Lodestone\Ingest\Embedders\TransformersEmbedder;
use Divoto\Lodestone\Support\PackedVector;
use Laravel\Ai\AiServiceProvider;
use Laravel\SerializableClosure\SerializableClosure;
use Symfony\Component\Process\Process;

it('asks for its package when that is missing', function () {
    TransformersEmbedder::make()->embed(['x']);
})->skip(class_exists(Transformers::class), 'The package is installed.')->throws(LogicException::class, 'composer require codewithkyrian/transformers');

it('loads the model once in each process', function () {
    class_exists(Transformers::class) ?: require __DIR__.'/../Fixtures/transformers.php';
    config(['lodestone.binary_dir' => '/binaries']);
    Transformers::$calls = [];
    $embedder = TransformersEmbedder::make('some/model');

    expect($embedder->model())->toBe('transformers:some/model')
        ->and($embedder->dimensions())->toBe(3)
        ->and($embedder->embed(['four', 'a']))->toBe([[4, 1.0, 0.0], [1, 1.0, 0.0]])
        ->and(Transformers::$calls)->toBe(['/binaries/models', ['feature-extraction', 'some/model']]);

    $copy = unserialize(serialize($embedder));
    expect($copy->dimensions())->toBe(3)->and(Transformers::$calls)->toHaveCount(2)
        ->and($copy->embed(['ab']))->toBe([[2, 1.0, 0.0]])
        ->and(TransformersEmbedder::make('some/model')->embed(['abc']))->toBe([[3, 1.0, 0.0]])
        ->and(Transformers::$calls)->toHaveCount(2);

    TransformersEmbedder::make('other/model')->embed(['x']);
    expect(Transformers::$calls)->toHaveCount(4);
});

it('never copies a loaded model into the closures of parallel runs', function () {
    class_exists(Transformers::class) ?: require __DIR__.'/../Fixtures/transformers.php';
    $embedder = TransformersEmbedder::make('copied/model', null, '/mine');
    $embedder->embed(['x']);
    LoadedModel::$destroyed = 0;

    $copy = unserialize(serialize(new SerializableClosure(static fn () => $embedder->model())));
    gc_collect_cycles();

    expect($copy())->toBe('transformers:copied/model')->and(LoadedModel::$destroyed)->toBe(0);
});

it('says so when PHP may not use FFI', function () {
    $code = 'require $argv[1]; require $argv[2]; Divoto\\Lodestone\\Ingest\\Embedders\\TransformersEmbedder::make("some/model", 3, "/mine")->embed(["x"]);';
    $process = new Process([PHP_BINARY, '-d', 'ffi.enable=false', '-d', 'display_errors=1', '-r', $code, __DIR__.'/../../vendor/autoload.php', __DIR__.'/../Fixtures/transformers.php']);
    $process->run();

    expect($process->getOutput().$process->getErrorOutput())->toContain('PHP may not use FFI here')->toContain('ffi.enable=true');
})->skip(! extension_loaded('ffi'), 'The ffi extension is not loaded.');

it('is made from the config, and embeds what you search for', function () {
    class_exists(Transformers::class) ?: require __DIR__.'/../Fixtures/transformers.php';
    config(['lodestone.embedder.driver' => 'transformers']);
    expect(app(Embedder::class)->model())->toBe('transformers:Xenova/all-MiniLM-L6-v2');

    config(['lodestone.embedder.model' => 'some/model', 'lodestone.embedder.dimensions' => 12]);
    expect(app(Embedder::class))->toBeInstanceOf(TransformersEmbedder::class)
        ->and(app(Embedder::class)->model())->toBe('transformers:some/model')
        ->and(app(Embedder::class)->dimensions())->toBe(12);

    $connection = new VectorSqliteConnection(new PDO('sqlite::memory:'));
    $query = $connection->query()->from('documents')->orderByVectorDistance('embedding', 'four');
    expect($query->getBindings()[0])->toEqual(PackedVector::from([4.0, 1.0, 0.0]));
});

it('uses laravel/ai without a driver, and refuses an unknown one', function () {
    config(['lodestone.embedder' => ['provider' => 'ollama', 'model' => 'some-model', 'dimensions' => 3]]);
    app()->register(AiServiceProvider::class);
    expect(app(Embedder::class))->toBeInstanceOf(LaravelAiEmbedder::class);

    config(['lodestone.embedder.driver' => 'nope']);
    app(Embedder::class);
})->throws(InvalidArgumentException::class, 'The embedder driver [nope] does not exist');

it('keeps the model where you say, and trusts the dimensions you give', function () {
    class_exists(Transformers::class) ?: require __DIR__.'/../Fixtures/transformers.php';
    Transformers::$calls = [];
    $embedder = TransformersEmbedder::make('some/model', 384, '/mine');

    expect($embedder->dimensions())->toBe(384)->and(Transformers::$calls)->toBe([]);
    $embedder->embed(['x']);
    expect(Transformers::$calls[0])->toBe('/mine');
});
