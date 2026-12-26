<?php
declare(strict_types=1);
namespace App\Agents;
use App\Services\PaidMedia;
final class GoogleAdsAgent implements AgentInterface {
    public function __construct(private int $businessId) {}
    public function getMetadata(): array { return ['key'=>'google_ads','name'=>'Google Ads (Agente 8)','status'=>'Disponible']; }
    public function checkRequirements(): array { $r=(new ComingSoonAgent($this->businessId,'google_ads','Google Ads'))->checkRequirements(); $r['implemented']=true; return $r; }
    public function run(array $payload): array { return PaidMedia::run($this->businessId,'google',$payload); }
}
