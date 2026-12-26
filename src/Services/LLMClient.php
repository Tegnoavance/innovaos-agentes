<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
final class LLMClient {
    /** Punto único para IA multimedia. Reserva por llamada; no inventa tokens ni tarifas. */
    public function mediaRequest(int $businessId, string $provider, string $model, int $approvalId, callable $request): array {
        if (PHP_SAPI !== 'cli') { throw new \RuntimeException('La IA multimedia se ejecuta por cola.'); }
        $price = config('MEDIA_PRICES', [])[$provider . ':' . $model] ?? null;
        if (!is_numeric($price) || !is_finite((float)$price) || (float)$price < 0) { throw new \RuntimeException('Configura MEDIA_PRICES para ' . $provider . ':' . $model . ' (USD máximos por llamada).'); }
        $db=Database::connection(); $db->beginTransaction();
        try {
            $a=Database::query("SELECT * FROM agents_config WHERE business_id=? AND agent_key='design' FOR UPDATE",[$businessId])->fetch();
            if (!$a || !$a['is_active']) { throw new \RuntimeException('Diseño está desactivado.'); }
            if (!Database::query("SELECT id FROM approvals_queue WHERE business_id=? AND id=? AND status='approved'",[$businessId,$approvalId])->fetchColumn()) { throw new \RuntimeException('La llamada multimedia requiere aprobación vigente.'); }
            $spent=(float)Database::query("SELECT COALESCE(SUM(cost_usd),0) FROM token_usage_logs WHERE business_id=? AND agent_config_id=? AND created_at>=DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-01 00:00:00')",[$businessId,$a['id']])->fetchColumn();
            if ($spent+(float)$price>(float)$a['max_monthly_usd']) { throw new \RuntimeException('Presupuesto de Diseño insuficiente.'); }
            Database::query('INSERT INTO token_usage_logs (business_id,agent_config_id,provider,model_id,cost_usd) VALUES (?,?,?,?,?)',[$businessId,$a['id'],$provider,$model,$price]);
            $log=(int)$db->lastInsertId(); $db->commit();
        } catch (\Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } throw $e; }
        try {
            $result=$request();
            if (!is_array($result)) { throw new \RuntimeException('Respuesta multimedia inválida.'); }
            $usage=$result['usage']??[];
            Database::query("UPDATE token_usage_logs SET status='completed',input_tokens=?,output_tokens=? WHERE id=? AND business_id=?",[(int)($usage['input_tokens']??0),(int)($usage['output_tokens']??0),$log,$businessId]);
            return $result;
        } catch (\Throwable $e) {
            // Una interrupción puede haber consumido créditos: conservar la reserva estimada.
            Database::query("UPDATE token_usage_logs SET status='failed' WHERE id=? AND business_id=?",[$log,$businessId]); throw $e;
        }
    }
    private function endpoint(string $provider): array {
        return match ($provider) {
            'openai' => ['https://api.openai.com/v1/chat/completions', 'https://api.openai.com/v1/models'],
            'anthropic' => ['https://api.anthropic.com/v1/messages', 'https://api.anthropic.com/v1/models'],
            default => throw new \InvalidArgumentException('Proveedor IA no admitido.'),
        };
    }
    private function headers(string $provider, string $key): array {
        if (!$key || preg_match('/[\r\n]/', $key)) { throw new \RuntimeException('API Key inválida o pendiente de configurar.'); }
        return $provider === 'openai'
            ? ['Content-Type: application/json', 'Authorization: Bearer ' . $key]
            : ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'];
    }
    public function testConnection(string $provider, string $key): void {
        $response = (new HttpClient())->request($this->endpoint($provider)[1], 'GET', $this->headers($provider, $key));
        if ($response['status'] !== 200) { throw new \RuntimeException('El proveedor respondió HTTP ' . $response['status'] . '. Revisa la API Key y sus permisos.'); }
    }
    /** Generaciones exclusivamente desde el worker. Un esquema requiere soporte del modelo elegido. */
    public function generate(int $businessId, string $agentKey, string $prompt, int $maxTokens = 1024, ?array $jsonSchema = null): array {
        if (PHP_SAPI !== 'cli') { throw new \RuntimeException('Las generaciones IA deben ejecutarse mediante agent_jobs.'); }
        if ($maxTokens < 1 || $maxTokens > 16384 || strlen($prompt) > 200000) { throw new \InvalidArgumentException('Tamaño de solicitud IA fuera de límites.'); }
        $db = Database::connection(); $db->beginTransaction();
        try {
            $agent = Database::query('SELECT * FROM agents_config WHERE business_id = ? AND agent_key = ? FOR UPDATE', [$businessId, $agentKey])->fetch();
            if (!$agent || !$agent['is_active'] || !$agent['model_id']) { throw new \RuntimeException('Agente inactivo o sin modelo.'); }
            $provider = $agent['provider']; $model = $agent['model_id'];
            $price = config('LLM_PRICES', [])[$provider . ':' . $model] ?? null;
            if (!is_array($price) || !isset($price['input'], $price['output']) || !is_numeric($price['input']) || !is_numeric($price['output']) || $price['input'] < 0 || $price['output'] < 0) { throw new \RuntimeException('Configura las tarifas de este modelo en LLM_PRICES antes de generar.'); }
            // Cota conservadora por bytes UTF-8 + margen de protocolo y esquema.
            $inputBound = strlen($prompt) + strlen($agent['system_prompt']) + strlen(json_encode($jsonSchema)) + 4096;
            $reservation = ceil((($inputBound * (float) $price['input'] + $maxTokens * (float) $price['output']) / 1000000) * 100000000) / 100000000;
            $spent = (float) Database::query("SELECT COALESCE(SUM(cost_usd), 0) FROM token_usage_logs WHERE business_id = ? AND agent_config_id = ? AND created_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01 00:00:00')", [$businessId, $agent['id']])->fetchColumn();
            if ($spent + $reservation > (float) $agent['max_monthly_usd']) { throw new \RuntimeException('Presupuesto mensual del agente insuficiente para reservar esta solicitud.'); }
            $credentials = (new IntegrationService())->get($businessId, $provider);
            $headers = $this->headers($provider, $credentials['api_key'] ?? '');
            Database::query('INSERT INTO token_usage_logs (business_id, agent_config_id, provider, model_id, cost_usd) VALUES (?, ?, ?, ?, ?)', [$businessId, $agent['id'], $provider, $model, $reservation]);
            $logId = (int) $db->lastInsertId(); $db->commit();
        } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }
        $payload = ['model' => $model, 'messages' => [['role' => 'user', 'content' => $prompt]]];
        if ($provider === 'openai') {
            array_unshift($payload['messages'], ['role' => 'system', 'content' => $agent['system_prompt']]);
            $payload['max_completion_tokens'] = $maxTokens;
            if ($jsonSchema !== null) { $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'result', 'strict' => true, 'schema' => $jsonSchema]]; }
        } else {
            $payload['system'] = $agent['system_prompt']; $payload['max_tokens'] = $maxTokens;
            if ($jsonSchema !== null) {
                $payload['tools'] = [['name' => 'json_result', 'description' => 'Devuelve el resultado estructurado solicitado.', 'input_schema' => $jsonSchema, 'strict' => true]];
                $payload['tool_choice'] = ['type' => 'tool', 'name' => 'json_result'];
            }
        }
        try {
            $response = (new HttpClient())->request($this->endpoint($provider)[0], 'POST', $headers, json_encode($payload, JSON_THROW_ON_ERROR));
            if ($response['status'] < 200 || $response['status'] >= 300) {
                // Un rechazo HTTP conocido no consume una generación; timeout ambiguo conserva reserva.
                if ($response['status'] >= 400 && $response['status'] < 500) { Database::query('UPDATE token_usage_logs SET cost_usd = 0 WHERE id = ? AND business_id = ?', [$logId, $businessId]); }
                throw new \RuntimeException('El proveedor IA respondió HTTP ' . $response['status'] . '.');
            }
            $result = json_decode($response['body'], true, 128, JSON_THROW_ON_ERROR); $usage = $result['usage'] ?? [];
            $inKey = $provider === 'openai' ? 'prompt_tokens' : 'input_tokens'; $outKey = $provider === 'openai' ? 'completion_tokens' : 'output_tokens';
            $known = isset($usage[$inKey], $usage[$outKey]); $input = (int) ($usage[$inKey] ?? 0); $output = (int) ($usage[$outKey] ?? 0);
            // Si no se informa uso o hay categorías adicionales, conservar una estimación conservadora.
            $cost = $known ? ($input * $price['input'] + $output * $price['output']) / 1000000 : $reservation;
            if (!empty($usage['cache_creation_input_tokens']) || !empty($usage['cache_read_input_tokens'])) { $cost = max($cost, $reservation); $known = false; }
            Database::query("UPDATE token_usage_logs SET input_tokens = ?, output_tokens = ?, cost_usd = ?, is_estimated = ?, status = 'completed' WHERE id = ? AND business_id = ?", [$input, $output, $cost, $known ? 0 : 1, $logId, $businessId]);
            if ($provider === 'openai') {
                $content = $result['choices'][0]['message']['content'] ?? '';
                if (($result['choices'][0]['finish_reason'] ?? '') !== 'stop' || !empty($result['choices'][0]['message']['refusal'])) { throw new \RuntimeException('La respuesta IA quedó incompleta o fue rechazada.'); }
                $value = $jsonSchema !== null ? json_decode($content, true, 128, JSON_THROW_ON_ERROR) : $content;
            } else {
                $value = ''; $structured = false;
                foreach ($result['content'] ?? [] as $block) {
                    if (($block['type'] ?? '') === 'tool_use' && ($block['name'] ?? '') === 'json_result' && $jsonSchema !== null) { $value = $block['input']; $structured = true; break; }
                    if (($block['type'] ?? '') === 'text') { $value .= $block['text']; }
                }
                if ($jsonSchema !== null && !$structured) { throw new \RuntimeException('El modelo no devolvió el JSON estructurado solicitado.'); }
                if (!in_array($result['stop_reason'] ?? '', ['end_turn', 'tool_use'], true)) { throw new \RuntimeException('La respuesta IA quedó incompleta.'); }
            }
            return ['content' => $value, 'usage' => $usage, 'cost_usd' => $cost, 'log_id' => $logId];
        } catch (\Throwable $error) {
            Database::query("UPDATE token_usage_logs SET status = 'failed' WHERE id = ? AND business_id = ?", [$logId, $businessId]); throw $error;
        }
    }
}
