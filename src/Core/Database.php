<?php
declare(strict_types=1);
namespace App\Core;
use PDO;
final class Database {
    private static ?PDO $connection = null;
    public static function connection(): PDO {
        return self::$connection ??= new PDO(
            'mysql:host=' . config('DB_HOST', 'localhost') . ';port=' . (int) config('DB_PORT', 3306) . ';dbname=' . config('DB_NAME') . ';charset=utf8mb4',
            (string) config('DB_USER'), (string) config('DB_PASS'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
    }
    public static function query(string $sql, array $params = []): \PDOStatement {
        $statement = self::connection()->prepare($sql); $statement->execute($params); return $statement;
    }
}
