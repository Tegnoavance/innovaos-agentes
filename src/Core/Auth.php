<?php
declare(strict_types=1);
namespace App\Core;
final class Auth {
    public static function user(): ?array {
        if (empty($_SESSION['user_id'])) { return null; }
        return Database::query('SELECT id, email, name FROM users WHERE id = ? AND is_active = 1', [$_SESSION['user_id']])->fetch() ?: null;
    }
    public static function requireUser(): array {
        $user = self::user(); if (!$user) { redirect('login'); } return $user;
    }
    public static function businesses(): array {
        return Database::query('SELECT * FROM businesses WHERE owner_user_id = ? ORDER BY id', [self::requireUser()['id']])->fetchAll();
    }
    public static function business(): array {
        $all = self::businesses();
        foreach ($all as $business) { if ((int) $business['id'] === (int) ($_SESSION['business_id'] ?? 0)) { return $business; } }
        if (!$all) { throw new \RuntimeException('No hay un negocio disponible para este usuario.'); }
        $_SESSION['business_id'] = $all[0]['id']; return $all[0];
    }
}
