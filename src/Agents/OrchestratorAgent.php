<?php
declare(strict_types=1);
namespace App\Agents;
use App\Orchestrator\OrchestratorEngine;
final class OrchestratorAgent implements AgentInterface {
    public function __construct(private int $businessId) {}
    public function getMetadata(): array { return ['key'=>'orchestrator','name'=>'Orquestador','status'=>'Disponible']; }
    public function checkRequirements(): array { return ['ready'=>true,'missing'=>[],'implemented'=>true]; }
    public function run(array $payload): array {
        if(PHP_SAPI!=='cli') { throw new \RuntimeException('Ejecuta el agente mediante cron/worker.php.'); }
        $event=$payload['event']??'manual_campaign_trigger';
        if(!is_string($event)||!OrchestratorEngine::validEvent($event)) { throw new \InvalidArgumentException('Evento inválido.'); }
        $data=$payload['event_payload']??$payload;
        if(!is_array($data)) { throw new \InvalidArgumentException('Datos de evento inválidos.'); }
        return (new OrchestratorEngine())->dispatch($this->businessId,$event,$data,'orchestrator')+['message'=>'Evento evaluado por el Orquestador.'];
    }
}
