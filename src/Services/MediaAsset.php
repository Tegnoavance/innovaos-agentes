<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;

final class MediaAsset {
    public const FORMATS = ['4:5','1:1','9:16','16:9'];
    public const PROVIDERS = ['freepik_stock','freepik_ai','openai_image','video'];
    public static function json(mixed $value): string { return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
    public static function same(mixed $left, mixed $right): bool {
        // MySQL JSON puede reordenar claves de objetos; las listas conservan su orden.
        $canonical = static function (mixed $v) use (&$canonical): mixed {
            if (is_array($v)) { if (!array_is_list($v)) { ksort($v); } foreach ($v as $k=>$part) { $v[$k]=$canonical($part); } } return $v;
        };
        return $canonical($left) === $canonical($right);
    }
    public static function text(mixed $value, int $max = 10000): string {
        if (!is_string($value) || strlen($value) > $max || !preg_match('//u',$value)) { throw new \InvalidArgumentException('Texto inválido.'); }
        return trim($value);
    }
    public static function options(array $data): array {
        $provider = $data['provider'] ?? 'freepik_stock'; $format = $data['format'] ?? '4:5';
        if (!in_array($provider,self::PROVIDERS,true) || !in_array($format,self::FORMATS,true)) { throw new \InvalidArgumentException('Proveedor o formato inválido.'); }
        $engine = match ($provider) {
            'freepik_ai' => $data['engine'] ?? 'mystic', 'openai_image' => 'gpt-image-1',
            'video' => 'configured', default => 'stock',
        };
        if ($provider === 'freepik_ai' && !in_array($engine,['mystic','flux','magnific'],true)) { throw new \InvalidArgumentException('Motor Freepik inválido.'); }
        return ['provider'=>$provider,'format'=>$format,'engine'=>$engine];
    }
    public static function source(int $businessId, int $approvalId): array {
        $a = Database::query("SELECT * FROM approvals_queue WHERE business_id=? AND id=? AND status='approved'",[$businessId,$approvalId])->fetch();
        if (!$a) { throw new \RuntimeException('El origen requiere una aprobación vigente de este negocio.'); }
        $p = json_decode($a['payload'],true,64,JSON_THROW_ON_ERROR);
        if (!is_array($p)) { throw new \RuntimeException('Origen inválido.'); }
        $entity = $p['entity'] ?? $p['entity_type'] ?? '';
        $origin = match (true) {
            $a['agent_key'] === 'seo' && $entity === 'blog' => 'blog',
            $a['agent_key'] === 'content' && $entity === 'blog' => 'blog',
            $a['agent_key'] === 'social' && $entity === 'social_post' => 'social',
            $a['agent_key'] === 'news_radar' && $entity === 'news' => 'news',
            $a['agent_key'] === 'email' && in_array($entity,['email','email_campaign'],true) => 'email',
            default => throw new \RuntimeException('Solo se aceptan blogs, piezas sociales, emails o noticias aprobados.'),
        };
        $table = match ($origin) { 'social'=>'social_posts','news'=>'news_items',default=>$a['agent_key']==='seo'?'seo_articles':null };
        if ($table) {
            $sourceId = Database::query("SELECT id FROM $table WHERE business_id=? AND approval_id=?",[$businessId,$approvalId])->fetchColumn();
            if (!$sourceId) { throw new \RuntimeException('No se encontró la pieza aprobada.'); }
        } else {
            // Email/Contenido aún no tienen tabla propia: ID estable de su aprobación.
            $sourceId = $approvalId;
        }
        $fields = ['h1_title','html_content','image_prompts_json','objective','hook','copy','cta','hashtags','freepik_query','visual_brief','format','network','type','summary','html','subject','body','text','title','content'];
        $content = array_intersect_key($p,array_flip($fields));
        if (!$content) { throw new \RuntimeException('La aprobación no contiene contenido editorial.'); }
        return ['origin'=>$origin,'source_id'=>(int)$sourceId,'approval_id'=>$approvalId,'title'=>$a['title'],'content'=>$content,'hash'=>hash('sha256',$a['payload'])];
    }
    public static function authorize(array $asset): array {
        $source = self::source((int)$asset['business_id'],(int)$asset['source_approval_id']);
        $stored = json_decode($asset['source_snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        if (!hash_equals($stored['hash'] ?? '',$source['hash'])) { throw new \RuntimeException('La versión de origen cambió. Genera una propuesta nueva desde la aprobación actual.'); }
        return $source;
    }
    public static function create(int $businessId, int $approvalId, array $data, string $key): int {
        $options = self::options($data); $source = self::source($businessId,$approvalId);
        $brand = Database::query('SELECT brand_palette,brand_style,voice_tone,restrictions FROM businesses WHERE id=?',[$businessId])->fetch();
        if (!$brand) { throw new \RuntimeException('Negocio no disponible.'); }
        Database::query('INSERT INTO media_assets (business_id,origin,source_id,source_approval_id,source_snapshot_json,provider,engine,format,prompt,query,brand_json,request_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',[$businessId,$source['origin'],$source['source_id'],$approvalId,self::json($source),$options['provider'],$options['engine'],$options['format'],'','',self::json($brand),$key]);
        return (int)Database::connection()->lastInsertId();
    }
    public static function get(int $businessId, int $id, bool $lock = false): array {
        $row = Database::query('SELECT * FROM media_assets WHERE business_id=? AND id=?'.($lock?' FOR UPDATE':''),[$businessId,$id])->fetch();
        if (!$row) { throw new \RuntimeException('Propuesta no disponible.'); } return $row;
    }
    public static function queue(int $businessId, array $payload): void {
        Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,'design','agent',?)",[$businessId,self::json($payload)]);
    }
    public static function snapshot(array $a, string $entity = 'media'): array {
        return ['entity'=>$entity,'asset_id'=>(int)$a['id'],'origin'=>$a['origin'],'source_id'=>(int)$a['source_id'],'source_approval_id'=>(int)$a['source_approval_id'],'provider'=>$a['provider'],'engine'=>$a['engine'],'format'=>$a['format'],'prompt'=>$a['prompt'],'query'=>$a['query'],'brand'=>json_decode($a['brand_json'],true),'file_path'=>$a['file_path'],'video_script'=>json_decode($a['video_script_json'] ?? 'null',true)];
    }
    public static function proposal(int $businessId, int $id, string $status): void {
        $db = Database::connection(); $db->beginTransaction();
        try {
            $a = self::get($businessId,$id,true);
            $snapshot = self::snapshot($a);
            Database::query("INSERT INTO approvals_queue (business_id,agent_key,title,payload) VALUES (?,'design',?,?)",[$businessId,($status==='script_ready'?'Guion y storyboard':'Diseño').' #'.$id.' · '.$a['origin'],self::json($snapshot)]);
            $approvalId = (int)$db->lastInsertId();
            Database::query('UPDATE media_assets SET status=?,approval_id=?,error_message=NULL,version=version+1 WHERE id=? AND business_id=?',[$status,$approvalId,$id,$businessId]);
            $db->commit();
        } catch (\Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } throw $e; }
    }
    public static function script(array $script): array {
        $narration = self::text($script['script'] ?? null,10000);
        $scenes = $script['storyboard'] ?? null;
        if (!$narration || !is_array($scenes) || !array_is_list($scenes) || count($scenes)<1 || count($scenes)>12) { throw new \RuntimeException('Guion/storyboard inválido.'); }
        $total=0; $out=[];
        foreach ($scenes as $scene) {
            if (!is_array($scene) || !is_int($scene['seconds'] ?? null) || $scene['seconds']<1 || $scene['seconds']>30) { throw new \RuntimeException('Duración de escena inválida.'); }
            $total += $scene['seconds']; $row=['seconds'=>$scene['seconds']];
            foreach (['visual','camera','on_screen_text'] as $f) { $row[$f]=self::text($scene[$f]??null,2000); }
            if ($row['visual']==='') { throw new \RuntimeException('La escena requiere descripción visual.'); } $out[]=$row;
        }
        if ($total>120) { throw new \RuntimeException('El video debe durar como máximo 120 segundos.'); }
        return ['script'=>$narration,'storyboard'=>$out,'audio'=>false];
    }
}
