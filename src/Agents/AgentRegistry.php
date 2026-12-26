<?php
declare(strict_types=1);
namespace App\Agents;
use App\Core\Database;
final class AgentRegistry {
    public const CATALOG = [
        'content' => ['Contenido', []], 'seo' => ['SEO', []],
        'wordpress' => ['WordPress', ['wordpress']], 'social' => ['Redes sociales', []],
        'design' => ['Diseño', ['freepik']], 'email' => ['Email marketing', ['smtp']],
        'whatsapp' => ['WhatsApp', ['whatsapp']], 'sales' => ['Inteligencia Comercial / CRM Dual (Agente 10)', []],
        'support' => ['Atención al cliente', []], 'analytics' => ['Analista de Métricas (Agente 11)', []],
        'research' => ['Investigación', []], 'strategy' => ['Estrategia', []],
        'orchestrator' => ['Orquestador', []],
        'news_radar' => ['Radar de Noticias (Agente 12)', []],
        'meta_ads' => ['Meta Ads (Agente 7)', []],
        'google_ads' => ['Google Ads (Agente 8)', []],
    ];
    public static function get(string $key, int $businessId): AgentInterface {
        if (!isset(self::CATALOG[$key])) { throw new \InvalidArgumentException('Agente desconocido.'); }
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
    public static function seed(int $businessId): void {
        foreach (self::CATALOG as $key => [$name]) {
            Database::query('INSERT INTO agents_config (business_id, agent_key, display_name, system_prompt) VALUES (?, ?, ?, ?)', [$businessId, $key, $name, 'Eres el agente de ' . $name . '. Responde en español y respeta las restricciones del negocio. Toda acción externa requiere aprobación humana.']);
        }
    }
}
