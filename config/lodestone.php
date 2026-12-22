<?php

return [
    // Connections that get vector support. Others are untouched.
    'connections' => ['vectors'],

    // 'sqlite-vector' (default) or 'sqlite-vec'.
    'engine' => env('LODESTONE_ENGINE', 'sqlite-vector'),

    // Path to the extension binary. Null = the path vector:install writes to.
    'extension_path' => env('LODESTONE_EXTENSION_PATH'),
    'binary_dir' => storage_path('lodestone'),

    // Defaults for new vector columns.
    'defaults' => ['type' => 'FLOAT32', 'distance' => 'COSINE'],

    // The laravel/ai model for ingesting and for searching by text. Both must use the same one.
    // Null = laravel/ai's own default.
    'embedder' => [
        'provider' => env('LODESTONE_EMBEDDER_PROVIDER'), // 'ollama', 'openai', ...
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
];
