<?php

use Codewithkyrian\Transformers\Transformers;
use Divoto\Lodestone\Ingest\Embedders\TransformersEmbedder;

it('asks for its package when that is missing', function () {
    TransformersEmbedder::make()->embed(['x']);
})->skip(class_exists(Transformers::class), 'The package is installed.')->throws(LogicException::class, 'composer require codewithkyrian/transformers');

it('loads the model once, and again only in another process', function () {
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
        ->and($copy->embed(['ab']))->toBe([[2, 1.0, 0.0]])->and(Transformers::$calls)->toHaveCount(4);
});

it('keeps the model where you say, and trusts the dimensions you give', function () {
    class_exists(Transformers::class) ?: require __DIR__.'/../Fixtures/transformers.php';
    Transformers::$calls = [];
    $embedder = TransformersEmbedder::make('some/model', 384, '/mine');

    expect($embedder->dimensions())->toBe(384)->and(Transformers::$calls)->toBe([]);
    $embedder->embed(['x']);
    expect(Transformers::$calls[0])->toBe('/mine');
});
