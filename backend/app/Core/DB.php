<?php
declare(strict_types=1);
namespace App\Core;

use PDO;

final class DB
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (!self::$pdo) {
            $c = Config::get('db');
            self::$pdo = new PDO("mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            self::$pdo->exec("SET time_zone='+00:00', sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,ERROR_FOR_DIVISION_BY_ZERO'");
        }
        return self::$pdo;
    }

    private static function run(string $sql, array $p): \PDOStatement
    {
        $s = self::pdo()->prepare($sql);
        $s->execute(array_map(fn($v) => is_bool($v) ? (int) $v : $v, $p));
        return $s;
    }

    public static function all(string $sql, array $p = []): array { return self::run($sql, $p)->fetchAll(); }
    public static function one(string $sql, array $p = []): ?array { return self::run($sql, $p)->fetch() ?: null; }
    public static function val(string $sql, array $p = []): mixed { $v = self::run($sql, $p)->fetchColumn(); return $v === false ? null : $v; }
    public static function exec(string $sql, array $p = []): int { return self::run($sql, $p)->rowCount(); }
    public static function col(string $sql, array $p = []): array { return self::run($sql, $p)->fetchAll(PDO::FETCH_COLUMN); }

    /** Table and column names must come from code, never from request input. */
    public static function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        self::run("INSERT INTO $table (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($row));
        return (int) self::pdo()->lastInsertId();
    }

    /** Null when the row violates a unique key. Other errors still throw. */
    public static function tryInsert(string $table, array $row): ?int
    {
        try {
            return self::insert($table, $row);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) return null;
            throw $e;
        }
    }

    public static function update(string $table, array $set, string $where, array $p): int
    {
        return self::exec("UPDATE $table SET " . implode(',', array_map(fn($c) => "$c=?", array_keys($set))) . " WHERE $where", [...array_values($set), ...$p]);
    }

    public static function tx(callable $fn): mixed
    {
        if (self::pdo()->inTransaction()) return $fn();
        self::pdo()->beginTransaction();
        try {
            $r = $fn();
            self::pdo()->commit();
            return $r;
        } catch (\Throwable $e) {
            if (self::pdo()->inTransaction()) self::pdo()->rollBack();
            throw $e;
        }
    }

    public static function in(array $v): string { return implode(',', array_fill(0, count($v), '?')); }
}
