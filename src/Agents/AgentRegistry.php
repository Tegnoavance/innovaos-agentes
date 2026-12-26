<?php
declare(strict_types=1);
namespace App\Agents;
use App\Core\Database;
final class AgentRegistry {
    public const CATALOG = [
        'strategy' => ['Estratega Comercial (Agente 1)', []],
        'research' => ['Investigador de Mercado (Agente 2)', []],
        'seo' => ['Redactor SEO Rank Math (Agente 3)', []],
        'social' => ['Parrilla Mensual FB/IG (Agente 4)', []],
        'content' => ['Copywriter de Conversión (Agente 5)', []],
        'design' => ['Diseñador Multimedia (Agente 6)', []],
        'meta_ads' => ['Meta Ads (Agente 7)', []],
        'google_ads' => ['Google Ads (Agente 8)', []],
        'email' => ['Email Marketing (Agente 9)', []],
        'sales' => ['Inteligencia Comercial / CRM Dual (Agente 10)', []],
        'analytics' => ['Analista de Métricas (Agente 11)', []],
        'news_radar' => ['Radar de Noticias (Agente 12)', []],
        'orchestrator' => ['Orquestador', []],
    ];
    // Compatibilidad con claves provisionales de bases anteriores; no son especialistas adicionales.
    private const LEGACY = ['wordpress'=>['WordPress',['wordpress']], 'whatsapp'=>['WhatsApp',['whatsapp']], 'support'=>['Atención al cliente',[]]];
    public static function get(string $key, int $businessId): AgentInterface {
        if (isset(self::LEGACY[$key])) { return new ComingSoonAgent($businessId,$key,...self::LEGACY[$key]); }
        if (!isset(self::CATALOG[$key])) { throw new \InvalidArgumentException('Agente desconocido.'); }
        if ($key === 'orchestrator') { return new OrchestratorAgent($businessId); }
        if ($key === 'analytics') { return new AnalyticsAgent($businessId); }
        if ($key === 'sales') { return new CrmCommercialAgent($businessId); }
        if ($key === 'meta_ads') { return new MetaAdsAgent($businessId); }
        if ($key === 'google_ads') { return new GoogleAdsAgent($businessId); }
        if ($key === 'news_radar') { return new NewsRadarAgent($businessId); }
        if ($key === 'research') { return new MarketResearchAgent($businessId); }
        if ($key === 'strategy') { return new CommercialStrategistAgent($businessId); }
        if ($key === 'content') { return new ConversionCopyAgent($businessId); }
        if ($key === 'email') { return new EmailMarketingAgent($businessId); }
        if ($key === 'design') { return new MediaDesignerAgent($businessId); }
        if ($key === 'social') { return new SocialGridAgent($businessId); }
        if ($key === 'seo') { return new SeoWriterAgent($businessId); }
        return new ComingSoonAgent($businessId, $key, ...self::CATALOG[$key]);
    }
    public static function configured(int $businessId): array {
        $rows=Database::query('SELECT * FROM agents_config WHERE business_id=? ORDER BY id',[$businessId])->fetchAll();
        $byKey=[]; foreach($rows as $row) { $byKey[$row['agent_key']]=$row; }
        $result=[]; foreach(self::CATALOG as $key=>[$name]) { if(isset($byKey[$key])) { $row=$byKey[$key]; $row['display_name']=$name; $result[]=$row; } } return $result;
    }
    public static function seed(int $businessId): void {
        foreach (self::CATALOG as $key => [$name]) {
            Database::query('INSERT INTO agents_config (business_id, agent_key, display_name, system_prompt) VALUES (?, ?, ?, ?)', [$businessId, $key, $name, 'Eres el agente de ' . $name . '. Responde en español y respeta las restricciones del negocio. Toda acción externa requiere aprobación humana.']);
        }
    }
}
