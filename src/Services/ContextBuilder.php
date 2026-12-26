<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;

final class ContextBuilder {
    // Límites en bytes UTF-8: no requieren mbstring ni un tokenizador del proveedor.
    public function build(int $businessId, string $query = ''): array {
        $business = Database::query('SELECT * FROM businesses WHERE id = ?', [$businessId])->fetch();
        if (!$business) { throw new \InvalidArgumentException('Negocio no disponible.'); }
        $dna = [];
        foreach (['name','industry','country','currency','voice_tone','restrictions','ideal_customer','objections','prices'] as $field) {
            if (trim((string) ($business[$field] ?? '')) !== '') { $dna[$field] = self::compact((string) $business[$field], $field === 'restrictions' ? 1800 : 600); }
        }
        preg_match_all('/[\p{L}\p{N}]{3,}/u', strtolower(self::compact($query, 2000)), $matches);
        $terms = array_slice(array_unique($matches[0]), 0, 30);
        $fragments = [];
        // Lectura acotada; ordenación local por coincidencias, sin enviar documentos completos.
        $rows = Database::query('SELECT id, title, LEFT(content, 16000) AS content FROM business_knowledge WHERE business_id = ? ORDER BY id DESC LIMIT 100', [$businessId])->fetchAll();
        foreach ($rows as $row) {
            foreach (preg_split('/(?<=[.!?])\s+|\R+/u', $row['content'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $score = 0;
                foreach ($terms as $term) { if (stripos($row['title'] . ' ' . $part, $term) !== false) { $score++; } }
                if ($terms && !$score) { continue; }
                $fragments[] = ['id' => (int) $row['id'], 'title' => self::compact($row['title'], 150), 'text' => self::compact($part, 650), '_score' => $score];
            }
        }
        usort($fragments, static fn(array $a, array $b): int => $b['_score'] <=> $a['_score']);
        $fragments = array_slice($fragments, 0, 4);
        foreach ($fragments as &$fragment) { unset($fragment['_score']); } unset($fragment);
        // Fase 7: solo el plan activo con aprobación vigente y mes actual.
        $plan = null;
        $plans = Database::query("SELECT p.*,a.id AS approved_id FROM commercial_plans p JOIN approvals_queue a ON a.id=p.approval_id AND a.business_id=p.business_id AND a.agent_key='strategy' AND a.status='approved' WHERE p.business_id=? AND p.is_active_plan=1 AND p.month=? ORDER BY p.id DESC LIMIT 1", [$businessId, gmdate('Y-m')])->fetch();
        if ($plans) {
            $data=['goals'=>$plans['goals'],'hook_offer'=>$plans['hook_offer']];
            foreach(['focus_services','key_messages','objections','weekly_priorities'] as $field) { $data[$field]=json_decode($plans[$field],true,64,JSON_THROW_ON_ERROR); }
            $plan = ['plan_id'=>(int)$plans['id'],'approval_id' => (int) $plans['approved_id'], 'month' => $plans['month'], 'summary' => self::compact(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 6000)];
        }
        return ['business_id' => $businessId, 'dna' => $dna, 'services' => self::compact((string) ($business['services'] ?? ''), 1600), 'knowledge' => $fragments, 'monthly_plan' => $plan];
    }
    private static function compact(string $text, int $limit): string {
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? '';
        if (strlen($text) <= $limit) { return $text; }
        $text = substr($text, 0, $limit - 3);
        while (!preg_match('//u', $text)) { $text = substr($text, 0, -1); }
        return $text . '…';
    }
}
