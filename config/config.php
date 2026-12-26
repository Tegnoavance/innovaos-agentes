<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = BASE_PATH . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) { require $file; }
    }
});
$envFile = __DIR__ . '/env.php';
$GLOBALS['config'] = is_file($envFile) ? require $envFile : [];
date_default_timezone_set('UTC');
function config(string $key, mixed $default = null): mixed { return $GLOBALS['config'][$key] ?? $default; }
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $path = ''): string { return rtrim((string) config('APP_URL', ''), '/') . '/' . ltrim($path, '/'); }
function redirect(string $path): never { header('Location: ' . url($path)); exit; }
function csrf(): string {
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    return '<input type="hidden" name="_csrf" value="' . e($_SESSION['csrf']) . '">';
}
function verify_csrf(): void {
    if (empty($_SESSION['csrf']) || !is_string($_POST['_csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['_csrf'])) {
        http_response_code(419); exit('La sesión del formulario venció. Recarga la página.');
    }
}
