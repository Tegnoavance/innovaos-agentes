<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth, Database};
use App\Agents\AgentRegistry;
use App\Orchestrator\OrchestratorEngine;
use App\Services\{IntegrationService, KnowledgeService};
final class AppController {
    private function view(string $view, array $data = []): void { extract($data, EXTR_SKIP); require BASE_PATH . '/src/Views/' . $view . '.php'; }
    private function flash(string $message): void { $_SESSION['flash'] = $message; }
    private function text(string $key, int $max = 20000): string {
        $value = $_POST[$key] ?? ''; if (!is_string($value) || strlen($value) > $max || !preg_match('//u', $value)) { throw new \InvalidArgumentException('Campo inválido: ' . $key); } return trim($value);
    }
    public function login(): void {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verify_csrf(); $email = $this->text('email', 190); $password = $_POST['password'] ?? '';
            if (!is_string($password) || strlen($password) > 1000) { throw new \InvalidArgumentException('Contraseña inválida.'); }
            $db = Database::connection(); $db->beginTransaction();
            try {
                $user = Database::query('SELECT * FROM users WHERE email = ? FOR UPDATE', [$email])->fetch();
                $locked = $user && $user['locked_until'] && strtotime($user['locked_until'] . ' UTC') > time();
                $valid = password_verify($password, $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
                if (!$user || !$user['is_active'] || $locked || !$valid) {
                    if ($user && !$locked) { Database::query('UPDATE users SET failed_logins = failed_logins + 1, locked_until = CASE WHEN failed_logins >= 5 THEN DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) ELSE NULL END WHERE id = ?', [$user['id']]); }
                    $db->commit(); $this->flash('Credenciales inválidas o acceso temporalmente bloqueado.');
                } else {
                    Database::query('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?', [$user['id']]); $db->commit();
                    session_regenerate_id(true); $_SESSION = ['user_id' => $user['id'], 'csrf' => bin2hex(random_bytes(32))]; redirect('');
                }
            } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }
        }
        $this->view('login');
    }
    public function logout(): void {
        verify_csrf(); $_SESSION = []; $params = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $params['path'], 'secure' => $params['secure'], 'httponly' => true, 'samesite' => 'Lax']); session_destroy(); redirect('login');
    }
    public function dashboard(string $page = 'dashboard'): void {
        $business = Auth::business(); $id = (int) $business['id'];
        $agents = Database::query('SELECT * FROM agents_config WHERE business_id = ? ORDER BY id', [$id])->fetchAll();
        $pending = Database::query("SELECT COUNT(*) FROM approvals_queue WHERE business_id = ? AND status = 'pending'", [$id])->fetchColumn();
        $spend = Database::query("SELECT COALESCE(SUM(cost_usd),0) FROM token_usage_logs WHERE business_id = ? AND created_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01 00:00:00')", [$id])->fetchColumn();
        $filter = $_GET['status'] ?? 'pending'; if (!in_array($filter, ['pending','changes_requested','approved','rejected'], true)) { $filter = 'pending'; }
        $approvals = Database::query('SELECT * FROM approvals_queue WHERE business_id = ? AND status = ? ORDER BY id DESC LIMIT 100', [$id, $filter])->fetchAll();
        $jobs = Database::query('SELECT id, job_type, status, result, created_at FROM agent_jobs WHERE business_id = ? ORDER BY id DESC LIMIT 10', [$id])->fetchAll();
        $this->view('app', compact('business','agents','pending','spend','filter','approvals','jobs','page'));
    }
    public function business(): void {
        verify_csrf(); $user = Auth::requireUser();
        if ($this->text('action', 20) === 'create') {
            $name = $this->text('name', 150); if ($name === '') { throw new \InvalidArgumentException('Escribe el nombre del negocio.'); }
            $db = Database::connection(); $db->beginTransaction();
            try {
                Database::query('INSERT INTO businesses (owner_user_id, name) VALUES (?, ?)', [$user['id'], $name]);
                $id = (int) $db->lastInsertId(); AgentRegistry::seed($id); $db->commit(); $_SESSION['business_id'] = $id;
            } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }
            redirect('onboarding?step=1');
        }
        $id = (int) ($_POST['business_id'] ?? 0);
        $row = Database::query('SELECT id FROM businesses WHERE id = ? AND owner_user_id = ?', [$id, $user['id']])->fetch();
        if (!$row) { throw new \RuntimeException('Negocio no disponible.'); }
        $_SESSION['business_id'] = $id; redirect('');
    }
    public function agent(): void {
        verify_csrf(); $business = Auth::business(); $key = $this->text('agent_key', 50); AgentRegistry::get($key, (int) $business['id']);
        $provider = $this->text('provider', 20); $model = $this->text('model_id', 190); $prompt = $this->text('system_prompt', 20000);
        $budget = $this->text('max_monthly_usd', 20);
        if (!in_array($provider, ['openai','anthropic'], true) || !is_numeric($budget) || (float) $budget < 0 || (float) $budget > 999999) { throw new \InvalidArgumentException('Proveedor o presupuesto inválido.'); }
        Database::query('UPDATE agents_config SET is_active = ?, provider = ?, model_id = ?, system_prompt = ?, max_monthly_usd = ? WHERE business_id = ? AND agent_key = ?', [isset($_POST['is_active']) ? 1 : 0, $provider, $model, $prompt, $budget, $business['id'], $key]);
        $this->flash('Configuración guardada. El agente estará disponible en una fase posterior.');
        redirect(isset($_POST['onboarding']) ? 'onboarding?step=6' : 'agents');
    }
    public function approval(): void {
        verify_csrf(); $business = Auth::business(); $status = $this->text('status', 30);
        if (!in_array($status, ['pending','changes_requested','approved','rejected'], true)) { throw new \InvalidArgumentException('Estado de aprobación inválido.'); }
        $db = Database::connection(); $db->beginTransaction();
        try {
            Database::query('SELECT id FROM businesses WHERE id = ? FOR UPDATE', [$business['id']]);
            $item = Database::query('SELECT * FROM approvals_queue WHERE id = ? AND business_id = ? FOR UPDATE', [(int) ($_POST['id'] ?? 0), $business['id']])->fetch();
            if (!$item) { throw new \InvalidArgumentException('Aprobación no disponible.'); }
            // El nuevo agente tiene revisión editable y envío propios en su ruta.
            if ($item['agent_key'] === 'sales') { $db->rollBack(); redirect('crm?approval=' . (int)$item['id'] . '#approval-' . (int)$item['id']); }
            if ($item['agent_key'] === 'strategy') { $db->rollBack(); redirect('estrategia?tab=plan'); }
            if ($item['agent_key'] === 'email') { $db->rollBack(); redirect('email?approval=' . (int) $item['id']); }
            if ($item['agent_key'] === 'design') { $db->rollBack(); redirect('diseno?approval=' . (int) $item['id']); }
            if ($item['agent_key'] === 'social') { $db->rollBack(); redirect('parrilla?approval=' . (int) $item['id']); }
            if ($item['agent_key'] === 'seo') { $db->rollBack(); redirect('seo?approval=' . (int) $item['id']); }
            Database::query('UPDATE approvals_queue SET status = ?, review_notes = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ? AND business_id = ?', [$status, $this->text('review_notes', 5000), Auth::requireUser()['id'], $item['id'], $business['id']]);
            if ($status === 'approved' && $item['status'] !== 'approved') {
                $payload = json_decode($item['payload'], true, 64, JSON_THROW_ON_ERROR);
                $entity = $payload['entity'] ?? $payload['entity_type'] ?? ($item['agent_key'] === 'content' ? 'blog' : $item['agent_key']);
                if (!is_string($entity) || !preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $entity)) { throw new \InvalidArgumentException('Tipo de entidad inválido en la aprobación.'); }
                (new OrchestratorEngine())->dispatch((int) $business['id'], $entity . '_approved', ['approval_id' => (int) $item['id'], 'entity' => $entity, 'title' => $item['title']], $item['agent_key']);
                // Registro del Radar: la aprobación despierta su trabajo de publicación en la cola.
                if ($item['agent_key'] === 'news_radar' && $entity === 'news' && is_int($payload['item_id'] ?? null)) {
                    \App\Agents\NewsRadarAgent::queue((int) $business['id'], ['action' => 'publish', 'item_id' => $payload['item_id']]);
                }
            }
            $db->commit();
        } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }
        $this->flash('Revisión guardada.'); redirect('approvals?status=' . $status);
    }
    public function orchestrator(): void {
        $business = Auth::business(); $id = (int) $business['id'];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verify_csrf(); $action = $this->text('action', 20);
            if ($action === 'manual') {
                $brief = $this->text('brief', 4000);
                if ($brief === '') { throw new \InvalidArgumentException('Describe la campaña.'); }
                $result = (new OrchestratorEngine())->dispatch($id, 'manual_campaign_trigger', ['brief' => $brief], 'admin');
                $this->flash('Flujo evaluado: ' . count($result['jobs']) . ' tareas encoladas. Consulta las omisiones en el registro.');
            } else {
                $db = Database::connection(); $db->beginTransaction();
                try {
                    Database::query('SELECT id FROM businesses WHERE id = ? FOR UPDATE', [$id]);
                    if ($action === 'power') {
                        Database::query("UPDATE agents_config SET is_active = ? WHERE business_id = ? AND agent_key = 'orchestrator'", [isset($_POST['is_active']) ? 1 : 0, $id]);
                    } elseif ($action === 'toggle') {
                        Database::query('UPDATE orchestrator_rules SET is_active = ? WHERE id = ? AND business_id = ?', [isset($_POST['is_active']) ? 1 : 0, (int) ($_POST['rule_id'] ?? 0), $id]);
                    } elseif ($action === 'create') {
                        $event = $this->text('event', 100); $targets = $_POST['agents'] ?? [];
                        if (!OrchestratorEngine::validEvent($event) || !is_array($targets) || !$targets || count($targets) > 12) { throw new \InvalidArgumentException('Selecciona un evento y sus agentes destino.'); }
                        foreach ($targets as $key) { if (!is_string($key) || !isset(AgentRegistry::CATALOG[$key]) || $key === 'orchestrator') { throw new \InvalidArgumentException('Destino inválido.'); } }
                        Database::query('INSERT INTO orchestrator_rules (business_id, name, is_active, trigger_config, actions_config) VALUES (?, ?, ?, ?, ?)', [$id, $event, isset($_POST['is_active']) ? 1 : 0, json_encode(['event' => $event], JSON_THROW_ON_ERROR), json_encode(['agents' => array_values(array_unique($targets))], JSON_THROW_ON_ERROR)]);
                    } else { throw new \InvalidArgumentException('Acción inválida.'); }
                    $db->commit();
                } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }
                $this->flash('Configuración del Orquestador guardada.');
            }
            redirect('orquestador');
        }
        $agents = Database::query('SELECT * FROM agents_config WHERE business_id = ? ORDER BY id', [$id])->fetchAll();
        $rules = Database::query('SELECT * FROM orchestrator_rules WHERE business_id = ? ORDER BY id', [$id])->fetchAll();
        $logs = Database::query('SELECT * FROM orchestrator_logs WHERE business_id = ? ORDER BY id DESC LIMIT 100', [$id])->fetchAll();
        $page = 'orquestador';
        $this->view('app', compact('business','agents','rules','logs','page'));
    }
    public function onboarding(): void {
        $business = Auth::business(); $id = (int) $business['id']; $step = max(1, min(6, (int) ($_GET['step'] ?? $business['onboarding_step'])));
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verify_csrf();
            if ($step === 1 || $step === 2) {
                $fields = $step === 1 ? ['name','industry','country','currency','voice_tone','restrictions'] : ['services','prices','ideal_customer','objections'];
                $values = []; foreach ($fields as $field) { $values[] = $this->text($field, in_array($field, ['name','industry','country'], true) ? 150 : 20000); }
                if ($step === 1 && ($values[0] === '' || !preg_match('/^[A-Z]{3}$/D', $values[3]))) { throw new \InvalidArgumentException('Se requiere nombre y moneda ISO de tres letras mayúsculas.'); }
                $sql = implode(', ', array_map(static fn(string $field): string => $field . ' = ?', $fields));
                Database::query('UPDATE businesses SET ' . $sql . ' WHERE id = ?', [...$values, $id]);
            } elseif ($step === 3 && $this->text('action', 20) === 'knowledge') {
                $source = $this->text('source', 20); $title = $this->text('title', 190) ?: 'Conocimiento';
                if ($source === 'url') { $this->queue($id, 'knowledge_url', ['url' => $this->text('source_url', 2000)]); }
                elseif ($source === 'file') {
                    $file = $_FILES['knowledge_file'] ?? null;
                    if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 2000000 || !is_uploaded_file($file['tmp_name'])) { throw new \RuntimeException('Selecciona un TXT o PDF de hasta 2 MB.'); }
                    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                    if ($extension === 'txt') { (new KnowledgeService())->save($id, $title, 'txt', (string) file_get_contents($file['tmp_name'])); }
                    elseif ($extension === 'pdf') {
                        $head = file_get_contents($file['tmp_name'], false, null, 0, 5);
                        if ($head !== '%PDF-') { throw new \RuntimeException('El archivo no es un PDF válido.'); }
                        $name = bin2hex(random_bytes(16)) . '.pdf';
                        if (!move_uploaded_file($file['tmp_name'], BASE_PATH . '/storage/media/' . $name)) { throw new \RuntimeException('No se pudo guardar el archivo.'); }
                        try { $this->queue($id, 'knowledge_pdf', ['file' => $name, 'title' => $title]); }
                        catch (\Throwable $error) { unlink(BASE_PATH . '/storage/media/' . $name); throw $error; }
                    } else { throw new \RuntimeException('Solo se admiten TXT y PDF.'); }
                } elseif ($source === 'text') { (new KnowledgeService())->save($id, $title, 'text', $this->text('content', 2000000)); }
                else { throw new \InvalidArgumentException('Origen de conocimiento inválido.'); }
                $this->flash('Conocimiento recibido. Los PDF y las URL se procesan por cron; consulta su resultado en Inicio.'); redirect('onboarding?step=3');
            } elseif (($step === 4 || $step === 5) && $this->text('action', 20) !== 'continue') {
                $type = $this->text('integration_type', 30);
                $allowed = $step === 4 ? ['openai','anthropic'] : ['wordpress','smtp','freepik','video','whatsapp','crm'];
                if (!in_array($type, $allowed, true)) { throw new \InvalidArgumentException('Conexión inválida para este paso.'); }
                $fields = match ($type) {
                    'openai','anthropic' => ['api_key','default_model'],
                    'wordpress' => ['url','username','password'], 'smtp' => ['host','port','username','password','sender','email_provider','email_api_key','logo_url','cta_url'],
                    'freepik' => ['api_key'], 'video' => ['url','status_url','test_url','api_key','model','auth_header','auth_scheme','id_path','status_path','url_path','request_template'], default => ['url','api_key'],
                };
                $data = []; foreach ($fields as $field) {
                    $data[$field] = $this->text($field, $field === 'request_template' ? 16000 : ($field === 'default_model' ? 190 : 2000));
                    if ($field !== 'request_template' && preg_match('/[\r\n]/', $data[$field])) { throw new \InvalidArgumentException('Los datos de conexión deben ocupar una sola línea.'); }
                }
                $service = new IntegrationService(); $service->save($id, $type, $data);
                if ($step === 4 && $data['default_model'] !== '') {
                    Database::query("UPDATE agents_config SET model_id = ? WHERE business_id = ? AND provider = ? AND model_id = ''", [$data['default_model'], $id, $type]);
                }
                if ($this->text('action', 20) === 'test') {
                    $this->queue($id, 'connection_test', ['type' => $type]); $this->flash('Prueba real en cola. Ejecuta el cron y revisa el estado aquí o en Inicio.');
                } else { $this->flash('Conexión guardada de forma cifrada.'); }
                redirect('onboarding?step=' . $step);
            }
            Database::query('UPDATE businesses SET onboarding_step = GREATEST(onboarding_step, ?) WHERE id = ?', [min(7, $step + 1), $id]);
            redirect($step === 6 ? '' : 'onboarding?step=' . ($step + 1));
        }
        $business = Auth::business();
        $agents = Database::query('SELECT * FROM agents_config WHERE business_id = ? ORDER BY id', [$id])->fetchAll();
        $integrations = Database::query('SELECT integration_type, test_status, tested_at FROM business_integrations WHERE business_id = ?', [$id])->fetchAll();
        $knowledge = Database::query('SELECT id, title, source_type, created_at FROM business_knowledge WHERE business_id = ? ORDER BY id DESC LIMIT 30', [$id])->fetchAll();
        $defaultModels = [];
        if ($step === 4) {
            foreach (['openai','anthropic'] as $provider) { $defaultModels[$provider] = (new IntegrationService())->get($id, $provider)['default_model'] ?? ''; }
        }
        $this->view('app', ['page' => 'onboarding', ...compact('business','step','agents','integrations','knowledge','defaultModels')]);
    }
    private function queue(int $businessId, string $type, array $payload): void {
        Database::query('INSERT INTO agent_jobs (business_id, agent_key, job_type, payload) VALUES (?, ?, ?, ?)', [$businessId, 'orchestrator', $type, json_encode($payload, JSON_THROW_ON_ERROR)]);
    }
}
