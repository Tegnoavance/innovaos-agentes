<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
final class CrmData {
    public const FIELDS=['external_id','contact_name','email','phone','stage','opportunity_status','amount','currency','conversation','loss_reason','last_activity_at','source_updated_at'];
    public static function source(mixed $source): string {
        if(!in_array($source,['whatsapp_crm','business_crm'],true)) { throw new \InvalidArgumentException('Origen CRM inválido.'); } return $source;
    }
    public static function integration(string $source): string { return self::source($source)==='whatsapp_crm'?'whatsapp':'crm'; }
    public static function adapter(string $source,array $settings): CrmAdapterInterface { return self::source($source)==='whatsapp_crm'?new WhatsAppCrmAdapter($settings):new BusinessCrmAdapter($settings); }
    public static function date(mixed $v): string {
        if(!is_string($v)||!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})?$/D',$v)) { throw new \InvalidArgumentException('Fecha inválida: usa AAAA-MM-DD HH:MM:SS UTC o ISO 8601 con zona.'); }
        try { $d=new \DateTimeImmutable($v,new \DateTimeZone('UTC')); } catch(\Exception $e) { throw new \InvalidArgumentException('Fecha CRM inválida.'); }
        $errors=\DateTimeImmutable::getLastErrors();
        if($errors&&($errors['warning_count']||$errors['error_count'])) { throw new \InvalidArgumentException('Fecha CRM imposible.'); }
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    public static function week(mixed $v=null): array {
        $v??=(new \DateTimeImmutable('monday this week',new \DateTimeZone('UTC')))->format('Y-m-d');
        if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)) { throw new \InvalidArgumentException('Semana inválida.'); }
        $start=self::date($v.' 00:00:00'); $d=new \DateTimeImmutable($start,new \DateTimeZone('UTC'));
        if($d->format('N')!=='1'||$start>gmdate('Y-m-d H:i:s')) { throw new \InvalidArgumentException('Selecciona un lunes actual o pasado.'); }
        return [$v,$d->modify('+7 days')->format('Y-m-d')];
    }
    public static function record(array $r,string $receivedAt): array {
        $out=['external_id'=>StrategyData::text(isset($r['external_id'])&&is_int($r['external_id'])?(string)$r['external_id']:($r['external_id']??null),190)];
        foreach(['contact_name'=>190,'email'=>190,'phone'=>80,'stage'=>190,'currency'=>10,'conversation'=>20000,'loss_reason'=>4000] as $f=>$max) {
            if(!array_key_exists($f,$r)) { continue; } $v=$r[$f];
            if($v===null) { $v=''; }
            if(!is_string($v)||strlen($v)>$max||!preg_match('//u',$v)||str_contains($v,"\0")) { throw new \InvalidArgumentException('Campo CRM inválido: '.$f); }
            $out[$f]=trim($v);
        }
        if(!empty($out['email'])&&!filter_var($out['email'],FILTER_VALIDATE_EMAIL)) { throw new \InvalidArgumentException('Correo CRM inválido.'); }
        if(isset($r['opportunity_status'])) { if(!in_array($r['opportunity_status'],['open','won','lost'],true)) { throw new \InvalidArgumentException('Estado inválido; usa open/won/lost.'); } $out['opportunity_status']=$r['opportunity_status']; }
        if(isset($r['amount'])) { $v=$r['amount']; if(!is_scalar($v)||!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',(string)$v)) { throw new \InvalidArgumentException('Monto inválido, positivo, hasta 12 enteros y 2 decimales; usa punto decimal.'); } $out['amount']=number_format((float)$v,2,'.',''); }
        foreach(['last_activity_at','source_updated_at'] as $f) { if(!empty($r[$f])) { $out[$f]=self::date($r[$f]); } }
        $out['source_updated_at']??=self::date($receivedAt);
        if($out['source_updated_at']>gmdate('Y-m-d H:i:s',time()+300)||($out['last_activity_at']??'')>gmdate('Y-m-d H:i:s',time()+300)) { throw new \InvalidArgumentException('El CRM contiene fechas futuras.'); }
        return $out;
    }
    public static function csv(string $csv,string $receivedAt): array {
        if(strlen($csv)>1048576||str_contains($csv,"\0")||!preg_match('//u',$csv)) { throw new \InvalidArgumentException('CSV UTF-8 requerido, máximo 1 MiB.'); }
        $csv=preg_replace('/^\xEF\xBB\xBF/','',$csv); $line=strtok($csv,"\r\n")?:''; $delimiter=substr_count($line,';')>substr_count($line,',')?';':',';
        $h=fopen('php://temp','w+'); fwrite($h,$csv); rewind($h); $rows=[];
        try {
            $headers=fgetcsv($h,0,$delimiter,'"','');
            if(!$headers) { throw new \InvalidArgumentException('CSV vacío.'); } $headers=array_map('trim',$headers);
            if(!in_array('external_id',$headers,true)||count(array_unique($headers))!==count($headers)||array_diff($headers,self::FIELDS)) { throw new \InvalidArgumentException('Cabeceras CSV inválidas: external_id obligatorio y campos canónicos sin duplicados.'); }
            while(($cells=fgetcsv($h,0,$delimiter,'"',''))!==false) {
                if($cells===[null]) { continue; }
                if(count($rows)>=500||count($cells)!==count($headers)) { throw new \InvalidArgumentException('CSV irregular o superior a 500 filas.'); }
                $r=array_combine($headers,$cells);
                // Celda vacía conserva el dato anterior; los webhooks pueden borrar con null explícito.
                $r=array_filter($r,static fn($v)=>$v!==''); $rows[]=self::record($r,$receivedAt);
            }
        } finally { fclose($h); }
        if(!$rows) { throw new \InvalidArgumentException('CSV sin registros.'); } return $rows;
    }
    public static function ingest(int $id,string $source,array $rows): int {
        self::source($source); $db=Database::connection(); $db->beginTransaction(); $count=0;
        try {
            Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
            foreach($rows as $r) {
                $old=Database::query('SELECT * FROM crm_records WHERE business_id=? AND crm_source=? AND external_id=? FOR UPDATE',[$id,$source,$r['external_id']])->fetch();
                if($old&&$r['source_updated_at']<$old['source_updated_at']) { continue; }
                if(!$old) {
                    $v=array_replace(['contact_name'=>'','email'=>'','phone'=>'','stage'=>'','opportunity_status'=>'open','amount'=>'0.00','currency'=>'','conversation'=>'','loss_reason'=>'','last_activity_at'=>$r['source_updated_at']],$r);
                    $fields=self::FIELDS; $values=array_map(static fn($f)=>$v[$f],$fields);
                    Database::query('INSERT INTO crm_records (business_id,crm_source,'.implode(',',$fields).') VALUES ('.implode(',',array_fill(0,count($fields)+2,'?')).')',[$id,$source,...$values]); $count++; continue;
                }
                $changes=[]; foreach($r as $f=>$value) { if($f!=='external_id'&&(string)$old[$f]!==$value) { $changes[$f]=$value; } }
                if(isset($changes['conversation'])&&!isset($r['last_activity_at'])) { $changes['last_activity_at']=$r['source_updated_at']; }
                if(!$changes) { continue; }
                $set=[]; foreach($changes as $f=>$value) { if(!in_array($f,self::FIELDS,true)) { throw new \LogicException('Campo no permitido.'); } $set[]=$f.'=?'; }
                Database::query('UPDATE crm_records SET '.implode(',',$set).',version=version+1 WHERE business_id=? AND id=?',[...array_values($changes),$id,$old['id']]); $count++;
            } $db->commit(); return $count;
        } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
    }
    public static function active(int $id): void {
        if(!Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='sales'",[$id])->fetchColumn()) { throw new \RuntimeException('Activa Inteligencia Comercial (sales) en Mis agentes para procesar trabajos CRM.'); }
    }
    public static function queue(int $id,array $payload,?string $requestKey=null): array {
        self::active($id); $db=Database::connection(); $db->beginTransaction();
        try {
            Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
            if($requestKey!==null) {
                $existing=Database::query("SELECT id,payload FROM agent_jobs WHERE business_id=? AND agent_key='sales' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.request_key'))=? ORDER BY id DESC LIMIT 1",[$id,$requestKey])->fetch();
                if($existing) {
                    $old=json_decode($existing['payload'],true,40,JSON_THROW_ON_ERROR);
                    if(isset($payload['body_hash'])&&($old['body_hash']??'')!==$payload['body_hash']) { throw new \DomainException('ID webhook reutilizado con contenido distinto.'); }
                    $db->commit(); return ['job_id'=>(int)$existing['id'],'duplicate'=>true];
                }
                $payload['request_key']=$requestKey;
            }
            // Evita acumular webhooks indefinidamente con tokens válidos.
            if((int)Database::query("SELECT COUNT(*) FROM agent_jobs WHERE business_id=? AND agent_key='sales' AND status IN ('pending','processing')",[$id])->fetchColumn()>=100) { throw new \RuntimeException('Hay 100 trabajos CRM pendientes; espera al cron.'); }
            Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,'sales','agent',?)",[$id,StrategyData::json($payload)]);
            $job=(int)$db->lastInsertId(); $db->commit(); return ['job_id'=>$job,'duplicate'=>false];
        } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
    }
    public static function validateInsights(array $v,array $weekRows,array $stalled): array {
        $out=[];
        foreach(['top_objections','real_faqs'] as $field) {
            $items=$v[$field]??null;
            if(!is_array($items)||!array_is_list($items)||count($items)>5) { throw new \InvalidArgumentException('Hasta cinco objeciones/preguntas documentadas.'); }
            $out[$field]=[]; $labels=[];
            foreach($items as $item) {
                $label=StrategyData::text($item['label']??null,500); $evidence=$item['evidence']??null;
                if(isset($labels[$label])||!is_array($evidence)||!array_is_list($evidence)||!$evidence||count($evidence)>100) { throw new \InvalidArgumentException('Evidencia o categoría duplicada inválida.'); } $labels[$label]=true;
                $ev=[]; $ids=[];
                foreach($evidence as $e) {
                    $recordId=$e['record_id']??null; $f=$e['field']??null;
                    if(!is_int($recordId)||!isset($weekRows[$recordId])||!in_array($f,['conversation','loss_reason'],true)) { throw new \InvalidArgumentException('Evidencia ajena a la semana o al negocio.'); }
                    $quote=StrategyData::text($e['quote']??null,1500);
                    if(!str_contains($weekRows[$recordId][$f],$quote)||($field==='real_faqs'&&($f!=='conversation'||!str_contains($quote,$label)))) { throw new \InvalidArgumentException('La cita/pregunta no aparece literalmente en la fuente.'); }
                    $ev[]=['record_id'=>$recordId,'field'=>$f,'quote'=>$quote]; $ids[$recordId]=true;
                } $out[$field][]=['label'=>$label,'count'=>count($ids),'evidence'=>$ev];
            }
            usort($out[$field],static fn($a,$b)=>$b['count']<=>$a['count']);
        }
        $followups=$v['followups']??null;
        if(!is_array($followups)||!array_is_list($followups)||count($followups)>10) { throw new \InvalidArgumentException('Lista de seguimiento inválida.'); }
        $out['followups']=[]; $seen=[];
        foreach($followups as $f) {
            $recordId=$f['record_id']??null;
            if(!is_int($recordId)||!isset($stalled[$recordId])||isset($seen[$recordId])) { throw new \InvalidArgumentException('Seguimiento fuera de las oportunidades estancadas o duplicado.'); }
            $seen[$recordId]=true; $out['followups'][]=['record_id'=>$recordId,'message'=>StrategyData::text($f['message']??null,2000),'reason'=>StrategyData::text($f['reason']??null,1000)];
        } return $out;
    }
}
