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
        // Fase 0 no define tabla de planes. Contrato: aprobación strategy con
        // payload {entity: monthly_plan, month: YYYY-MM, plan: ...}.
        $plan = null;
        $plans = Database::query("SELECT id, payload FROM approvals_queue WHERE business_id = ? AND status = 'approved' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.entity')) = 'monthly_plan' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.month')) = ? ORDER BY reviewed_at DESC, id DESC LIMIT 1", [$businessId, gmdate('Y-m')])->fetch();
        if ($plans) {
            $data = json_decode($plans['payload'], true, 64, JSON_THROW_ON_ERROR);
            $plan = ['approval_id' => (int) $plans['id'], 'month' => gmdate('Y-m'), 'summary' => self::compact(json_encode($data['plan'] ?? $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 2400)];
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
