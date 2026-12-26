<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database};
use App\Agents\{SocialGridAgent,AgentRegistry};
use App\Services\SocialPost;
final class SocialGridController {
    public function index(): void {
        $business=Auth::business(); $id=(int)$business['id'];
        if($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $action=$_POST['action']??'';
            if($action==='generate') {
                $this->ready($id); SocialGridAgent::queue($id,SocialGridAgent::options($_POST));
                $_SESSION['flash']='Generación encolada; el cron creará las piezas.'; redirect('parrilla');
            }
            if(!in_array($action,['save','regenerate','approve'],true)) { throw new \InvalidArgumentException('Acción inválida.'); }
            $ids=$action==='approve'?($_POST['ids']??[]):[(int)($_POST['post_id']??0)];
            if(!is_array($ids)||!$ids||count($ids)>30) { throw new \InvalidArgumentException('Selecciona entre 1 y 30 piezas.'); }
            $ids=array_unique(array_map('intval',$ids)); sort($ids);
            $db=Database::connection(); $db->beginTransaction();
            try {
                Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
                if($action==='approve') {
                    $active=Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='design'",[$id])->fetchColumn();
                    if(!$active||!AgentRegistry::get('design',$id)->checkRequirements()['ready']) { throw new \RuntimeException('Activa y configura Diseño (modelo, conexión IA y extensiones PHP) para encolar la entrega. Configura Freepik o el proveedor elegido en Integraciones.'); }
                }
                foreach($ids as $pid) {
                    $p=Database::query('SELECT * FROM social_posts WHERE id=? AND business_id=? FOR UPDATE',[$pid,$id])->fetch();
                    if(!$p||$p['status']!=='pending') { throw new \RuntimeException('Pieza no disponible o ya aprobada.'); }
                    $version=$_POST['versions'][$pid]??$_POST['version']??null;
                    if((string)$version!==(string)$p['version']) { throw new \RuntimeException('Una pieza cambió. Recarga antes de continuar.'); }
                    $cal=Database::query('SELECT * FROM social_calendars WHERE id=? AND business_id=?',[$p['calendar_id'],$id])->fetch();
                    if($action==='regenerate') {
                        $this->ready($id); SocialGridAgent::queue($id,['post_id'=>$pid,'version'=>(int)$p['version']]);
                    } elseif($action==='save') {
                        $r=SocialPost::prepare($_POST,$cal);
                        $sets=implode(',',array_map(static fn($f)=>$f.'=?',SocialPost::FIELDS));
                        Database::query("UPDATE social_posts SET $sets,version=version+1 WHERE id=? AND business_id=?",array_merge(array_values($r),[$pid,$id]));
                        $this->approval($id,array_merge($p,$r),'pending');
                    } else {
                        $snapshot=SocialPost::snapshot($p);
                        $this->approval($id,$p,'approved');
                        Database::query("UPDATE social_posts SET status='approved',version=version+1 WHERE id=? AND business_id=?",[$pid,$id]);
                        Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,'design','agent',?)",[$id,json_encode(['approval_id'=>(int)$p['approval_id'],'source_agent'=>'social','event'=>'social_post_approved','event_payload'=>$snapshot],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
                    }
                }
                $db->commit();
            } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
            $_SESSION['flash']=match($action) {'approve'=>'Piezas aprobadas y entrega al Diseñador Multimedia encolada. Revisa las propuestas en /diseno.','regenerate'=>'Regeneración individual encolada. Guarda primero tus cambios antes de regenerar.',default=>'Pieza guardada; pendiente de aprobación.'};
            redirect('parrilla?calendar='.(int)$p['calendar_id']);
        }
        $calendars=Database::query('SELECT * FROM social_calendars WHERE business_id=? ORDER BY id DESC LIMIT 100',[$id])->fetchAll();
        $calendar=null;
        if(isset($_GET['approval'])) {
            $cid=Database::query('SELECT calendar_id FROM social_posts WHERE business_id=? AND approval_id=?',[$id,(int)$_GET['approval']])->fetchColumn();
            if(!$cid) { throw new \RuntimeException('Aprobación no disponible.'); }
        } else { $cid=(int)($_GET['calendar']??($calendars[0]['id']??0)); }
        if($cid) { $calendar=Database::query('SELECT * FROM social_calendars WHERE id=? AND business_id=?',[$cid,$id])->fetch(); if(!$calendar) { throw new \RuntimeException('Parrilla no disponible.'); } }
        $type=$_GET['type']??''; if(!in_array($type,['','organico','pauta'],true)) { throw new \InvalidArgumentException('Filtro inválido.'); }
        $posts=$calendar?Database::query('SELECT * FROM social_posts WHERE business_id=? AND calendar_id=?'.($type!==''?' AND type=?':'').' ORDER BY post_date,id',array_merge([$id,$cid],$type!==''?[$type]:[]))->fetchAll():[];
        if(($_GET['export']??'')==='csv') {
            header('Content-Type: text/csv; charset=UTF-8'); header('Content-Disposition: attachment; filename="parrilla.csv"');
            $f=fopen('php://output','w'); fwrite($f,"\xEF\xBB\xBF");
            fputcsv($f,['ID','Fecha','Red','Tipo','Formato','Objetivo','Gancho','Copy','CTA','Hashtags','Búsqueda Freepik/Magnific','Brief creativo','Estado'],';', '"', '');
            foreach($posts as $p) { $row=[$p['id']]; foreach(SocialPost::FIELDS as $field) { $row[]=$p[$field]; } $row[]=$p['status']; $row=array_map(static fn($v)=>preg_match('/^[\s\x00-\x1f]*[=+@-]/u',(string)$v)?"'".$v:$v,$row); fputcsv($f,$row,';','"',''); }
            fclose($f); exit;
        }
        $jobs=Database::query("SELECT id,status,result FROM agent_jobs WHERE business_id=? AND agent_key='social' ORDER BY id DESC LIMIT 10",[$id])->fetchAll();
        $page='parrilla'; require BASE_PATH.'/src/Views/app.php';
    }
    private function ready(int $id): void {
        if(!Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='social'",[$id])->fetchColumn()||!(new SocialGridAgent($id))->checkRequirements()['ready']) { throw new \RuntimeException('Activa social y configura su modelo y conexión IA.'); }
    }
    private function approval(int $id,array $p,string $status): void {
        Database::query('UPDATE approvals_queue SET title=?,payload=?,status=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND business_id=? AND agent_key=\'social\'',[mb_substr($p['hook'],0,60,'UTF-8'),json_encode(SocialPost::snapshot($p),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$status,Auth::requireUser()['id'],$p['approval_id'],$id]);
    }
}
