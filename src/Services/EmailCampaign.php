<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;

final class EmailCampaign {
    public static function json(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    public static function text(mixed $value, int $max): string {
        if (!is_string($value) || trim($value)==='' || strlen($value)>$max || !preg_match('//u',$value) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$value)) { throw new \InvalidArgumentException('Texto de campaña vacío o fuera de límites.'); }
        return trim($value);
    }
    public static function address(string $value): string {
        if (strlen($value)>190 || !filter_var($value,FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/',$value)) { throw new \InvalidArgumentException('Correo inválido.'); } return $value;
    }
    public static function source(int $businessId, array $p): array {
        $origin = $p['origin'] ?? (isset($p['news_item_id']) ? 'news' : (isset($p['article_id']) ? 'blog' : 'offer'));
        $id = (int)($p['source_id'] ?? $p['news_item_id'] ?? $p['article_id'] ?? 0);
        if (isset($p['approval_id']) && !isset($p['origin'])) {
            $q=Database::query('SELECT agent_key,payload FROM approvals_queue WHERE id=? AND business_id=? AND status=\'approved\'',[(int)$p['approval_id'],$businessId])->fetch();
            if (!$q) { throw new \RuntimeException('Origen aprobado no disponible.'); }
            $data=json_decode($q['payload'],true,64,JSON_THROW_ON_ERROR);
            if ($q['agent_key']==='seo') { $origin='blog'; $id=(int)Database::query('SELECT id FROM seo_articles WHERE business_id=? AND approval_id=?',[$businessId,(int)$p['approval_id']])->fetchColumn(); }
            elseif ($q['agent_key']==='news_radar') { $origin='news'; $id=(int)($data['item_id'] ?? 0); }
        }
        if ($origin==='blog') {
            $r=Database::query("SELECT s.h1_title AS title,s.html_content AS content FROM seo_articles s JOIN approvals_queue q ON q.id=s.approval_id AND q.business_id=s.business_id AND q.agent_key='seo' AND q.status='approved' WHERE s.business_id=? AND s.id=?",[$businessId,$id])->fetch();
        } elseif ($origin==='news') {
            $r=Database::query('SELECT title,summary AS content,original_url AS url FROM news_items WHERE business_id=? AND id=?',[$businessId,$id])->fetch();
        } elseif ($origin==='offer') {
            $r=['title'=>self::text($p['brief'] ?? $p['topic'] ?? $p['title'] ?? '',4000)]; $id=0;
        } else { throw new \InvalidArgumentException('Origen inválido.'); }
        if (!$r) { throw new \RuntimeException('Origen no disponible para este negocio.'); }
        return ['origin'=>$origin,'source_id'=>$id ?: null,'data'=>$r];
    }
    public static function utm(string $url, array $params): string {
        if (!NewsHtml::safeUrl($url) || str_contains($url,"\r") || str_contains($url,"\n")) { throw new \InvalidArgumentException('CTA requiere URL HTTP(S) válida.'); }
        $parts=explode('#',$url,2); $base=explode('?',$parts[0],2); $query=[];
        parse_str($base[1] ?? '',$query); $query=array_merge($query,$params);
        return $base[0].'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986).(isset($parts[1])?'#'.$parts[1]:'');
    }
    public static function image(int $businessId, int $assetId): ?array {
        if (!$assetId) { return null; }
        $r=Database::query("SELECT m.file_path FROM media_assets m JOIN approvals_queue q ON q.id=m.approval_id AND q.business_id=m.business_id AND q.agent_key='design' AND q.status='approved' WHERE m.id=? AND m.business_id=? AND m.status='approved'",[$assetId,$businessId])->fetch();
        if (!$r || !$r['file_path']) { throw new \RuntimeException('Selecciona una imagen aprobada del Agente 6.'); }
        $path=MediaStorage::resolve($businessId,$r['file_path']); $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime,['image/jpeg','image/png'],true) || filesize($path)>2097152) { throw new \RuntimeException('Email admite una imagen JPEG/PNG de hasta 2 MiB.'); }
        return ['mime'=>$mime,'content'=>base64_encode((string)file_get_contents($path)),'name'=>'campana.'.($mime==='image/png'?'png':'jpg')];
    }
    public static function render(array $r, array $business, array $branding, string $cta, array $utm, bool $image): string {
        $subjects=$r['subjects'] ?? null;
        if (!is_array($subjects) || !array_is_list($subjects) || count($subjects)!==3) { throw new \RuntimeException('La IA debe devolver tres asuntos.'); }
        foreach ($subjects as $subject) { self::text($subject,300); }
        if (count(array_unique(array_map('trim',$subjects)))!==3) { throw new \RuntimeException('Los tres asuntos deben ser distintos.'); }
        $preheader=self::text($r['preheader'] ?? '',500); $title=self::text($r['title'] ?? '',300);
        $body=SeoHtml::clean(self::text($r['html_body'] ?? '',60000));
        if (trim(strip_tags($body))==='') { throw new \RuntimeException('La campaña debe contener texto editorial.'); }
        $doc=SeoHtml::document($body);
        foreach ($doc->getElementsByTagName('a') as $a) { $a->setAttribute('href',self::utm($a->getAttribute('href'),$utm)); }
        $body=''; foreach ($doc->getElementsByTagName('body')->item(0)?->childNodes ?? [] as $node) { $body.=$doc->saveHTML($node); }
        preg_match('/#[a-fA-F0-9]{6}\b/',(string)($business['brand_palette'] ?? ''),$colors); $color=$colors[0] ?? '#0f766e';
        $logo=$branding['logo_url'] ?? ''; $logoHtml='';
        if ($logo!=='') { if (!NewsHtml::safeUrl($logo) || !str_starts_with($logo,'https://')) { throw new \InvalidArgumentException('Logo requiere una URL HTTPS.'); } $logoHtml='<img src="'.e($logo).'" alt="'.e($business['name']).'" width="160" style="max-width:100%;height:auto">'; }
        $label=self::text($r['cta_label'] ?? '',120);
        return '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).'</title><style>@media(max-width:640px){.card{width:100%!important}.pad{padding:18px!important}}a{color:'.$color.'}img{max-width:100%;height:auto}</style></head><body style="margin:0;background:#f1f5f9;font-family:Arial,sans-serif;color:#1e293b"><div style="display:none;max-height:0;overflow:hidden">'.e($preheader).'</div><table role="presentation" width="100%"><tr><td align="center"><table role="presentation" width="600" class="card" style="width:100%;max-width:600px;background:#fff"><tr><td class="pad" style="padding:32px;border-top:6px solid '.$color.'">'.$logoHtml.'<p>'.e($business['name']).'</p><h1>'.e($title).'</h1>'.($image?'<img src="cid:campaign-image" alt="Imagen de la campaña" width="536" style="width:100%;height:auto">':'').$body.'<p><a style="display:inline-block;background:'.$color.';color:#fff;padding:14px 24px;text-decoration:none;border-radius:6px" href="'.e(self::utm($cta,$utm)).'">'.e($label).'</a></p><hr><p style="font-size:12px">'.e($business['name']).' · Envío controlado. Para dejar de recibir correos, responde solicitando tu baja.</p></td></tr></table></td></tr></table></body></html>';
    }
    public static function get(int $businessId, int $id, bool $lock=false): array {
        $r=Database::query('SELECT * FROM email_campaigns WHERE id=? AND business_id=?'.($lock?' FOR UPDATE':''),[$id,$businessId])->fetch();
        if (!$r) { throw new \RuntimeException('Campaña no disponible.'); } return $r;
    }
    public static function snapshot(array $c): array {
        $keys=['id','type','origin','source_id','source_json','subjects_json','chosen_subject','preheader','html_body','utm_params','media_asset_id','image_hash','recipients_json','transport_hash'];
        // Campos editoriales compatibles con el contrato de origen Email del Agente 6.
        $s=['entity'=>'email_campaign','subject'=>$c['chosen_subject'] ?? '', 'html'=>$c['html_body'] ?? ''];
        foreach ($keys as $k) { $v=$c[$k] ?? null; if (in_array($k,['source_json','subjects_json','utm_params','recipients_json'],true) && is_string($v)) { $v=json_decode($v,true,64,JSON_THROW_ON_ERROR); } if (in_array($k,['id','source_id','media_asset_id'],true) && $v!==null) { $v=(int)$v; } $s[$k]=$v; } return $s;
    }
    public static function preview(array $c): string {
        $html=$c['html_body']; $image=self::image((int)$c['business_id'],(int)$c['media_asset_id']);
        if ($image) { $html=str_replace('cid:campaign-image','data:'.$image['mime'].';base64,'.$image['content'],$html); } return $html;
    }
}
