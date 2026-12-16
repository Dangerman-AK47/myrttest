<?php

declare(strict_types=1);

final class Database
{
    /**
     * Create a PDO MySQL connection using configured environment variables.
     */
    public static function connect(): PDO
    {
        $host = EnvLoader::get('DB_HOST', '127.0.0.1');
        $port = EnvLoader::get('DB_PORT', '3306');
        $name = EnvLoader::get('DB_NAME');
        $user = EnvLoader::get('DB_USER');
        $pass = EnvLoader::get('DB_PASS', '');
        $charset = EnvLoader::get('DB_CHARSET', 'utf8mb4');

        if ($name === null || $name === '' || $user === null || $user === '') {
            throw new RuntimeException('Database configuration is missing (DB_NAME / DB_USER).');
        }

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $name, $charset);

        return new PDO($dsn, $user, (string) $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
