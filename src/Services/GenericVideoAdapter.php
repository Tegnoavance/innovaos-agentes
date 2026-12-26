<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;

/** Adaptador de contrato configurable; no presupone que Kling, Runway y Veo comparten API. */
final class GenericVideoAdapter implements VideoProviderInterface {
    public function __construct(private int $businessId) {}
    public function settings(): array { return (new IntegrationService())->get($this->businessId,'video'); }
    public static function validateSettings(array $s): void {
        foreach (['url','status_url','test_url'] as $f) {
            $url=str_replace('{task_id}','test',(string)($s[$f]??'')); $p=parse_url($url);
            if (!$p || ($p['scheme']??'')!=='https' || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || (isset($p['port']) && $p['port']!==443)) { throw new \InvalidArgumentException('Configura '.$f.' como URL HTTPS pública sin credenciales.'); }
            if (parse_url($s['url']??'',PHP_URL_HOST)!==$p['host']) { throw new \InvalidArgumentException('Los endpoints de video deben usar el mismo host.'); }
        }
        if (!str_contains($s['status_url'],'{task_id}')) { throw new \InvalidArgumentException('status_url debe contener {task_id}.'); }
        foreach (['api_key','model'] as $f) { if (empty($s[$f]) || !is_string($s[$f]) || strlen($s[$f])>1900 || preg_match('/[\r\n]/',$s[$f])) { throw new \InvalidArgumentException('Configura '.$f.' del proveedor de video.'); } }
        if (strlen($s['model'])>190) { throw new \InvalidArgumentException('Modelo demasiado largo.'); }
        $header=$s['auth_header']??'Authorization';
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9-]{0,60}$/D',$header) || in_array(strtolower($header),['host','content-length','transfer-encoding','connection','content-type'],true)) { throw new \InvalidArgumentException('Cabecera de autenticación inválida.'); }
        if (!in_array($s['auth_scheme']??'Bearer',['Bearer','raw'],true)) { throw new \InvalidArgumentException('Esquema de autenticación inválido.'); }
        foreach (['id_path','status_path','url_path'] as $f) { if (!preg_match('/^[a-zA-Z0-9_.]{1,120}$/D',$s[$f]??'')) { throw new \InvalidArgumentException('Ruta JSON inválida: '.$f); } }
        $template=json_decode($s['request_template']??'',true,32,JSON_THROW_ON_ERROR);
        if (!is_array($template) || array_is_list($template)) { throw new \InvalidArgumentException('La plantilla debe ser un objeto JSON.'); }
    }
    public function fingerprint(): string { $s=$this->settings(); self::validateSettings($s); return hash('sha256',MediaAsset::json($s)); }
    private function request(string $url, ?array $body, array $s): array {
        self::validateSettings($s);
        $header=($s['auth_header']??'Authorization').': '.(($s['auth_scheme']??'Bearer')==='Bearer'?'Bearer ':'').$s['api_key'];
        $r=(new HttpClient())->request($url,$body===null?'GET':'POST',[$header,'Content-Type: application/json','Accept: application/json'],$body===null?null:MediaAsset::json($body));
        if ($r['status']<200 || $r['status']>=300) { throw new \RuntimeException('Proveedor de video respondió HTTP '.$r['status'].'.'); }
        $out=json_decode($r['body'],true,64,JSON_THROW_ON_ERROR);
        if (!is_array($out)) { throw new \RuntimeException('Respuesta de video inválida.'); } return $out;
    }
    public function test(): void {
        $s=$this->settings(); self::validateSettings($s);
        // Exclusivamente GET de salud/perfil configurado; nunca POST de generación.
        $this->request($s['test_url'],null,$s);
    }
    public static function value(array $response, string $path): mixed {
        $v=$response; foreach (explode('.',$path) as $part) { if (!is_array($v) || !array_key_exists($part,$v)) { return null; } $v=$v[$part]; } return $v;
    }
    public static function expand(mixed $value, array $vars): mixed {
        if (is_array($value)) { foreach ($value as $k=>$v) { $value[$k]=self::expand($v,$vars); } return $value; }
        if (is_string($value)) {
            if (array_key_exists($value,$vars)) { return $vars[$value]; }
            foreach ($vars as $k=>$v) { if (is_scalar($v)) { $value=str_replace($k,(string)$v,$value); } }
        }
        return $value;
    }
    public static function normalize(array $r,array $s, ?string $knownId = null): array {
        $id=self::value($r,$s['id_path']) ?? $knownId; $url=self::value($r,$s['url_path']); $state=strtolower((string)self::value($r,$s['status_path']));
        if (in_array($state,['failed','error','canceled','cancelled','rejected'],true)) { throw new \RuntimeException('El proveedor rechazó o falló el video.'); }
        if (in_array($state,['completed','success','succeeded','done'],true) && (!is_string($url) || $url==='')) { throw new \RuntimeException('Tarea completada sin URL de video. Revisa url_path en Integraciones.'); }
        if (is_int($id)) { $id=(string)$id; }
        if ($id!==null && (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,190}$/D',$id))) { throw new \RuntimeException('ID de tarea de video inválido.'); }
        if ((!is_string($url) || $url==='') && !$id) { throw new \RuntimeException('No se recibió URL ni ID de tarea; revisa el contrato del adaptador.'); }
        return ['task_id'=>$id,'url'=>is_string($url)&&$url!==''?$url:null,'status'=>is_string($url)&&$url!==''?'completed':'pending'];
    }
    public function generate(array $asset): array {
        MediaAsset::authorize($asset);
        $s=$this->settings(); self::validateSettings($s);
        $approval=Database::query("SELECT payload FROM approvals_queue WHERE business_id=? AND id=? AND agent_key='design' AND status='approved'",[$this->businessId,(int)$asset['execution_approval_id']])->fetchColumn();
        $approved=$approval?json_decode($approval,true,64,JSON_THROW_ON_ERROR):[];
        $snapshot=MediaAsset::snapshot($asset,'media_video_execution');
        if (!MediaAsset::same($approved['snapshot']??null,$snapshot) || !hash_equals($approved['config_hash']??'',hash('sha256',MediaAsset::json($s)))) { throw new \RuntimeException('Falta confirmación explícita del guion o cambió la integración de video.'); }
        $prompt=$asset['prompt']."\nGuion y storyboard: ".$asset['video_script_json']."\nSILENT VIDEO. NO AUDIO. NO MUSIC.";
        $body=self::expand(json_decode($s['request_template'],true,32,JSON_THROW_ON_ERROR),['{{model}}'=>$s['model'],'{{prompt}}'=>$prompt,'{{aspect_ratio}}'=>$asset['format'],'{{storyboard}}'=>json_decode($asset['video_script_json'],true),'{{audio}}'=>false]);
        return (new LLMClient())->mediaRequest($this->businessId,'video',$s['model'],(int)$asset['execution_approval_id'],fn()=>self::normalize($this->request($s['url'],$body,$s),$s));
    }
    public function status(string $taskId): array {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,190}$/D',$taskId)) { throw new \RuntimeException('ID de tarea inválido.'); }
        $s=$this->settings(); self::validateSettings($s);
        $out=self::normalize($this->request(str_replace('{task_id}',rawurlencode($taskId),$s['status_url']),null,$s),$s,$taskId);
        $out['task_id']=$taskId; return $out;
    }
}
