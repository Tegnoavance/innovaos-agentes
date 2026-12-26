<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database};
use App\Agents\AgentRegistry;
use App\Services\{PaidMedia,StrategyData};
final class AdsController {
    public function index(): void {
        $business=Auth::business(); $id=(int)$business['id'];
        $platform=PaidMedia::platform($_POST['platform']??$_GET['platform']??'meta'); $key=$platform.'_ads';
        if($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $action=$_POST['action']??'';
            if($action==='approve_copy') {
                $db=Database::connection(); $db->beginTransaction();
                try {
                    $a=Database::query("SELECT * FROM copy_assets WHERE business_id=? AND id=? AND status='reviewed' FOR UPDATE",[$id,(int)($_POST['copy_id']??0)])->fetch();
                    if(!$a||(int)$a['version']!==(int)($_POST['version']??0)) { throw new \RuntimeException('Pieza no revisada o modificada; recarga.'); }
                    $payload=StrategyData::json(['entity'=>'ad_copy','copy_asset_id'=>(int)$a['id'],'content'=>json_decode($a['content'],true,32,JSON_THROW_ON_ERROR)]);
                    Database::query("INSERT INTO approvals_queue (business_id,agent_key,title,payload,status,reviewed_by,reviewed_at) VALUES (?,'content',?,?,'approved',?,UTC_TIMESTAMP())",[$id,'Creatividad para pauta: '.$a['title'],$payload,Auth::requireUser()['id']]);
                    $db->commit();
                } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
                $_SESSION['flash']='Snapshot del Copywriter aprobado para vincular en propuestas. No se publica.'; redirect('ads?platform=meta');
            }
            if(!in_array($action,['plan','audit'],true)) { throw new \InvalidArgumentException('Acción inválida.'); }
            if(!Database::query('SELECT is_active FROM agents_config WHERE business_id=? AND agent_key=?',[$id,$key])->fetchColumn()) { throw new \RuntimeException('Activa el agente en Mis agentes.'); }
            if($action==='plan') {
                if(!AgentRegistry::get($key,$id)->checkRequirements()['ready']) { throw new \RuntimeException('Configura modelo y conexión IA del agente.'); }
                $type=$_POST['campaign_type']??'Search'; if(!in_array($type,['Search','PMax'],true)) { throw new \InvalidArgumentException('Tipo inválido.'); }
                $payload=['action'=>'plan','brief'=>StrategyData::text($_POST['brief']??null,4000),'budget'=>PaidMedia::money($_POST['budget']??null),'campaign_type'=>$type];
                Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,?,'agent',?)",[$id,$key,StrategyData::json($payload)]);
            } else {
                $file=$_FILES['csv']??[];
                if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']??'')||($file['size']??0)>1048576||strtolower(pathinfo($file['name']??'',PATHINFO_EXTENSION))!=='csv') { throw new \InvalidArgumentException('Sube un CSV de hasta 1 MiB.'); }
                $csv=file_get_contents($file['tmp_name']); if($csv===false) { throw new \RuntimeException('No se pudo leer el CSV.'); }
                $target=PaidMedia::money($_POST['target_cpa']??null);
                $db=Database::connection(); $db->beginTransaction();
                try {
                    Database::query('INSERT INTO ad_audit_uploads (business_id,platform,original_name,csv_content,target_cpa) VALUES (?,?,?,?,?)',[$id,$platform,StrategyData::text(basename($file['name']),190),$csv,$target]);
                    $audit=(int)$db->lastInsertId();
                    Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,?,'agent',?)",[$id,$key,StrategyData::json(['action'=>'audit','audit_id'=>$audit])]);
                    $db->commit();
                } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
            }
            $_SESSION['flash']='Trabajo encolado. Ejecuta el cron y recarga; consulta errores en Trabajos recientes.'; redirect('ads?platform='.$platform);
        }
        $plan=null; $data=null;
        if(isset($_GET['plan'])) {
            $plan=Database::query('SELECT * FROM ad_campaigns_plans WHERE business_id=? AND platform=? AND id=?',[$id,$platform,(int)$_GET['plan']])->fetch();
            if(!$plan) { throw new \RuntimeException('Propuesta no disponible.'); }
            $data=json_decode($plan['structure_json'],true,64,JSON_THROW_ON_ERROR);
        }
        if(isset($_GET['export'])) {
            $export=$_GET['export'];
            if($export==='negatives') {
                $audit=Database::query("SELECT recommendations_json FROM ad_audit_uploads WHERE business_id=? AND platform='google' AND id=? AND status='completed'",[$id,(int)($_GET['audit']??0)])->fetch();
                if(!$audit) { throw new \RuntimeException('Auditoría no disponible.'); }
                $r=json_decode($audit['recommendations_json'],true,64,JSON_THROW_ON_ERROR); $rows=[['Palabra clave negativa','Concordancia']];
                foreach($r['negative_keywords'] as $n) { $rows[]=[$n['term'],$n['match']]; } PaidMedia::csv($rows,'negativas-revisar');
            }
            if($export!=='plan'||!$plan||!$data) { throw new \InvalidArgumentException('Exportación inválida.'); }
            $data=PaidMedia::validate($platform,$data,$platform==='meta'?PaidMedia::creatives($id):[]);
            if(!PaidMedia::valid($data)) { throw new \RuntimeException('Exportación bloqueada: hay RSA que exceden los límites. Genera una nueva propuesta.'); }
            $rows=[['Campaña','Tipo / Objetivo','Grupo / Conjunto','Campo','Valor','Concordancia','Caracteres','Límite']];
            $rows[]=['','','','Presupuesto diario total',$data['daily_budget'],'','',''];
            foreach($data['campaigns'] as $c) {
                if($platform==='meta') { foreach($c['ad_sets'] as $s) {
                    foreach(['geography','interests','daily_budget','ab_test','creative_refs'] as $f) { $rows[]=[$c['name'],$c['objective'],$s['name'],$f,is_array($s[$f])?implode(' | ',$s[$f]):$s[$f],'','','']; }
                } } else {
                    foreach($c['negative_keywords'] as $n) { $rows[]=[$c['name'],$c['type'],'','Negativa',$n['term'],$n['match'],'','']; }
                    foreach($c['ad_groups'] as $g) {
                        foreach($g['keywords'] as $n) { $rows[]=[$c['name'],$c['type'],$g['name'],'Keyword',$n['term'],$n['match'],'','']; }
                        foreach($g['rsa'] as $i=>$ad) { foreach(['headlines'=>30,'descriptions'=>90] as $f=>$limit) { foreach($ad[$f] as $text) { $rows[]=[$c['name'],$c['type'],$g['name'],'RSA '.($i+1).' '.($f==='headlines'?'Título':'Descripción'),$text,'',preg_match_all('/./us',$text),$limit]; } } }
                        foreach($g['pmax_assets']??[] as $f=>$texts) { foreach($texts as $text) { $limit=match($f) { 'headlines'=>30,'long_headlines','descriptions'=>90,default=>'' }; $rows[]=[$c['name'],$c['type'],$g['name'],'PMax '.$f,$text,'',$limit!==''?preg_match_all('/./us',$text):'',$limit]; } }
                    }
                }
            } PaidMedia::csv($rows,'propuesta-'.$platform);
        }
        $plans=Database::query('SELECT id,title,status FROM ad_campaigns_plans WHERE business_id=? AND platform=? ORDER BY id DESC LIMIT 30',[$id,$platform])->fetchAll();
        $audits=Database::query('SELECT id,original_name,status,recommendations_json FROM ad_audit_uploads WHERE business_id=? AND platform=? ORDER BY id DESC LIMIT 10',[$id,$platform])->fetchAll();
        $jobs=Database::query('SELECT id,status,result FROM agent_jobs WHERE business_id=? AND agent_key=? ORDER BY id DESC LIMIT 10',[$id,$key])->fetchAll();
        $creatives=$platform==='meta'?PaidMedia::creatives($id):[];
        $copies=$platform==='meta'?Database::query("SELECT id,title,version,content FROM copy_assets WHERE business_id=? AND status='reviewed' ORDER BY id DESC LIMIT 20",[$id])->fetchAll():[];
        $page='ads'; require BASE_PATH.'/src/Views/app.php';
    }
}
