<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
use App\Agents\AgentRegistry;
final class AnalyticsData {
    public const FIELDS=['ga4_visits','ads_spend','leads','close_rate','estimated_revenue','email_sent','email_opens','email_clicks'];
    public const LABELS=['ga4_visits'=>'Visitas GA4','ads_spend'=>'Inversión Ads','leads'=>'Leads','close_rate'=>'Tasa de cierre','estimated_revenue'=>'Ingresos estimados','email_sent'=>'Email aceptados','email_opens'=>'Aperturas únicas Email','email_clicks'=>'Clics únicos Email','cpl'=>'CPL','conversion_rate'=>'Conversión visitas → leads','estimated_roas'=>'ROAS estimado','email_open_rate'=>'Tasa de apertura Email','email_click_rate'=>'Tasa de clic Email'];
    public static function period(mixed $v): array {
        if(!is_string($v)||!preg_match('/^(20\d{2}|2100)-\d{2}-\d{2}$/D',$v)) { throw new \InvalidArgumentException('Periodo inválido; selecciona un lunes.'); }
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v,new \DateTimeZone('UTC'));
        if(!$d||$d->format('Y-m-d')!==$v||$d->format('N')!=='1'||$v>gmdate('Y-m-d')) { throw new \InvalidArgumentException('Selecciona un lunes real, actual o pasado.'); }
        return [$v,$d->modify('+7 days')->format('Y-m-d')];
    }
    public static function number(mixed $v,string $field): int|float|null {
        if($v===null||$v==='') { return null; }
        if(!is_int($v)&&!is_float($v)&&!is_string($v)) { throw new \InvalidArgumentException('Métrica inválida: '.$field); }
        $s=(string)$v; $integer=!in_array($field,['ads_spend','estimated_revenue','close_rate'],true);
        $pattern=$integer?'/^\d{1,9}$/D':($field==='close_rate'?'/^\d{1,3}(?:\.\d{1,4})?$/D':'/^\d{1,12}(?:\.\d{1,2})?$/D');
        if(!preg_match($pattern,$s)||!is_finite((float)$v)||($field==='close_rate'&&(float)$v>100)) { throw new \InvalidArgumentException('Valor fuera de rango: '.$field.'. Usa números positivos, punto decimal y sin separadores de miles.'); }
        return $integer?(int)$v:(float)$v;
    }
    public static function row(array $v): array {
        [$start,$end]=self::period($v['period_start']??null);
        $currency=$v['currency']??null;
        if(!is_string($currency)||!preg_match('/^[A-Z]{3}$/D',$currency)) { throw new \InvalidArgumentException('Moneda: código de tres letras mayúsculas (p. ej. USD).'); }
        $r=['period_start'=>$start,'period_end'=>$end,'currency'=>$currency];
        foreach(self::FIELDS as $f) { $r[$f]=self::number($v[$f]??null,$f); }
        foreach(['email_opens','email_clicks'] as $f) { if($r['email_sent']!==null&&$r[$f]!==null&&$r[$f]>$r['email_sent']) { throw new \InvalidArgumentException('Las aperturas/clics son destinatarios únicos y no pueden superar los Email aceptados.'); } }
        $notes=$v['notes']??'';
        if(!is_string($notes)||strlen($notes)>4000||!preg_match('//u',$notes)||str_contains($notes,"\0")) { throw new \InvalidArgumentException('Notas inválidas, máximo 4.000 bytes.'); }
        $r['notes']=trim($notes); return $r;
    }
    public static function csv(string $csv): array {
        if(strlen($csv)>1048576||!preg_match('//u',$csv)||str_contains($csv,"\0")) { throw new \InvalidArgumentException('CSV UTF-8 de hasta 1 MiB.'); }
        $csv=preg_replace('/^\xEF\xBB\xBF/','',$csv); $first=strtok($csv,"\r\n")?:''; $sep=substr_count($first,';')>substr_count($first,',')?';':',';
        $h=fopen('php://temp','w+'); fwrite($h,$csv); rewind($h); $rows=[];
        try {
            $headers=fgetcsv($h,0,$sep,'"','');
            if(!$headers) { throw new \InvalidArgumentException('CSV vacío.'); } $headers=array_map('trim',$headers);
            if(count(array_unique($headers))!==count($headers)||!in_array('period_start',$headers,true)||!in_array('currency',$headers,true)||array_diff($headers,['period_start','currency','notes',...self::FIELDS])) { throw new \InvalidArgumentException('Cabeceras inválidas; period_start y currency son obligatorias.'); }
            while(($cells=fgetcsv($h,0,$sep,'"',''))!==false) {
                if($cells===[null]) { continue; }
                if(count($rows)>=52||count($cells)!==count($headers)) { throw new \InvalidArgumentException('CSV irregular o superior a 52 semanas.'); }
                $row=self::row(array_combine($headers,$cells));
                if(isset($rows[$row['period_start']])) { throw new \InvalidArgumentException('El CSV repite una semana.'); } $rows[$row['period_start']]=$row;
            }
        } finally { fclose($h); }
        if(!$rows) { throw new \InvalidArgumentException('CSV sin semanas.'); } return array_values($rows);
    }
    private static function ratio(mixed $a,mixed $b,float $factor=1): ?float { return $a!==null&&$b!==null&&(float)$b>0?round((float)$a/(float)$b*$factor,6):null; }
    public static function kpis(array $s): array {
        $r=[]; foreach(self::FIELDS as $f) { $r[$f]=self::number($s[$f]??null,$f); }
        $r['cpl']=self::ratio($r['ads_spend'],$r['leads']);
        $r['conversion_rate']=self::ratio($r['leads'],$r['ga4_visits'],100);
        $r['estimated_roas']=self::ratio($r['estimated_revenue'],$r['ads_spend']);
        $r['email_open_rate']=self::ratio($r['email_opens'],$r['email_sent'],100);
        $r['email_click_rate']=self::ratio($r['email_clicks'],$r['email_sent'],100); return $r;
    }
    public static function compare(array $now,?array $before): array {
        $a=self::kpis($now); $b=$before?self::kpis($before):[]; $r=[];
        foreach($a as $f=>$value) {
            $prev=$b[$f]??null; $reason=null;
            if(!$before) { $reason='Sin registro de la semana anterior.'; }
            elseif(in_array($f,['ads_spend','estimated_revenue','cpl','estimated_roas'],true)&&$now['currency']!==$before['currency']) { $reason='Monedas distintas; no se comparan importes ni ROAS.'; }
            elseif($value===null||$prev===null) { $reason='Faltan datos o el denominador es cero.'; }
            $delta=$reason===null?round($value-$prev,6):null;
            $r[$f]=['current'=>$value,'previous'=>$prev,'delta'=>$delta,'percent_change'=>$reason===null&&$prev!=0?round(($value-$prev)/abs($prev)*100,4):null,'reason'=>$reason??($prev==0?'Base anterior cero: variación porcentual no definida.':null)];
        } return $r;
    }
    public static function collect(int $id,array $row,string $crmSource,bool $email): array {
        if(!in_array($crmSource,['none','whatsapp_crm','business_crm','all'],true)) { throw new \InvalidArgumentException('Origen CRM inválido.'); }
        $source=['mode'=>'quick','fields'=>[],'warnings'=>[]];
        if($row['period_end']>gmdate('Y-m-d')) { $source['warnings'][]='Semana en curso al consolidar: datos parciales; comparar con una semana completa requiere cautela.'; }
        foreach(self::FIELDS as $f) { $source['fields'][$f]=$row[$f]===null?'unknown':'manual'; }
        $start=$row['period_start'].' 00:00:00'; $end=$row['period_end'].' 00:00:00';
        if($crmSource!=='none') {
            $filter=$crmSource==='all'?'':' AND crm_source=?'; $params=[$id,$start,$end]; if($filter!=='') { $params[]=$crmSource; }
            $totals=Database::query("SELECT COUNT(*) AS leads,COALESCE(SUM(opportunity_status='won'),0) AS won FROM crm_records WHERE business_id=? AND created_at>=? AND created_at<?".$filter,$params)->fetch();
            $cohort=(int)$totals['leads']; $rate=$cohort>0?round((int)$totals['won']/$cohort*100,4):null;
            $revenue=Database::query("SELECT COALESCE(SUM(CASE WHEN currency=? THEN amount ELSE 0 END),0) AS revenue,COALESCE(SUM(currency<>? OR currency=''),0) AS excluded FROM crm_records WHERE business_id=? AND created_at>=? AND created_at<? AND opportunity_status='won'".$filter,[$row['currency'],$row['currency'],...$params])->fetch();
            foreach(['leads'=>$cohort,'close_rate'=>$rate,'estimated_revenue'=>(float)$revenue['revenue']] as $f=>$value) { if($row[$f]===null) { $row[$f]=$value; $source['fields'][$f]='crm:'.$crmSource; } }
            $source['warnings'][]='CRM: cohorte por fecha de incorporación local, estado actual; no fecha histórica de alta o cierre remoto. Cierre = ganadas / oportunidades de esa cohorte. No es atribución GA4/Ads.';
            if($crmSource==='all') { $source['warnings'][]='Se suman ambas fuentes; una oportunidad presente en los dos CRM puede contarse dos veces.'; }
            if((int)$revenue['excluded']>0) { $source['warnings'][]=$revenue['excluded'].' oportunidades ganadas excluidas de ingresos por moneda distinta o vacía; ingresos parciales, sin conversión de moneda.'; }
            if($source['fields']['leads']==='manual'||$source['fields']['close_rate']==='manual') { $source['warnings'][]='Hay valores CRM sustituidos manualmente; comprueba que los denominadores y cohortes sean coherentes.'; }
        }
        if($email) {
            $sent=(int)Database::query("SELECT COALESCE(SUM(sent_count),0) FROM email_campaigns WHERE business_id=? AND status='sent' AND updated_at>=? AND updated_at<?",[$id,$start,$end])->fetchColumn();
            if($row['email_sent']===null) { $row['email_sent']=$sent; $source['fields']['email_sent']='email:completed_campaigns'; }
            $source['warnings'][]='Email: aceptados por el proveedor de campañas terminadas en la semana (updated_at), no fecha de cada entrega ni llegada a bandeja. No hay tracking local de aperturas/clics: aportar esos datos manualmente o por CSV.';
        }
        $row=self::row($row); $row['source_json']=$source; return $row;
    }
    public static function save(int $id,array $rows,?int $expectedVersion=null): array {
        $db=Database::connection(); $db->beginTransaction(); $saved=[];
        try {
            Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
            foreach($rows as $r) {
                $old=Database::query('SELECT * FROM analytics_snapshots WHERE business_id=? AND period_start=? FOR UPDATE',[$id,$r['period_start']])->fetch();
                if($expectedVersion!==null&&($old?(int)$old['version']:0)!==$expectedVersion) { throw new \RuntimeException('La semana cambió desde la carga. Recarga antes de guardar de nuevo.'); }
                $fields=['period_start','period_end','currency',...self::FIELDS,'source_json','notes'];
                $values=[]; foreach($fields as $f) { $values[]=$f==='source_json'?StrategyData::json($r[$f]):$r[$f]; }
                if($old) {
                    $same=true; foreach($fields as $f) { if($f==='source_json') { if(json_decode($old[$f],true)!=$r[$f]) { $same=false; } } elseif(($old[$f]===null)!==($r[$f]===null)||($old[$f]!==null&&(string)$old[$f]!== (string)$r[$f] && (!in_array($f,self::FIELDS,true)||(float)$old[$f]!=(float)$r[$f]))) { $same=false; } }
                    if(!$same) { Database::query('UPDATE analytics_snapshots SET '.implode(',',array_map(static fn($f)=>$f.'=?',$fields)).',version=version+1 WHERE business_id=? AND id=?',[...$values,$id,$old['id']]); }
                    $saved[]=(int)$old['id'];
                } else {
                    Database::query('INSERT INTO analytics_snapshots (business_id,'.implode(',',$fields).') VALUES ('.implode(',',array_fill(0,count($fields)+1,'?')).')',[$id,...$values]); $saved[]=(int)$db->lastInsertId();
                }
            } $db->commit(); return $saved;
        } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
    }
    public static function input(int $id,int $snapshotId): array {
        $s=Database::query('SELECT * FROM analytics_snapshots WHERE business_id=? AND id=?',[$id,$snapshotId])->fetch();
        if(!$s) { throw new \RuntimeException('Semana no disponible.'); }
        $previous=(new \DateTimeImmutable($s['period_start'],new \DateTimeZone('UTC')))->modify('-7 days')->format('Y-m-d');
        $p=Database::query('SELECT * FROM analytics_snapshots WHERE business_id=? AND period_start=?',[$id,$previous])->fetch()?:null;
        $normalize=static function(?array $r): ?array {
            if(!$r) { return null; }
            return ['id'=>(int)$r['id'],'version'=>(int)$r['version'],...self::row($r),'source_json'=>json_decode($r['source_json'],true,32,JSON_THROW_ON_ERROR)];
        };
        $s=$normalize($s); $p=$normalize($p);
        return ['snapshot'=>$s,'previous'=>$p,'kpis'=>self::kpis($s),'comparison'=>self::compare($s,$p)];
    }
    private static function ordered(mixed $v): mixed { if(!is_array($v)) { return $v; } if(!array_is_list($v)) { ksort($v); } return array_map([self::class,'ordered'],$v); }
    public static function fingerprint(array $input): string { return hash('sha256',StrategyData::json(self::ordered($input))); }
    public static function validateReport(array $v): array {
        $diagnosis=StrategyData::text($v['executive_diagnosis']??null,8000); $actions=$v['priority_actions']??null;
        if(!is_array($actions)||!array_is_list($actions)||count($actions)!==3) { throw new \InvalidArgumentException('El reporte debe contener exactamente tres acciones prioritarias.'); }
        $out=[];
        foreach($actions as $a) {
            if(!is_array($a)||!in_array($a['target']??null,['strategy','meta_ads','google_ads'],true)) { throw new \InvalidArgumentException('Destino de acción inválido.'); }
            $out[]=['title'=>StrategyData::text($a['title']??null,190),'action'=>StrategyData::text($a['action']??null,2000),'reason'=>StrategyData::text($a['reason']??null,1500),'success_metric'=>StrategyData::text($a['success_metric']??null,500),'target'=>$a['target']];
        } return ['executive_diagnosis'=>$diagnosis,'priority_actions'=>$out];
    }
    public static function queue(int $id,array $payload): int {
        if(!Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='analytics'",[$id])->fetchColumn()) { throw new \RuntimeException('Activa el Analista de Métricas (analytics) en Mis agentes.'); }
        Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,'analytics','agent',?)",[$id,StrategyData::json($payload)]); return (int)Database::connection()->lastInsertId();
    }
    public static function actionPayload(array $report,array $action,string $target,array $options): array {
        $input=json_decode($report['input_json'],true,32,JSON_THROW_ON_ERROR); $s=$input['snapshot'];
        $brief=mb_strcut('Acción prioritaria revisada del reporte #'.$report['id'].' ('.$s['period_start'].', '.$s['currency'].'). '.$action['title'].': '.$action['action'].' Motivo: '.$action['reason'].' Métrica de éxito: '.$action['success_metric'].'. KPI calculados: '.StrategyData::json($input['kpis']),0,3900,'UTF-8');
        if($target==='strategy') { return ['report_id'=>(int)($options['research_report_id']??0),'month'=>StrategyData::month($options['month']??null),'goals'=>$brief]; }
        if(!in_array($target,['meta_ads','google_ads'],true)) { throw new \InvalidArgumentException('Destino inválido.'); }
        $type=$options['campaign_type']??'Search'; if(!in_array($type,['Search','PMax'],true)) { throw new \InvalidArgumentException('Tipo de campaña inválido.'); }
        return ['action'=>'plan','brief'=>$brief,'budget'=>PaidMedia::money($options['budget']??null),'campaign_type'=>$type];
    }
    public static function forward(int $id,int $reportId,int $index,string $target,array $options): int {
        if(!in_array($target,['strategy','meta_ads','google_ads'],true)||$index<0||$index>2) { throw new \InvalidArgumentException('Acción o destino inválido.'); }
        $db=Database::connection(); $db->beginTransaction();
        try {
            Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
            $r=Database::query('SELECT * FROM analytics_reports WHERE business_id=? AND id=? FOR UPDATE',[$id,$reportId])->fetch();
            if(!$r) { throw new \RuntimeException('Reporte no disponible.'); }
            if(self::fingerprint(self::input($id,(int)$r['snapshot_id']))!==$r['input_hash']) { throw new \RuntimeException('Las métricas cambiaron. Genera el reporte actualizado antes de enviar acciones.'); }
            $deliveries=json_decode($r['forwarded_json'],true,16,JSON_THROW_ON_ERROR); $key=$index.':'.$target;
            if(isset($deliveries[$key])) { $db->commit(); return (int)$deliveries[$key]; }
            $actions=json_decode($r['priority_actions'],true,16,JSON_THROW_ON_ERROR);
            $payload=self::actionPayload($r,$actions[$index],$target,$options);
            if($target==='strategy') {
                if(!Database::query('SELECT id FROM market_research_reports WHERE business_id=? AND id=?',[$id,$payload['report_id']])->fetchColumn()||!trim((string)Database::query('SELECT services FROM businesses WHERE id=?',[$id])->fetchColumn())) { throw new \RuntimeException('El Agente 1 necesita una investigación del negocio y el catálogo de servicios.'); }
            }
            if(!Database::query('SELECT is_active FROM agents_config WHERE business_id=? AND agent_key=?',[$id,$target])->fetchColumn()||!AgentRegistry::get($target,$id)->checkRequirements()['ready']) { throw new \RuntimeException('Activa y configura el agente destino y su conexión IA.'); }
            $payload['analytics_report_id']=$reportId; $payload['analytics_action_index']=$index;
            Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,?,'agent',?)",[$id,$target,StrategyData::json($payload)]);
            $job=(int)$db->lastInsertId(); $deliveries[$key]=$job;
            Database::query('UPDATE analytics_reports SET forwarded_json=? WHERE business_id=? AND id=?',[StrategyData::json($deliveries),$id,$reportId]);
            Database::query("INSERT INTO orchestrator_logs (business_id,event,source_agent,triggered_agents,payload,status) VALUES (?,'manual_campaign_trigger','analytics',?,?, 'queued')",[$id,StrategyData::json([$target]),StrategyData::json(['message'=>'Acción de Analítica enviada manualmente a un destino explícito.','report_id'=>$reportId,'action_index'=>$index,'jobs'=>[$target=>$job]])]);
            $db->commit(); return $job;
        } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
    }
}
