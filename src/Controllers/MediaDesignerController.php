<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database};
use App\Agents\MediaDesignerAgent;
use App\Services\{MediaAsset,MediaStorage,GenericVideoAdapter};

final class MediaDesignerController {
    public function index(): void {
        $business=Auth::business(); $id=(int)$business['id'];
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $action=$_POST['action']??'';
            if ($action==='brand') {
                $palette=MediaAsset::text($_POST['brand_palette']??'',300);
                $style=MediaAsset::text($_POST['brand_style']??'',3000);
                Database::query('UPDATE businesses SET brand_palette=?,brand_style=? WHERE id=?',[$palette,$style,$id]);
                $_SESSION['flash']='Paleta y estilo guardados para las próximas propuestas.'; redirect('diseno');
            }
            if ($action==='create' || $action==='regenerate') {
                $this->ready($id);
                $db=Database::connection(); $db->beginTransaction();
                try {
                    $reference=0;
                    if ($action==='regenerate') {
                        $old=MediaAsset::get($id,(int)($_POST['asset_id']??0));
                        $approvalId=(int)$old['source_approval_id']; $options=MediaAsset::options($old);
                        $meta=json_decode($old['provider_meta_json']??'{}',true)?:[];
                        $reference=(int)($meta['reference_asset_id']??0);
                    } else {
                        $approvalId=(int)($_POST['source_approval_id']??0); $options=MediaAsset::options($_POST);
                        $reference=(int)($_POST['reference_asset_id']??0);
                    }
                    $nonce=MediaAsset::text($_POST['request_nonce']??'',64);
                    if (!preg_match('/^[a-f0-9]{32}$/D',$nonce)) { throw new \InvalidArgumentException('Recarga el formulario antes de generar.'); }
                    if ($options['engine']==='magnific') {
                        $ref=MediaAsset::get($id,$reference);
                        if ($ref['status']!=='approved' || $ref['provider']==='video') { throw new \RuntimeException('Selecciona una imagen aprobada para Magnific.'); }
                    }
                    $assetId=MediaAsset::create($id,$approvalId,$options,hash('sha256',$nonce.':'.$approvalId.':'.MediaAsset::json($options).':'.$reference));
                    if ($options['engine']==='magnific') { Database::query("UPDATE media_assets SET provider_meta_json=? WHERE id=? AND business_id=? AND status='queued'",[MediaAsset::json(['reference_asset_id'=>$reference]),$assetId,$id]); }
                    MediaAsset::queue($id,['action'=>'prepare','asset_id'=>$assetId]); $db->commit();
                } catch (\Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } throw $e; }
                $_SESSION['flash']='Propuesta #'.$assetId.' encolada. Regenerar crea una alternativa nueva; los videos empiezan siempre con guion/storyboard.';
                redirect('diseno?asset='.$assetId);
            }
            if (!in_array($action,['favorite','review','confirm_video','poll'],true)) { throw new \InvalidArgumentException('Acción inválida.'); }
            $db=Database::connection(); $db->beginTransaction();
            try {
                Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
                $a=MediaAsset::get($id,(int)($_POST['asset_id']??0),true);
                if ((string)($_POST['version']??'')!==(string)$a['version']) { throw new \RuntimeException('La propuesta cambió; recarga antes de continuar.'); }
                if ($action==='poll') {
                    $this->ready($id);
                    if (!in_array($a['status'],['provider_pending','failed'],true)) { throw new \RuntimeException('La propuesta no está pendiente de consulta.'); }
                    MediaAsset::queue($id,['action'=>'poll','asset_id'=>(int)$a['id']]);
                } else {
                    MediaAsset::authorize($a);
                    if ($action==='favorite') {
                        if ($a['provider']==='video' || !in_array($a['status'],['ready','approved'],true) || !$a['file_path']) { throw new \RuntimeException('Selecciona una imagen terminada.'); }
                        if (!Database::query("SELECT id FROM approvals_queue WHERE id=? AND business_id=? AND status IN ('pending','approved')",[$a['approval_id'],$id])->fetchColumn()) { throw new \RuntimeException('La propuesta está rechazada o requiere cambios.'); }
                        Database::query('UPDATE media_assets SET is_favorite=0 WHERE business_id=? AND origin=? AND source_id=? AND format=?',[$id,$a['origin'],$a['source_id'],$a['format']]);
                        Database::query('UPDATE media_assets SET is_favorite=1,version=version+1 WHERE id=? AND business_id=?',[$a['id'],$id]);
                    } else {
                        if (!in_array($a['status'],['script_ready','ready','approved'],true)) { throw new \RuntimeException('La propuesta no está lista para revisión.'); }
                        $q=Database::query("SELECT * FROM approvals_queue WHERE id=? AND business_id=? AND agent_key='design' FOR UPDATE",[$a['approval_id'],$id])->fetch();
                        if (!$q || !MediaAsset::same(json_decode($q['payload'],true,64,JSON_THROW_ON_ERROR),MediaAsset::snapshot($a))) { throw new \RuntimeException('La versión de la propuesta no coincide con su aprobación.'); }
                        if ($action==='confirm_video') {
                            $this->ready($id);
                            if ($a['provider']!=='video' || $a['status']!=='script_ready' || $a['execution_approval_id']) { throw new \RuntimeException('Este video ya fue confirmado o no tiene guion listo.'); }
                            $adapter=new GenericVideoAdapter($id);
                            $configHash=$adapter->fingerprint();
                            if (!Database::query("SELECT id FROM business_integrations WHERE business_id=? AND integration_type='video' AND test_status='ok' AND tested_at IS NOT NULL",[$id])->fetchColumn()) { throw new \RuntimeException('Configura y prueba Video en Integraciones.'); }
                            Database::query("INSERT INTO approvals_queue (business_id,agent_key,title,payload,status,reviewed_by,reviewed_at) VALUES (?,'design',?,?,'approved',?,UTC_TIMESTAMP())",[$id,'Confirmación de video #'.$a['id'],MediaAsset::json(['entity'=>'media_video_execution','snapshot'=>MediaAsset::snapshot($a,'media_video_execution'),'config_hash'=>$configHash]),Auth::requireUser()['id']]);
                            $executionId=(int)$db->lastInsertId();
                            Database::query("UPDATE approvals_queue SET status='approved',reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND business_id=?",[Auth::requireUser()['id'],$a['approval_id'],$id]);
                            Database::query("UPDATE media_assets SET execution_approval_id=?,provider_meta_json=?,status='video_queued',version=version+1 WHERE id=? AND business_id=?",[$executionId,MediaAsset::json(['config_hash'=>$configHash]),$a['id'],$id]);
                            MediaAsset::queue($id,['action'=>'video','asset_id'=>(int)$a['id']]);
                        } else {
                            $status=$_POST['status']??'';
                            if (!in_array($status,['approved','rejected','changes_requested'],true)) { throw new \InvalidArgumentException('Revisión inválida.'); }
                            Database::query('UPDATE approvals_queue SET status=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND business_id=?',[$status,Auth::requireUser()['id'],$a['approval_id'],$id]);
                            $state=$a['status']==='script_ready'?'script_ready':($status==='approved'?'approved':'ready');
                            Database::query('UPDATE media_assets SET status=?,is_favorite=IF(?=\'approved\',is_favorite,0),version=version+1 WHERE id=? AND business_id=?',[$state,$status,$a['id'],$id]);
                        }
                    }
                }
                $db->commit();
            } catch (\Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } throw $e; }
            $_SESSION['flash']=match ($action) { 'confirm_video'=>'Guion confirmado y generación de video encolada. El cron realizará la llamada autorizada.','poll'=>'Consulta encolada; no inicia otra generación.','favorite'=>'Imagen favorita seleccionada para este origen y formato.',default=>'Revisión guardada. Aprobar un guion por sí solo no genera video.' };
            redirect('diseno?asset='.(int)$a['id']);
        }
        if (isset($_GET['file'])) { $this->file($id,(int)$_GET['file'],($_GET['download']??'')==='1'); return; }
        if (isset($_GET['script'])) {
            $a=MediaAsset::get($id,(int)$_GET['script']);
            if (!$a['video_script_json']) { throw new \RuntimeException('Guion no disponible.'); }
            $file=MediaStorage::resolve($id,'storage/media/'.$id.'/script-'.(int)$a['id'].'.json');
            header('Content-Type: application/json; charset=UTF-8');
            header('Content-Disposition: attachment; filename="storyboard-'.(int)$a['id'].'.json"');
            header("Content-Security-Policy: default-src 'none'"); readfile($file); return;
        }
        $origin=$_GET['origin']??''; $format=$_GET['format']??'';
        if (!in_array($origin,['','blog','social','email','news'],true) || !in_array($format,array_merge([''],MediaAsset::FORMATS),true)) { throw new \InvalidArgumentException('Filtro inválido.'); }
        $where='m.business_id=?'; $args=[$id];
        if ($origin!=='') { $where.=' AND m.origin=?'; $args[]=$origin; }
        if ($format!=='') { $where.=' AND m.format=?'; $args[]=$format; }
        if (isset($_GET['asset'])) { $where.=' AND m.id=?'; $args[]=(int)$_GET['asset']; }
        if (isset($_GET['approval'])) { $where.=' AND (m.approval_id=? OR m.execution_approval_id=?)'; $args[]=(int)$_GET['approval']; $args[]=(int)$_GET['approval']; }
        $assets=Database::query('SELECT m.*,a.status AS approval_status FROM media_assets m LEFT JOIN approvals_queue a ON a.id=m.approval_id AND a.business_id=m.business_id WHERE '.$where.' ORDER BY m.id DESC LIMIT 100',$args)->fetchAll();
        $sources=Database::query("SELECT id,title,agent_key FROM approvals_queue WHERE business_id=? AND status='approved' AND agent_key IN ('seo','content','social','email','news_radar') ORDER BY id DESC LIMIT 100",[$id])->fetchAll();
        $references=Database::query("SELECT m.id,m.origin,m.source_id FROM media_assets m JOIN approvals_queue a ON a.id=m.approval_id AND a.business_id=m.business_id WHERE m.business_id=? AND m.status='approved' AND a.status='approved' AND m.provider<>'video' ORDER BY m.id DESC LIMIT 100",[$id])->fetchAll();
        $jobs=Database::query("SELECT id,status,result FROM agent_jobs WHERE business_id=? AND agent_key='design' ORDER BY id DESC LIMIT 10",[$id])->fetchAll();
        $page='diseno'; require BASE_PATH.'/src/Views/app.php';
    }
    private function ready(int $id): void {
        if (!Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='design'",[$id])->fetchColumn() || !(new MediaDesignerAgent($id))->checkRequirements()['ready']) { throw new \RuntimeException('Activa y configura Diseño, su modelo y conexión IA.'); }
    }
    private function file(int $businessId,int $assetId,bool $download): void {
        $a=MediaAsset::get($businessId,$assetId);
        if (!$a['file_path']) { throw new \RuntimeException('La propuesta aún no tiene archivo.'); }
        $file=MediaStorage::resolve($businessId,$a['file_path']);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file);
        if (!in_array($mime,['image/jpeg','image/png','image/webp','video/mp4','video/webm'],true)) { throw new \RuntimeException('Tipo de archivo no permitido.'); }
        if (session_status()===PHP_SESSION_ACTIVE) { session_write_close(); }
        header('Content-Type: '.$mime); header('Content-Length: '.filesize($file));
        header('Content-Disposition: '.($download?'attachment':'inline').'; filename="diseno-'.$assetId.'.'.pathinfo($file,PATHINFO_EXTENSION).'"');
        header("Content-Security-Policy: default-src 'none'");
        readfile($file);
    }
}
