<?php
/**
 * CachedDB configuration (merged into Config::$data['CachedDB']).
 *
 * type: csv | mysql | pgsql
 *
 * - csv: CSV file
 * - mysql: MySQL database
 * - pgsql: PostgreSQL database
 */
return [
    "localDB" => [
        'type'      => 'csv',
        'path'      => MEOWBASE_CONFIG_PATH.'/db',
        'prefix'    => 'meow_',
    ],
    'mysql' => [
        'type' => 'mysql',
        'database' => 'mysqldb',
        'server' => 'localhost',
        'username' => 'mysqluser',
        'password' => 'abcDEF1234',
        'prefix' => 'meow_',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_general_ci',
        'port' => 3306,
    ],
    'pgsql' => [
        'type' => 'pgsql',
        'database' => 'pgsqldb',
        'server' => 'localhost',
        'username' => 'pgsqluser',
        'password' => '1234DEFabc',
        'prefix' => 'meow_',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_general_ci',
        'port' => 5432,
    ],
];