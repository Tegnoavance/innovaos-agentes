<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
final class IntegrationService {
    public const TYPES = ['openai', 'anthropic', 'wordpress', 'smtp', 'freepik', 'video', 'whatsapp', 'crm'];
    public function get(int $businessId, string $type): array {
        $row = Database::query('SELECT credentials_encrypted FROM business_integrations WHERE business_id = ? AND integration_type = ?', [$businessId, $type])->fetch();
        return $row ? json_decode((new CryptoService())->decrypt($row['credentials_encrypted']), true, 32, JSON_THROW_ON_ERROR) : [];
    }
    public function save(int $businessId, string $type, array $data): void {
        if (!in_array($type, self::TYPES, true)) { throw new \InvalidArgumentException('Conexión desconocida.'); }
        $old = $this->get($businessId, $type);
        foreach ($data as $key => $value) { if ($value !== '') { $old[$key] = $value; } }
        if ($type === 'video') { GenericVideoAdapter::validateSettings($old); }
        if ($type === 'smtp') {
            if (!in_array($old['email_provider'] ?? 'smtp',['smtp','brevo','mailchimp'],true)) { throw new \InvalidArgumentException('Proveedor Email inválido.'); }
            if (!empty($old['sender'])) { EmailCampaign::address($old['sender']); }
            foreach (['logo_url','cta_url'] as $field) { if (!empty($old[$field]) && (!NewsHtml::safeUrl($old[$field]) || !str_starts_with($old[$field],'https://'))) { throw new \InvalidArgumentException('Logo y CTA deben usar HTTPS.'); } }
        }
        $encrypted = (new CryptoService())->encrypt(json_encode($old, JSON_THROW_ON_ERROR));
        Database::query("INSERT INTO business_integrations (business_id, integration_type, credentials_encrypted) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE credentials_encrypted = VALUES(credentials_encrypted), test_status = 'untested', tested_at = NULL", [$businessId, $type, $encrypted]);
    }
    public function test(int $businessId, string $type): string {
        $data = $this->get($businessId, $type); $http = new HttpClient();
        try {
            if (in_array($type, ['openai', 'anthropic'], true)) {
                (new LLMClient())->testConnection($type, $data['api_key'] ?? '');
            } elseif ($type === 'smtp') {
                if (($data['email_provider'] ?? 'smtp') === 'smtp') { $this->testSmtp($data); }
                else { (new MailService())->testCampaignConnection($data); }
            } elseif ($type === 'video') {
                (new GenericVideoAdapter($businessId))->test();
            } else {
                $url = rtrim($data['url'] ?? '', '/'); $headers = ['Accept: application/json'];
                if ($type === 'wordpress') {
                    if (empty($data['username']) || empty($data['password'])) { throw new \RuntimeException('Falta el usuario o la Application Password de WordPress.'); }
                    $url .= '/wp-json/wp/v2/users/me?context=edit';
                    $headers[] = 'Authorization: Basic ' . base64_encode($data['username'] . ':' . $data['password']);
                } elseif ($type === 'freepik') {
                    $url = 'https://api.magnific.com/v1/resources?limit=1';
                    $headers[] = 'x-magnific-api-key: ' . ($data['api_key'] ?? '');
                } else {
                    if (empty($data['api_key'])) { throw new \RuntimeException('Falta el token del CRM.'); }
                    $headers[] = 'Authorization: Bearer ' . $data['api_key'];
                }
                $result = $http->request($url, 'GET', $headers);
                if ($result['status'] < 200 || $result['status'] >= 300) { throw new \RuntimeException('El servidor respondió HTTP ' . $result['status'] . '. Revisa el endpoint y las credenciales.'); }
            }
            Database::query("UPDATE business_integrations SET test_status = 'ok', tested_at = UTC_TIMESTAMP() WHERE business_id = ? AND integration_type = ?", [$businessId, $type]);
            return 'Conexión verificada. La prueba no publica contenido ni envía mensajes.';
        } catch (\Throwable $error) {
            Database::query("UPDATE business_integrations SET test_status = 'error', tested_at = UTC_TIMESTAMP() WHERE business_id = ? AND integration_type = ?", [$businessId, $type]); throw $error;
        }
    }
    private function testSmtp(array $data): void {
        $host = $data['host'] ?? ''; $port = (int) ($data['port'] ?? 465);
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host) || !in_array($port, [465, 587], true)) { throw new \RuntimeException('SMTP requiere un host público y puerto 465 o 587.'); }
        $ips = gethostbynamel($host) ?: [];
        if (!$ips) { throw new \RuntimeException('Host SMTP no disponible.'); }
        foreach ($ips as $ip) { if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) { throw new \RuntimeException('SMTP requiere IP pública.'); } }
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $socket = @stream_socket_client(($port === 465 ? 'ssl' : 'tcp') . '://' . $ips[0] . ':' . $port, $errno, $message, 8, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) { throw new \RuntimeException('No se pudo conectar al servidor SMTP.'); }
        stream_set_timeout($socket, 8);
        $read = static function () use ($socket): int {
            for ($i = 0; $i < 50; $i++) { $line = fgets($socket, 2048); if ($line === false) { return 0; } if (isset($line[3]) && $line[3] === ' ') { return (int) substr($line, 0, 3); } } return 0;
        };
        try {
            if ($read() !== 220) { throw new \RuntimeException('Respuesta SMTP inválida.'); }
            fwrite($socket, "EHLO innovaos.local\r\n"); if ($read() !== 250) { throw new \RuntimeException('SMTP rechazó EHLO.'); }
            if ($port === 587) {
                fwrite($socket, "STARTTLS\r\n");
                if ($read() !== 220 || !stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { throw new \RuntimeException('SMTP no permite TLS seguro.'); }
                fwrite($socket, "EHLO innovaos.local\r\n"); if ($read() !== 250) { throw new \RuntimeException('SMTP rechazó EHLO seguro.'); }
            }
            if (empty($data['username']) || empty($data['password'])) { throw new \RuntimeException('Faltan credenciales SMTP.'); }
            fwrite($socket, "AUTH LOGIN\r\n"); if ($read() !== 334) { throw new \RuntimeException('SMTP no admite AUTH LOGIN.'); }
            fwrite($socket, base64_encode($data['username']) . "\r\n"); if ($read() !== 334) { throw new \RuntimeException('SMTP rechazó usuario.'); }
            fwrite($socket, base64_encode($data['password']) . "\r\n"); if ($read() !== 235) { throw new \RuntimeException('SMTP rechazó credenciales.'); }
            fwrite($socket, "QUIT\r\n");
        } finally { fclose($socket); }
    }
}
