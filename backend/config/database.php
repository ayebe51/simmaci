<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    */

    'default' => env('DB_CONNECTION', 'pgsql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'db'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'sim_maarif'),
            // When DB_APP_USERNAME/DB_APP_PASSWORD are set (P0.3 Step 2), runtime uses
            // the least-privilege NOSUPERUSER NOBYPASSRLS role (simmaci_app), while
            // migrations & backup continue using schema-owner DB_USERNAME (sim_user).
            'username' => env('DB_APP_USERNAME') ?: env('DB_USERNAME', 'sim_user'),
            'password' => env('DB_APP_PASSWORD') ?: env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
            'options' => [
                // Persistent connections must remain FALSE to prevent stale TCP sockets and session leakage after idle
                PDO::ATTR_PERSISTENT => false,
                // Fail-fast connect timeout (seconds)
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ],
        ],

        // Dedicated schema-owner connection for running migrations when runtime DB_APP_USERNAME
        // uses the least-privilege non-superuser role (simmaci_app) under P0.3 Fail-Closed RLS.
        'pgsql_migration' => [
            'driver' => 'pgsql',
            'url' => env('DB_MIGRATION_URL', env('DB_URL')),
            'host' => env('DB_HOST', 'db'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'sim_maarif'),
            'username' => env('DB_MIGRATION_USERNAME') ?: env('DB_USERNAME', 'sim_user'),
            'password' => env('DB_MIGRATION_PASSWORD') ?: env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
            'options' => [
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ],
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => 'yes',
            // 'trust_server_certificate' => 'yes',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    */

    'redis' => [

        // phpredis PHP extension — faster than predis
        // IMPORTANT: Do NOT add options.cluster here for standalone Redis.
        // cluster='redis' enables Redis Cluster protocol which breaks password auth on standalone servers.
        'client' => env('REDIS_CLIENT', 'phpredis'),

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            // Never hardcode fallback passwords in config; normalize empty string to null.
            // Production environments MUST supply REDIS_PASSWORD via Coolify / Docker Compose.
            'password' => env('REDIS_PASSWORD') ?: null,
            'port' => env('REDIS_PORT', '6379'),
            // Database index 0 for sessions and general use
            'database' => '0',
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD') ?: null,
            'port' => env('REDIS_PORT', '6379'),
            // Database index 1 dedicated for cache to avoid key collisions with sessions
            'database' => '1',
        ],

        'queue' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD') ?: null,
            'port' => env('REDIS_PORT', '6379'),
            // Database index 2 dedicated for queues to prevent key collisions
            'database' => env('REDIS_QUEUE_DB', '2'),
        ],

    ],

];
