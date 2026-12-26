<?php
declare(strict_types=1);
namespace App\Services;
abstract class JsonCrmAdapter implements CrmAdapterInterface {
    public function __construct(protected array $settings) {}
    public static function defaults(): array {
        return ['url'=>'','records_path'=>'','list_path'=>'data','auth_mode'=>'bearer','auth_header'=>'X-API-Key','api_key'=>'','webhook_token'=>'','field_map'=>array_combine(CrmData::FIELDS,CrmData::FIELDS),'status_map'=>['open'=>'open','won'=>'won','lost'=>'lost']];
    }
    public static function validateSettings(array $s): array {
        $s=array_replace(self::defaults(),$s);
        $url=parse_url($s['url']);
        if(!$url||($url['scheme']??'')!=='https'||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['fragment'])||isset($url['query'])||(isset($url['port'])&&$url['port']!==443)) { throw new \InvalidArgumentException('La URL base debe ser HTTPS, puerto 443, sin credenciales, consulta ni fragmento.'); }
        if(!is_string($s['records_path'])||strlen($s['records_path'])>1000||preg_match('/[\r\n#]/',$s['records_path'])||str_contains($s['records_path'],'://')||str_starts_with($s['records_path'],'//')) { throw new \InvalidArgumentException('Ruta de registros inválida; usa una ruta relativa a la URL base.'); }
        if(!in_array($s['auth_mode'],['bearer','api_key'],true)||!is_string($s['auth_header'])||!preg_match('/^[A-Za-z][A-Za-z0-9-]{0,60}$/D',$s['auth_header'])||in_array(strtolower($s['auth_header']),['host','cookie','content-length','connection','transfer-encoding'],true)) { throw new \InvalidArgumentException('Autenticación o cabecera de API Key inválida.'); }
        StrategyData::text($s['api_key'],2000);
        if(preg_match('/[\x00-\x20\x7F]/',$s['api_key'])) { throw new \InvalidArgumentException('Token API inválido.'); }
        if(!is_string($s['webhook_token'])||!preg_match('/^[A-Za-z0-9_-]{32,128}$/D',$s['webhook_token'])) { throw new \InvalidArgumentException('Secreto webhook: 32–128 caracteres alfanuméricos, guion o guion bajo.'); }
        self::path($s['list_path']);
        if(!is_array($s['field_map'])||array_is_list($s['field_map'])||!isset($s['field_map']['external_id'])) { throw new \InvalidArgumentException('El mapeo debe ser un objeto con external_id.'); }
        foreach($s['field_map'] as $field=>$path) { if(!in_array($field,CrmData::FIELDS,true)) { throw new \InvalidArgumentException('Campo CRM desconocido: '.$field); } self::path($path,false); }
        if(!is_array($s['status_map'])||!$s['status_map']) { throw new \InvalidArgumentException('Mapea estados a open/won/lost.'); }
        foreach($s['status_map'] as $from=>$to) { if(strlen((string)$from)>190||!in_array($to,['open','won','lost'],true)) { throw new \InvalidArgumentException('Mapeo de estados inválido.'); } }
        return $s;
    }
    private static function path(mixed $p,bool $empty=true): void {
        if(!is_string($p)||strlen($p)>200||(!$empty&&$p==='')||($p!==''&&!preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/D',$p))) { throw new \InvalidArgumentException('Ruta JSON inválida; usa claves separadas por puntos e índices numéricos.'); }
    }
    private static function value(array $data,string $path,bool &$found): mixed {
        $v=$data; foreach(explode('.',$path) as $key) { if(!is_array($v)||!array_key_exists($key,$v)) { $found=false; return null; } $v=$v[$key]; } $found=true; return $v;
    }
    public function fetch(): array {
        if(PHP_SAPI!=='cli') { throw new \RuntimeException('Sincroniza por cron.'); }
        $s=self::validateSettings($this->settings);
        $url=rtrim($s['url'],'/').($s['records_path']!==''?'/'.ltrim($s['records_path'],'/'):'');
        $headers=['Accept: application/json',$s['auth_mode']==='bearer'?'Authorization: Bearer '.$s['api_key']:$s['auth_header'].': '.$s['api_key']];
        $r=(new HttpClient())->request($url,'GET',$headers,null,1048576);
        if($r['status']<200||$r['status']>=300) { throw new \RuntimeException('El CRM respondió HTTP '.$r['status'].'.'); }
        $payload=json_decode($r['body'],true,40,JSON_THROW_ON_ERROR);
        if(!is_array($payload)) { throw new \RuntimeException('Respuesta JSON inválida.'); }
        return $this->normalize($payload,gmdate('Y-m-d H:i:s'));
    }
    public function normalize(array $payload,string $receivedAt): array {
        $s=array_replace(self::defaults(),$this->settings); $list=$payload;
        $found=false;
        if($s['list_path']!=='') { self::path($s['list_path']); $list=self::value($payload,$s['list_path'],$found); if(!$found) { throw new \InvalidArgumentException('No se encontró la lista JSON configurada.'); } }
        if(!is_array($list)||!array_is_list($list)||count($list)>500) { throw new \InvalidArgumentException('Se requiere una lista JSON de hasta 500 registros.'); }
        $rows=[]; foreach($list as $item) {
            if(!is_array($item)||array_is_list($item)) { throw new \InvalidArgumentException('Registro JSON inválido.'); }
            $mapped=[]; foreach($s['field_map'] as $field=>$path) { self::path($path,false); $v=self::value($item,$path,$found); if($found) { $mapped[$field]=$v; } }
            if(isset($mapped['opportunity_status'])) {
                if(!is_string($mapped['opportunity_status'])&&!is_int($mapped['opportunity_status'])) { throw new \InvalidArgumentException('El estado remoto debe ser texto o entero.'); }
                $mapped['opportunity_status']=$s['status_map'][(string)$mapped['opportunity_status']]??throw new \InvalidArgumentException('Estado remoto sin mapeo.');
            }
            $rows[]=CrmData::record($mapped,$receivedAt);
        } return $rows;
    }
}
