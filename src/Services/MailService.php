<?php
declare(strict_types=1);
namespace App\Services;
final class MailService {
    public function send(int $businessId, string $to, string $from, string $subject, string $html): void {
        if (PHP_SAPI !== 'cli') { throw new \RuntimeException('Los correos se procesan únicamente en la cola.'); }
        foreach ([$to,$from] as $address) { if (!filter_var($address, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $address)) { throw new \InvalidArgumentException('Dirección de correo inválida.'); } }
        $data = (new IntegrationService())->get($businessId, 'smtp');
        $host = $data['host'] ?? ''; $port = (int) ($data['port'] ?? 465);
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host) || !in_array($port, [465,587], true)) { throw new \RuntimeException('SMTP requiere host público y puerto TLS 465 o 587.'); }
        $ips = gethostbynamel($host) ?: [];
        if (!$ips) { throw new \RuntimeException('No se pudo resolver SMTP.'); }
        foreach ($ips as $ip) { if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) { throw new \RuntimeException('SMTP requiere una IP pública.'); } }
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $socket = @stream_socket_client(($port === 465 ? 'ssl' : 'tcp') . '://' . $ips[0] . ':' . $port, $errno, $error, 8, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) { throw new \RuntimeException('No se pudo conectar a SMTP.'); }
        stream_set_timeout($socket, 10);
        $read = static function (array $expected) use ($socket): void {
            for ($i = 0; $i < 50; $i++) {
                $line = fgets($socket, 2048); if ($line === false) { break; }
                if (isset($line[3]) && $line[3] === ' ') { if (in_array((int) substr($line, 0, 3), $expected, true)) { return; } break; }
            }
            throw new \RuntimeException('SMTP no confirmó la operación. Comprueba la entrega antes de reintentar.');
        };
        $write = static function (string $text) use ($socket): void {
            while ($text !== '') { $n = fwrite($socket, $text); if (!$n) { throw new \RuntimeException('Se interrumpió la escritura SMTP.'); } $text = substr($text, $n); }
        };
        $command = static function (string $line, array $expected) use ($write,$read): void { $write($line . "\r\n"); $read($expected); };
        try {
            $read([220]); $command('EHLO innovaos.local', [250]);
            if ($port === 587) {
                $command('STARTTLS', [220]);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { throw new \RuntimeException('SMTP requiere TLS verificado.'); }
                $command('EHLO innovaos.local', [250]);
            }
            if (empty($data['username']) || empty($data['password'])) { throw new \RuntimeException('Faltan credenciales SMTP.'); }
            $command('AUTH LOGIN', [334]); $command(base64_encode($data['username']), [334]); $command(base64_encode($data['password']), [235]);
            $command('MAIL FROM:<' . $from . '>', [250]); $command('RCPT TO:<' . $to . '>', [250,251]); $command('DATA', [354]);
            $message = 'Date: ' . gmdate('D, d M Y H:i:s O') . "\r\nMessage-ID: <" . bin2hex(random_bytes(16)) . "@innovaos.local>\r\nFrom: " . $from . "\r\nTo: " . $to . "\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html), 76, "\r\n");
            $write($message . ".\r\n"); $read([250]);
            @fwrite($socket, "QUIT\r\n");
        } finally { fclose($socket); }
    }
}
