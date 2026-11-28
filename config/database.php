<?php

// Only the SQLite connection is customised; every other value comes from the framework defaults.
// IMMEDIATE transactions take the write lock at BEGIN, so concurrent approvals and payments queue
// behind each other instead of failing with "database is locked". PostgreSQL relies on row locks.
return [
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'prefix_indexes' => null,
            'mask_bindings_in_exception_messages' => env('DB_MASK_BINDINGS', true),
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => (int) env('DB_BUSY_TIMEOUT', 10000),
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => env('DB_SQLITE_TRANSACTION_MODE', 'IMMEDIATE'),
            'pragmas' => [],
        ],
    ],
];
