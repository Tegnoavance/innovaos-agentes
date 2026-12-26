<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
final class CopyAsset {
    public const TYPES=['landing_page'=>'Landing Page','ads_ab'=>'Anuncios A/B','video_script'=>'Guion de video corto','whatsapp_followup'=>'Seguimiento comercial'];
    public static function fields(string $type): array {
        return match($type) {
            'landing_page'=>['hero'=>'Hero','problem'=>'Problema','solution'=>'Solución','benefits'=>'Beneficios','packages'=>'Paquetes','faq'=>'Preguntas frecuentes','cta'=>'Llamada a la acción'],
            'ads_ab'=>['variants'=>'Variaciones A/B'],
            'video_script'=>['hook_3s'=>'Gancho de los primeros 3 segundos','development'=>'Desarrollo','closing'=>'Cierre'],
            'whatsapp_followup'=>['messages'=>'Secuencia de seguimiento'],
            default=>throw new \InvalidArgumentException('Tipo de pieza inválido.')
        };
    }
    private static function rows(string $field): ?array {
        return match($field) {
            'benefits'=>['benefit'], 'packages'=>['name','price','includes'], 'faq'=>['question','answer'],
            'variants'=>['hook','body','cta'], 'messages'=>['timing','message','cta'], default=>null
        };
    }
    public static function schema(string $type): array {
        $props=['title'=>['type'=>'string']];
        foreach(self::fields($type) as $field=>$label) {
            $keys=self::rows($field);
            $props[$field]=$keys ? ['type'=>'array','items'=>self::object(array_fill_keys($keys,['type'=>'string']))] : ['type'=>'string'];
        }
        return self::object($props);
    }
    private static function object(array $props): array { return ['type'=>'object','properties'=>$props,'required'=>array_keys($props),'additionalProperties'=>false]; }
    public static function validate(string $type,array $data): array {
        $out=['title'=>StrategyData::text($data['title']??null,190)];
        foreach(self::fields($type) as $field=>$label) {
            $keys=self::rows($field); $value=$data[$field]??null;
            if(!$keys) { $out[$field]=StrategyData::text($value,8000); continue; }
            $min=in_array($field,['variants','messages'],true)?2:1;
            if(!is_array($value)||!array_is_list($value)||count($value)<$min||count($value)>10) { throw new \InvalidArgumentException('Revisa la lista: '.$label.' ('.$min.'–10 elementos).'); }
            $out[$field]=[];
            foreach($value as $row) {
                if(!is_array($row)) { throw new \InvalidArgumentException('Cada elemento debe ser un objeto JSON.'); }
                $item=[]; foreach($keys as $key) { $item[$key]=StrategyData::text($row[$key]??null,4000); } $out[$field][]=$item;
            }
        }
        return $out;
    }
    public static function offer(int $id): array {
        $p=Database::query("SELECT p.id,p.month,p.hook_offer,p.focus_services,p.key_messages,p.objections FROM commercial_plans p JOIN approvals_queue a ON a.id=p.approval_id AND a.business_id=p.business_id AND a.agent_key='strategy' AND a.status='approved' WHERE p.business_id=? AND p.is_active_plan=1 AND p.month=? ORDER BY p.id DESC LIMIT 1",[$id,gmdate('Y-m')])->fetch();
        if(!$p) { throw new \RuntimeException('Aprueba un plan comercial activo para el mes actual en /estrategia.'); } return $p;
    }
    public static function exports(string $type,array $data): array {
        $data=self::validate($type,$data);
        $escape=static fn(string $s): string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<article><h1>'.$escape($data['title']).'</h1>'; $plain=$data['title']."\n"; $md='# '.$data['title']."\n\n";
        foreach(self::fields($type) as $field=>$label) {
            $html.='<section><h2>'.$escape($label).'</h2>'; $plain.="\n".$label."\n"; $md.='## '.$label."\n\n";
            if(is_array($data[$field])) {
                $keys=self::rows($field);
                if($field==='packages') { $html.='<table><thead><tr><th>Paquete</th><th>Precio</th><th>Incluye</th></tr></thead><tbody>'; }
                foreach($data[$field] as $i=>$row) {
                    if($field==='packages') { $html.='<tr>'; } else { $html.='<div>'; }
                    $plain.=($i+1).'. '; $md.='### '.($i+1)."\n\n";
                    foreach($keys as $key) {
                        $text=$row[$key]; $tag=$field==='packages'?'td':'p';
                        $html.='<'.$tag.'>'.nl2br($escape($text),false).'</'.$tag.'>'; $plain.=$text."\n"; $md.=$text."\n\n";
                    }
                    $html.=$field==='packages'?'</tr>':'</div>';
                }
                if($field==='packages') { $html.='</tbody></table>'; }
            } else { $text=$data[$field]; $html.='<p>'.nl2br($escape($text),false).'</p>'; $plain.=$text."\n"; $md.=$text."\n\n"; }
            $html.='</section>';
        }
        return ['html'=>$html.'</article>','text'=>$plain,'markdown'=>$md];
    }
}
