<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/config.php';
use App\Core\Auth;
use App\Controllers\AppController;
ini_set('display_errors', '0');
ini_set('session.use_strict_mode', '1');
session_name('innovaos_session');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => (bool) config('SESSION_SECURE', true), 'httponly' => true, 'samesite' => 'Lax']);
session_start();
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > 3600) { $_SESSION = []; session_regenerate_id(true); }
$_SESSION['last_activity'] = time();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$prefix = rtrim(parse_url((string) config('APP_URL', ''), PHP_URL_PATH) ?: '', '/');
if ($prefix && str_starts_with($path, $prefix . '/')) { $path = substr($path, strlen($prefix)); }
$path = trim($path, '/');
if (!is_file(BASE_PATH . '/config/env.php')) {
    http_response_code(503); exit('InnovaOS requiere configuración. Sigue README.md para crear config/env.php, importar la migración y habilitar el administrador.');
}
try {
    if (preg_match('~^api/webhooks/crm/([1-9][0-9]{0,17})/(whatsapp_crm|business_crm)$~D', $path, $matches)) {
        (new \App\Controllers\CrmController())->webhook((int)$matches[1],$matches[2]);
    }
    if (preg_match('~^nota/([a-f0-9]{40})$~D', $path, $matches)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') { header('Allow: GET'); http_response_code(405); exit('Método no permitido.'); }
        (new \App\Controllers\NewsController())->show($matches[1]); exit;
    }
    $controller = new AppController(); $method = $_SERVER['REQUEST_METHOD'];
    $routes = [
        '' => ['GET'], 'login' => ['GET','POST'], 'logout' => ['POST'],
        'orquestador' => ['GET','POST'], 'business' => ['POST'], 'agents' => ['GET'], 'agent' => ['POST'],
        'approvals' => ['GET'], 'approval' => ['POST'], 'onboarding' => ['GET','POST'],
        'noticias' => ['GET','POST'],
        'seo' => ['GET','POST'],
        'parrilla' => ['GET','POST'],
        'diseno' => ['GET','POST'],
        'email' => ['GET','POST'],
        'estrategia' => ['GET','POST'],
        'copywriting' => ['GET','POST'],
        'ads' => ['GET','POST'],
        'crm' => ['GET','POST'],
        'analitica' => ['GET','POST'],
        'crm/integraciones' => ['GET','POST'],
    ];
    if (!isset($routes[$path])) { http_response_code(404); exit('Página no encontrada.'); }
    if (!in_array($method, $routes[$path], true)) { header('Allow: ' . implode(', ', $routes[$path])); http_response_code(405); exit('Método no permitido.'); }
    if ($path !== 'login') { Auth::requireUser(); }
    match ($path) {
        'analitica' => (new \App\Controllers\AnalyticsController())->index(),
        'crm' => (new \App\Controllers\CrmController())->index(),
        'crm/integraciones' => (new \App\Controllers\CrmController())->integrations(),
        'ads' => (new \App\Controllers\AdsController())->index(),
        'copywriting' => (new \App\Controllers\CopywritingController())->index(),
        'estrategia' => (new \App\Controllers\StrategyController())->index(),
        'email' => (new \App\Controllers\EmailController())->index(),
        'diseno' => (new \App\Controllers\MediaDesignerController())->index(),
        'parrilla' => (new \App\Controllers\SocialGridController())->index(),
        'seo' => (new \App\Controllers\SeoController())->index(),
        'noticias' => (new \App\Controllers\NewsController())->index(),
        'orquestador' => $controller->orchestrator(), 'login' => $controller->login(), 'logout' => $controller->logout(),
        'business' => $controller->business(), 'agent' => $controller->agent(),
        'approval' => $controller->approval(), 'onboarding' => $controller->onboarding(),
        default => $controller->dashboard($path ?: 'dashboard'),
    };
} catch (\Throwable $error) {
    if ($error instanceof \PDOException || $error instanceof \Error) {
        $id = bin2hex(random_bytes(6)); error_log(gmdate('c') . ' [' . $id . '] ' . get_class($error) . ' code=' . $error->getCode() . PHP_EOL, 3, BASE_PATH . '/storage/logs/app.log');
        $message = 'No fue posible completar la operación. Revisa la configuración o consulta el registro ' . $id . '.';
    } else { $message = $error->getMessage(); }
    http_response_code(400);
    echo '<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>InnovaOS · Aviso</title><body style="font:18px system-ui;max-width:650px;margin:10vh auto;padding:24px"><h1>Revisa este detalle</h1><p>' . e($message) . '</p><a href="' . e(url('')) . '">Volver a Inicio</a></body></html>';
}
