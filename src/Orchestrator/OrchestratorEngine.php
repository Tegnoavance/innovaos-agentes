<?php
declare(strict_types=1);
namespace App\Orchestrator;
use App\Core\Database;
use App\Agents\AgentRegistry;
use App\Services\ContextBuilder;

final class OrchestratorEngine {
    public const EVENTS = [
        'news_high_score' => 'Una noticia tiene puntuación alta',
        'blog_approved' => 'Se aprueba un blog',
        'monthly_plan_approved' => 'Se aprueba el plan mensual',
        'crm_weekly_insights' => 'Llegan conclusiones semanales del CRM',
        'analytics_weekly_report' => 'Llega el reporte ejecutivo de métricas',
        'manual_campaign_trigger' => 'Se dispara una campaña manual',
    ];
    public static function validEvent(string $event): bool {
        return isset(self::EVENTS[$event]) || (bool) preg_match('/^[a-z][a-z0-9_]{0,79}_approved$/D', $event);
    }
    /** Participa en la transacción del llamador si existe (aprobaciones). */
    public function dispatch(int $businessId, string $event, array $payload = [], string $sourceAgent = 'system', ?array $explicitTargets = null): array {
        if (!self::validEvent($event) || !preg_match('/^[a-z][a-z0-9_]{0,49}$/D', $sourceAgent)) { throw new \InvalidArgumentException('Evento u origen inválido.'); }
        if ($explicitTargets !== null && ($event !== 'manual_campaign_trigger' || $sourceAgent !== 'news_radar' || count($explicitTargets) !== 1 || !in_array($explicitTargets[0] ?? '', ['seo','social','email'], true))) { throw new \InvalidArgumentException('Destino manual del Radar inválido.'); }
        if (strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > 200000) { throw new \InvalidArgumentException('El evento supera el tamaño permitido.'); }
        $db = Database::connection(); $owns = !$db->inTransaction();
        if ($owns) { $db->beginTransaction(); }
        try {
            // Serializa despacho y edición de reglas por negocio.
            if (!Database::query('SELECT id FROM businesses WHERE id = ? FOR UPDATE', [$businessId])->fetch()) { throw new \InvalidArgumentException('Negocio no disponible.'); }
            $rules = Database::query('SELECT * FROM orchestrator_rules WHERE business_id = ? AND is_active = 1 ORDER BY id', [$businessId])->fetchAll();
            $targets = []; $skipped = []; $jobs = []; $context = null;
            $orchestrator = Database::query("SELECT is_active FROM agents_config WHERE business_id = ? AND agent_key = 'orchestrator'", [$businessId])->fetchColumn();
            foreach ($rules as $rule) {
                $trigger = json_decode($rule['trigger_config'], true, 64, JSON_THROW_ON_ERROR);
                if (($trigger['event'] ?? '') !== $event) { continue; }
                $actions = json_decode($rule['actions_config'], true, 64, JSON_THROW_ON_ERROR);
                foreach ($actions['agents'] ?? [] as $key) { if (is_string($key)) { $targets[$key] = true; } }
            }
            // Ruta manual del Radar: un clic registra y evalúa exclusivamente el destino elegido.
            if ($explicitTargets !== null) { $targets = array_fill_keys($explicitTargets, true); }
            foreach (array_keys($targets) as $key) {
                if (!$orchestrator) { $skipped[$key] = ['Orquestador desactivado']; continue; }
                if (!isset(AgentRegistry::CATALOG[$key]) || $key === 'orchestrator') { $skipped[$key] = ['Destino inválido']; continue; }
                $active = Database::query('SELECT is_active FROM agents_config WHERE business_id = ? AND agent_key = ? FOR UPDATE', [$businessId, $key])->fetchColumn();
                if (!$active) { $skipped[$key] = ['Agente desactivado']; continue; }
                $requirements = AgentRegistry::get($key, $businessId)->checkRequirements();
                if (!$requirements['ready']) { $skipped[$key] = $requirements['missing']; continue; }
                $context ??= (new ContextBuilder())->build($businessId, $event . ' ' . json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                Database::query("INSERT INTO agent_jobs (business_id, agent_key, job_type, payload) VALUES (?, ?, 'agent', ?)", [$businessId, $key, json_encode(['event' => $event, 'source_agent' => $sourceAgent, 'event_payload' => $payload, 'context' => $context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                $jobs[$key] = (int) $db->lastInsertId();
            }
            $status = $jobs ? ($skipped ? 'partial' : 'queued') : 'skipped';
            $detail = ['event_payload' => $payload, 'jobs' => $jobs, 'skipped' => $skipped, 'message' => !$targets ? 'No hay reglas activas para este evento.' : 'Evaluación completada.'];
            Database::query('INSERT INTO orchestrator_logs (business_id, event, source_agent, triggered_agents, payload, status) VALUES (?, ?, ?, ?, ?, ?)', [$businessId, $event, $sourceAgent, json_encode(array_keys($jobs), JSON_THROW_ON_ERROR), json_encode($detail, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $status]);
            if ($owns) { $db->commit(); }
            return ['status' => $status, 'jobs' => $jobs, 'skipped' => $skipped];
        } catch (\Throwable $error) { if ($owns && $db->inTransaction()) { $db->rollBack(); } throw $error; }
    }
}
