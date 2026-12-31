<?php

return [
    // Connections that get vector support. Others are untouched.
    'connections' => ['vectors'],

    // The only engine so far.
    'engine' => env('LODESTONE_ENGINE', 'sqlite-vector'),

    // Path to the extension binary. Null = the path vector:install writes to.
    'extension_path' => env('LODESTONE_EXTENSION_PATH'),
    'binary_dir' => storage_path('lodestone'),

    // Defaults for new vector columns.
    'defaults' => ['type' => 'FLOAT32', 'distance' => 'COSINE'],

    // The model for ingesting and for searching by text. Both must use the same one.
    // 'laravel-ai' asks a provider. 'transformers' runs the model inside PHP, without a server or internet.
    // Null = the default of that driver.
    'embedder' => [
        'driver' => env('LODESTONE_EMBEDDER_DRIVER', 'laravel-ai'),
        'provider' => env('LODESTONE_EMBEDDER_PROVIDER'), // For laravel-ai: 'ollama', 'openai', ...
        'model' => env('LODESTONE_EMBEDDER_MODEL'),
        'dimensions' => null,
    ],

    // Search strategy: 'full' (exact) or 'quantized' (falls back to full if not quantized).
    'search' => 'quantized',
    'quantize' => ['qtype' => 'INT8', 'max_memory' => '30MB'],

    // Keep quantized data in memory, loaded by the first search of each connection. For Octane and
    // other long-running workers. Under PHP-FPM every request would load it again.
    'preload' => false,

    // Bytes of the database file SQLite may memory-map on vector connections. Makes scans faster
    // and uses address space, not RAM. 0 = leave SQLite's default. SQLite caps this near 2 GB.
    'mmap_size' => 2147418112,

    // Index definitions: 'help' => App\VectorIndexes\HelpCentre::class, for vector:build help.
    'indexes' => [],

    // The chat component: <x-lodestone::chat index="help" />. Off as long as no index is listed.
    'chat' => [
        // What visitors may search, by name. Everything in these indexes can be read by whoever gets past the middleware.
        'indexes' => [],
        'middleware' => ['web', 'throttle:30,1'], // Add 'auth' for signed-in users only.
        'path' => 'lodestone-chat',
        'results' => 3,
        'min_similarity' => null, // From 0 to 1, for cosine distance. Hides weaker matches. What is weak depends on the model.
    ],
];
