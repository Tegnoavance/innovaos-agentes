<?php
declare(strict_types=1);
namespace App\Agents;
use App\Core\Database;
final class ComingSoonAgent implements AgentInterface {
    public function __construct(private int $businessId, private string $key, private string $name, private array $integrations = []) {}
    public function getMetadata(): array { return ['key' => $this->key, 'name' => $this->name, 'status' => 'Próximamente']; }
    public function checkRequirements(): array {
        $settings = Database::query('SELECT provider, model_id FROM agents_config WHERE business_id = ? AND agent_key = ?', [$this->businessId, $this->key])->fetch();
        $required = array_unique(array_merge([$settings['provider'] ?? 'openai'], $this->integrations)); $missing = [];
        foreach ($required as $type) {
            $row = Database::query('SELECT id FROM business_integrations WHERE business_id = ? AND integration_type = ? AND tested_at IS NOT NULL AND test_status = ?', [$this->businessId, $type, 'ok'])->fetch();
            if (!$row) { $missing[] = $type; }
        }
        if (empty($settings['model_id'])) { $missing[] = 'modelo IA'; }
        return ['ready' => !$missing, 'missing' => $missing, 'implemented' => false];
    }
    public function run(array $payload): array { return ['status' => 'coming_soon', 'message' => 'Próximamente. Este agente no ejecuta acciones en la Fase 0.']; }
}
