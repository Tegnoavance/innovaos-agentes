<?php
declare(strict_types=1);
namespace App\Services;
final class CryptoService {
    private string $key;
    public function __construct() {
        $key = base64_decode((string) config('APP_KEY'), true);
        if ($key === false || strlen($key) !== 32) { throw new \RuntimeException('APP_KEY debe contener 32 bytes codificados en base64.'); }
        $this->key = $key;
    }
    public function encrypt(string $plaintext): string {
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plaintext, 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) { throw new \RuntimeException('No se pudo cifrar.'); }
        $body = $iv . $cipher;
        return base64_encode(hash_hmac('sha256', $body, $this->macKey(), true) . $body);
    }
    public function decrypt(string $encoded): string {
        $data = base64_decode($encoded, true);
        if ($data === false || strlen($data) < 64) { throw new \RuntimeException('Credencial cifrada inválida.'); }
        $body = substr($data, 32);
        if (!hash_equals(substr($data, 0, 32), hash_hmac('sha256', $body, $this->macKey(), true))) { throw new \RuntimeException('La credencial no supera la verificación de integridad.'); }
        $plain = openssl_decrypt(substr($body, 16), 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, substr($body, 0, 16));
        if ($plain === false) { throw new \RuntimeException('No se pudo descifrar.'); } return $plain;
    }
    private function macKey(): string { return hash_hmac('sha256', 'innovaos:credential:mac:v1', $this->key, true); }
}
