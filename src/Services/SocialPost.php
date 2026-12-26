<?php
declare(strict_types=1);
namespace App\Services;
final class SocialPost {
    public const FIELDS=['post_date','network','type','format','objective','hook','copy','cta','hashtags','freepik_query','visual_brief'];
    public static function prepare(array $data,array $calendar): array {
        $out=[];
        foreach(self::FIELDS as $f) {
            $v=$data[$f]??null;
            if(!is_string($v)||trim($v)===''||strlen($v)>10000||!preg_match('//u',$v)) { throw new \InvalidArgumentException('Campo inválido: '.$f); }
            $out[$f]=trim($v);
        }
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$out['post_date']);
        if(!$d||$d->format('Y-m-d')!==$out['post_date']||(int)$d->format('n')!==(int)$calendar['month']||(int)$d->format('Y')!==(int)$calendar['year']) { throw new \InvalidArgumentException('Fecha fuera del mes seleccionado.'); }
        foreach(['network'=>['Facebook','Instagram','Ambos'],'type'=>['organico','pauta'],'format'=>['Post 4:5','Carrusel','Reel','Historia']] as $k=>$values) { if(!in_array($out[$k],$values,true)) { throw new \InvalidArgumentException('Opción inválida: '.$k); } }
        return $out;
    }
    public static function snapshot(array $p): array { return ['entity'=>'social_post','post_id'=>(int)$p['id'],'calendar_id'=>(int)$p['calendar_id']]+array_intersect_key($p,array_flip(self::FIELDS)); }
}
