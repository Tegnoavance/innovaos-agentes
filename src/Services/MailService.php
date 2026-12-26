<?php
declare(strict_types=1);
namespace App\Services;
final class MailService {
    public function send(int $businessId, string $to, string $from, string $subject, string $html, ?array $image = null): void {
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
            if ($image) {
                $boundary='innovaos_'.bin2hex(random_bytes(16));
                $headers=substr($message,0,strpos($message,'Content-Type:'));
                $message=$headers.'Content-Type: multipart/related; boundary="'.$boundary.'"'."\r\n\r\n--".$boundary."\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($html),76,"\r\n").'--'.$boundary."\r\nContent-Type: ".$image['mime']."\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <campaign-image>\r\nContent-Disposition: inline; filename=\"".$image['name']."\"\r\n\r\n".chunk_split($image['content'],76,"\r\n").'--'.$boundary."--\r\n";
            }
            $write($message . ".\r\n"); $read([250]);
            @fwrite($socket, "QUIT\r\n");
        } finally { fclose($socket); }
    }
    public function configurationHash(int $businessId): string {
        $s=(new IntegrationService())->get($businessId,'smtp'); $provider=$s['email_provider'] ?? 'smtp';
        $fields=$provider==='smtp'?['host','port','username','password','sender']:['email_provider','email_api_key','sender'];
        $values=[]; foreach ($fields as $f) { $values[$f]=(string)($s[$f] ?? ''); }
        $values['provider']=$provider; return hash('sha256',EmailCampaign::json($values));
    }
    public function sendCampaign(int $businessId,int $approvalId,string $to,string $subject,string $html,?array $image=null): void {
        if (PHP_SAPI!=='cli') { throw new \RuntimeException('Los envíos requieren la cola.'); }
        $raw=\App\Core\Database::query("SELECT payload FROM approvals_queue WHERE id=? AND business_id=? AND agent_key='email' AND status='approved'",[$approvalId,$businessId])->fetchColumn();
        $approved=$raw?json_decode($raw,true,64,JSON_THROW_ON_ERROR):[];
        $test=($approved['entity'] ?? '')==='email_test'; $c=$test?($approved['campaign'] ?? []):$approved;
        if ($test && ($approved['delivery_status'] ?? '')!=='sending') { throw new \RuntimeException('La prueba no ha sido reclamada por la cola.'); }
        $recipients=$test?[$approved['recipient'] ?? '']:($c['recipients_json'] ?? []);
        if (is_string($recipients)) { $recipients=json_decode($recipients,true,64,JSON_THROW_ON_ERROR); }
        if ((!$test && ($approved['entity'] ?? '')!=='email_campaign') || !in_array($to,$recipients,true) || $html!==($c['html_body'] ?? null) || $subject!==($test?'[PRUEBA] ':'').($c['chosen_subject'] ?? '') || !hash_equals((string)($c['transport_hash'] ?? ''),$this->configurationHash($businessId))) { throw new \RuntimeException('El envío no coincide con una aprobación vigente.'); }
        if (($image?hash('sha256',$image['content']):null)!==($c['image_hash'] ?? null)) { throw new \RuntimeException('La imagen no coincide con la versión aprobada.'); }
        $s=(new IntegrationService())->get($businessId,'smtp');
        $from=EmailCampaign::address($s['sender'] ?? ''); EmailCampaign::address($to);
        $provider=$s['email_provider'] ?? 'smtp';
        if ($provider==='smtp') { $this->send($businessId,$to,$from,$subject,$html,$image); return; }
        $key=$s['email_api_key'] ?? '';
        if (!$key || preg_match('/[\r\n]/',$key)) { throw new \RuntimeException('Configura una API Key válida de Email.'); }
        $headers=['Content-Type: application/json','Accept: application/json'];
        if ($provider==='brevo') {
            $url='https://api.brevo.com/v3/smtp/email'; $headers[]='api-key: '.$key;
            $data=['sender'=>['email'=>$from],'to'=>[['email'=>$to]],'subject'=>$subject,'htmlContent'=>$html];
            if ($image) { $data['htmlContent']=str_replace('cid:campaign-image','cid:'.$image['name'],$html); $data['attachment']=[['content'=>$image['content'],'name'=>$image['name']]]; }
        } elseif ($provider==='mailchimp') {
            $url='https://mandrillapp.com/api/1.0/messages/send.json';
            $message=['from_email'=>$from,'to'=>[['email'=>$to,'type'=>'to']],'subject'=>$subject,'html'=>$html];
            if ($image) { $message['images']=[['type'=>$image['mime'],'name'=>'campaign-image','content'=>$image['content']]]; }
            $data=['key'=>$key,'message'=>$message,'async'=>false];
        } else { throw new \RuntimeException('Proveedor Email desconocido.'); }
        $r=(new HttpClient())->request($url,'POST',$headers,EmailCampaign::json($data));
        if ($r['status']<200 || $r['status']>=300) { throw new \RuntimeException('Proveedor Email respondió HTTP '.$r['status'].'. Revisa la entrega antes de repetir.'); }
        $body=json_decode($r['body'],true,64,JSON_THROW_ON_ERROR);
        if ($provider==='brevo' ? empty($body['messageId']) : !in_array($body[0]['status'] ?? '',['sent','queued','scheduled'],true)) { throw new \RuntimeException('El proveedor no confirmó la aceptación del correo.'); }
    }
    public function testCampaignConnection(array $s): void {
        $provider=$s['email_provider'] ?? 'smtp'; $key=$s['email_api_key'] ?? '';
        if (!$key || preg_match('/[\r\n]/',$key)) { throw new \RuntimeException('Falta API Key de Email.'); }
        if ($provider==='brevo') { $url='https://api.brevo.com/v3/account'; $method='GET'; $headers=['api-key: '.$key]; $body=null; }
        elseif ($provider==='mailchimp') { $url='https://mandrillapp.com/api/1.0/users/ping.json'; $method='POST'; $headers=['Content-Type: application/json']; $body=EmailCampaign::json(['key'=>$key]); }
        else { throw new \RuntimeException('Proveedor Email inválido.'); }
        $r=(new HttpClient())->request($url,$method,$headers,$body);
        if ($r['status']!==200) { throw new \RuntimeException('No se pudo verificar la API Email.'); }
    }
}
