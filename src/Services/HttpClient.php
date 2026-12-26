<?php
declare(strict_types=1);
namespace App\Services;
final class HttpClient {
    // HTTPS, sin redirecciones, IP pública fijada para impedir SSRF y DNS rebinding.
    public function request(string $url, string $method = 'GET', array $headers = [], ?string $body = null, int $limit = 2097152): array {
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) { throw new \RuntimeException('Utiliza una URL HTTPS pública con puerto 443 y sin credenciales.'); }
        $host = $parts['host'];
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host)) { throw new \RuntimeException('Host inválido.'); }
        $ips = gethostbynamel($host) ?: [];
        if (!$ips) { throw new \RuntimeException('No se pudo resolver el servidor.'); }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || str_starts_with($ip, '169.254.')) { throw new \RuntimeException('La conexión requiere una dirección pública.'); }
        }
        $curl = curl_init($url); $response = ''; $overflow = false;
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 45, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]], CURLOPT_PROXY => '',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$overflow, $limit): int {
                if (strlen($response) + strlen($chunk) > $limit) { $overflow = true; return 0; }
                $response .= $chunk; return strlen($chunk);
            }]);
        if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, $body); }
        $ok = curl_exec($curl); $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
        if ($overflow) { throw new \RuntimeException('La respuesta excede el tamaño permitido.'); }
        if ($ok === false) { throw new \RuntimeException('No se pudo completar la conexión segura.'); }
        return ['status' => $status, 'body' => $response];
    }
}
