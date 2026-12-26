<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo consola.'); }
require dirname(__DIR__) . '/config/config.php';
use App\Core\Database;
use App\Agents\AgentRegistry;
use App\Services\{IntegrationService, KnowledgeService};
if (($argv[1] ?? '') === '--set-admin-password') {
    if (!is_file(BASE_PATH . '/config/env.php')) { fwrite(STDERR, "Configura config/env.php primero.\n"); exit(1); }
    fwrite(STDOUT, "Correo del administrador [admin@innovasistems.local]: "); $email = trim((string) fgets(STDIN)) ?: 'admin@innovasistems.local';
    fwrite(STDOUT, "Nueva contraseña (mínimo 12 caracteres; entrada visible en esta consola): "); $password = rtrim((string) fgets(STDIN), "\r\n");
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190 || strlen($password) < 12 || strlen($password) > 72) { fwrite(STDERR, "Correo inválido o contraseña fuera de 12–72 bytes.\n"); exit(1); }
    Database::query('UPDATE users SET email = ?, password_hash = ?, failed_logins = 0, locked_until = NULL WHERE id = 1', [$email, password_hash($password, PASSWORD_DEFAULT)]);
    fwrite(STDOUT, "Administrador actualizado.\n"); exit;
}
// flock protege cron locales; GET_LOCK protege también ejecuciones desde otra ubicación.
$lock = fopen(BASE_PATH . '/storage/worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { exit; }
$dbLock = false;
try {
    $dbLock = (int) Database::query("SELECT GET_LOCK(CONCAT('innovaos:', LEFT(SHA2(DATABASE(), 256), 40)), 0)")->fetchColumn() === 1;
    if (!$dbLock) { exit; }
    // El proceso anterior terminó sin liberar trabajos; no reintentar acciones inciertas.
    Database::query("UPDATE agent_jobs SET status = 'failed', result = ?, finished_at = UTC_TIMESTAMP() WHERE status = 'processing'", [json_encode(['message' => 'Ejecución interrumpida. Revisa el resultado antes de crear un nuevo trabajo.'], JSON_UNESCAPED_UNICODE)]);
    for ($i = 0; $i < 5; $i++) {
        $db = Database::connection(); $db->beginTransaction();
        try {
            $job = Database::query("SELECT * FROM agent_jobs WHERE status = 'pending' ORDER BY id LIMIT 1 FOR UPDATE")->fetch();
            if (!$job) { $db->commit(); break; }
            Database::query("UPDATE agent_jobs SET status = 'processing', attempts = attempts + 1, locked_at = UTC_TIMESTAMP() WHERE id = ? AND business_id = ?", [$job['id'], $job['business_id']]); $db->commit();
        } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }
        try {
            $payload = json_decode($job['payload'], true, 64, JSON_THROW_ON_ERROR); $id = (int) $job['business_id'];
            switch ($job['job_type']) {
                case 'knowledge_url': (new KnowledgeService())->fromUrl($id, $payload['url']); $result = ['message' => 'Texto de URL incorporado.']; break;
                case 'knowledge_pdf': (new KnowledgeService())->fromPdf($id, $payload['file'], $payload['title']); $result = ['message' => 'Texto del PDF incorporado.']; break;
                case 'connection_test':
                    if (!in_array($payload['type'] ?? '', IntegrationService::TYPES, true)) { throw new \RuntimeException('Tipo de conexión inválido.'); }
                    $result = ['message' => (new IntegrationService())->test($id, $payload['type'])]; break;
                case 'agent':
                    $agentConfig = Database::query('SELECT is_active FROM agents_config WHERE business_id = ? AND agent_key = ?', [$id, $job['agent_key']])->fetch();
                    if (!$agentConfig || !$agentConfig['is_active']) { throw new \RuntimeException('El agente está desactivado.'); }
                    $result = AgentRegistry::get($job['agent_key'], $id)->run($payload); break;
                default: throw new \RuntimeException('Trabajo desconocido.');
            }
            Database::query("UPDATE agent_jobs SET status = 'completed', result = ?, finished_at = UTC_TIMESTAMP() WHERE id = ? AND business_id = ?", [json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $job['id'], $id]);
        } catch (\Throwable $error) {
            $message = $error instanceof \PDOException || $error instanceof \Error ? 'Error interno al procesar el trabajo. Revisa la configuración del servidor.' : $error->getMessage();
            Database::query("UPDATE agent_jobs SET status = 'failed', result = ?, finished_at = UTC_TIMESTAMP() WHERE id = ? AND business_id = ?", [json_encode(['message' => $message], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE), $job['id'], $job['business_id']]);
        }
    }
} catch (\Throwable $error) {
    error_log(gmdate('c') . ' worker ' . get_class($error) . ' code=' . $error->getCode() . PHP_EOL, 3, BASE_PATH . '/storage/logs/worker.log');
    fwrite(STDERR, "No se pudo completar el worker. Revisa configuración y storage/logs/worker.log.\n"); exit(1);
} finally {
    if ($dbLock) { Database::query("SELECT RELEASE_LOCK(CONCAT('innovaos:', LEFT(SHA2(DATABASE(), 256), 40)))"); }
    flock($lock, LOCK_UN); fclose($lock);
}
