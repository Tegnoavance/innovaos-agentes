<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
final class StrategyData {
    public static function text(mixed $v,int $max=2000): string {
        if(!is_string($v)||trim($v)===''||strlen($v)>$max||!preg_match('//u',$v)) { throw new \InvalidArgumentException('Texto obligatorio inválido o demasiado largo.'); } return trim($v);
    }
    public static function month(mixed $v): string {
        $v=self::text($v,7); if(!preg_match('/^(20[2-9][0-9]|2100)-(0[1-9]|1[0-2])$/D',$v)) { throw new \InvalidArgumentException('Mes inválido.'); } return $v;
    }
    public static function json(mixed $v): string { return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); }
    public static function brief(array $op): string {
        $parts=[];
        foreach(['title','pain','keyword','intent','angle','evidence'] as $field) {
            $text=substr((string)($op[$field]??''),0,260);
            while(!preg_match('//u',$text)) { $text=substr($text,0,-1); }
            $parts[]=$field.': '.$text;
        }
        return implode("\n",$parts);
    }
    public static function strings(mixed $v,int $min=1,int $max=20): array {
        if(!is_array($v)||!array_is_list($v)||count($v)<$min||count($v)>$max) { throw new \InvalidArgumentException('Lista inválida.'); } return array_map(static fn($s)=>self::text($s),$v);
    }
    public static function plan(array $v): array {
        $r=['hook_offer'=>self::text($v['hook_offer']??null)];
        foreach(['focus_services','key_messages','objections','weekly_priorities'] as $f) { $r[$f]=self::strings($v[$f]??null,$f==='weekly_priorities'?4:1,$f==='weekly_priorities'?5:20); } return $r;
    }
    public static function schema(array $texts,array $lists): array {
        $p=[]; foreach($texts as $f) { $p[$f]=['type'=>'string']; } foreach($lists as $f) { $p[$f]=['type'=>'array','items'=>['type'=>'string']]; }
        return ['type'=>'object','properties'=>$p,'required'=>array_keys($p),'additionalProperties'=>false];
    }
    public static function queue(int $id,string $key,array $payload): void {
        if(!in_array($key,['research','strategy','seo','social'],true)) { throw new \InvalidArgumentException('Destino inválido.'); }
        if(!Database::query('SELECT is_active FROM agents_config WHERE business_id=? AND agent_key=?',[$id,$key])->fetchColumn()||!\App\Agents\AgentRegistry::get($key,$id)->checkRequirements()['ready']) { throw new \RuntimeException('Activa y configura el agente destino y sus conexiones.'); }
        Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,?,'agent',?)",[$id,$key,self::json($payload)]);
    }
}
