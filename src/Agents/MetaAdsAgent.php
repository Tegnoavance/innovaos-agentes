<?php
declare(strict_types=1);
namespace App\Agents;
use App\Services\PaidMedia;
final class MetaAdsAgent implements AgentInterface {
    public function __construct(private int $businessId) {}
    public function getMetadata(): array { return ['key'=>'meta_ads','name'=>'Meta Ads (Agente 7)','status'=>'Disponible']; }
    public function checkRequirements(): array { $r=(new ComingSoonAgent($this->businessId,'meta_ads','Meta Ads'))->checkRequirements(); $r['implemented']=true; return $r; }
    public function run(array $payload): array { return PaidMedia::run($this->businessId,'meta',$payload); }
}
