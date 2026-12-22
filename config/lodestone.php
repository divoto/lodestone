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

    // Search strategy: 'full' (exact) or 'quantized' (falls back to full if not quantized).
    'search' => 'quantized',
    'quantize' => ['qtype' => 'INT8', 'max_memory' => '30MB'],
    'preload' => false, // true for Octane / long-running workers

    // Bytes of the database file SQLite may memory-map on vector connections. Makes scans faster
    // and uses address space, not RAM. 0 = leave SQLite's default. SQLite caps this near 2 GB.
    'mmap_size' => 2147418112,

    // Index definitions, keyed by name.
    'indexes' => [],
];
