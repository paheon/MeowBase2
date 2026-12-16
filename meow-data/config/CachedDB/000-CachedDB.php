<?php
/**
 * 000-CachedDB.php - CachedDB configuration (merged into Config::$data['CachedDB'])
 *
 * Named connection presets used by CachedDBFactory. localDB defaults to CSV
 * files under the db path. mysql and pgsql entries supply Medoo-style SQL settings
 * (server, database, credentials, prefix, charset). Application code typically
 * selects one named connection from this map rather than constructing engines
 * by hand.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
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