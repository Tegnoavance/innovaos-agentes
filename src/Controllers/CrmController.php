<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database};
use App\Agents\AgentRegistry;
use App\Orchestrator\OrchestratorEngine;
use App\Services\{CrmData,IntegrationService,JsonCrmAdapter,StrategyData as D};
final class CrmController {
    public function integrations(): void {
        $business=Auth::business(); $id=(int)$business['id']; $service=new IntegrationService();
        if($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $source=CrmData::source($_POST['source']??null); $type=CrmData::integration($source);
            $s=$service->get($id,$type);
            foreach(['url','records_path','list_path','auth_mode','auth_header'] as $field) {
                $value=$_POST[$field]??''; if(!is_string($value)||strlen($value)>2000) { throw new \InvalidArgumentException('Campo de integración inválido.'); } $s[$field]=trim($value);
            }
            foreach(['field_map','status_map'] as $field) { $json=D::text($_POST[$field]??null,12000); $s[$field]=json_decode($json,true,16,JSON_THROW_ON_ERROR); }
            $api=$_POST['api_key']??''; if(!is_string($api)) { throw new \InvalidArgumentException('API Key inválida.'); } if($api!=='') { $s['api_key']=$api; }
            $newSecret=empty($s['webhook_token'])||isset($_POST['rotate_token']);
            if($newSecret) { $s['webhook_token']=bin2hex(random_bytes(32)); }
            $s=JsonCrmAdapter::validateSettings($s); $service->save($id,$type,$s);
            if($newSecret) { $_SESSION['crm_new_secret']=['source'=>$source,'token'=>$s['webhook_token']]; }
            $_SESSION['flash']='Configuración CRM cifrada guardada. Prueba y sincroniza desde /crm.'; redirect('crm/integraciones');
        }
        $settings=[];
        foreach(['whatsapp_crm','business_crm'] as $source) { $s=array_replace(JsonCrmAdapter::defaults(),$service->get($id,CrmData::integration($source))); unset($s['api_key'],$s['webhook_token']); $settings[$source]=$s; }
        $page='crm_integrations'; require BASE_PATH.'/src/Views/app.php';
    }
    public function index(): void {
        $business=Auth::business(); $id=(int)$business['id'];
        if($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $action=$_POST['action']??'';
            if($action==='review') { $this->review($id); redirect('crm'); }
            if($action==='analyze') {
                if(!AgentRegistry::get('sales',$id)->checkRequirements()['ready']) { throw new \RuntimeException('Configura el modelo y la conexión IA de sales.'); }
                [$start]=CrmData::week($_POST['week_start']??null); CrmData::queue($id,['action'=>'analyze','week_start'=>$start]);
            } elseif($action==='sync') {
                $source=CrmData::source($_POST['source']??null);
                JsonCrmAdapter::validateSettings((new IntegrationService())->get($id,CrmData::integration($source)));
                CrmData::queue($id,['action'=>'sync','source'=>$source]);
            } elseif($action==='csv') {
                $source=CrmData::source($_POST['source']??null); $file=$_FILES['csv']??[];
                if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']??'')||($file['size']??0)>1048576||strtolower(pathinfo($file['name']??'',PATHINFO_EXTENSION))!=='csv') { throw new \InvalidArgumentException('Sube un CSV de hasta 1 MiB.'); }
                $csv=file_get_contents($file['tmp_name']);
                if($csv===false||strlen($csv)>1048576||!preg_match('//u',$csv)) { throw new \InvalidArgumentException('CSV UTF-8 requerido, hasta 1 MiB.'); }
                CrmData::queue($id,['action'=>'csv','source'=>$source,'csv'=>$csv,'received_at'=>gmdate('Y-m-d H:i:s')]);
            } else { throw new \InvalidArgumentException('Acción CRM inválida.'); }
            $_SESSION['flash']='Trabajo CRM encolado. Ejecuta cron/worker.php y recarga para consultar el resultado.'; redirect('crm');
        }
        $connections=[];
        foreach(['whatsapp_crm','business_crm'] as $source) {
            $connections[$source]=Database::query('SELECT test_status,tested_at FROM business_integrations WHERE business_id=? AND integration_type=?',[$id,CrmData::integration($source)])->fetch()?:['test_status'=>'untested','tested_at'=>null];
            $connections[$source]['count']=(int)Database::query('SELECT COUNT(*) FROM crm_records WHERE business_id=? AND crm_source=?',[$id,$source])->fetchColumn();
        }
        $insights=Database::query('SELECT * FROM crm_insights WHERE business_id=? ORDER BY week_start DESC LIMIT 12',[$id])->fetchAll();
        $messages=Database::query("SELECT * FROM approvals_queue WHERE business_id=? AND agent_key='sales' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.entity'))='crm_followup' ORDER BY id DESC LIMIT 50",[$id])->fetchAll();
        if(isset($_GET['approval'])) {
            $selected=Database::query("SELECT * FROM approvals_queue WHERE business_id=? AND id=? AND agent_key='sales' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.entity'))='crm_followup'",[$id,(int)$_GET['approval']])->fetch();
            if(!$selected) { throw new \RuntimeException('Seguimiento no disponible.'); }
            if(!in_array($selected['id'],array_column($messages,'id'),true)) { array_unshift($messages,$selected); }
        }
        $records=Database::query('SELECT * FROM crm_records WHERE business_id=? ORDER BY updated_at DESC,id DESC LIMIT 30',[$id])->fetchAll();
        $jobs=Database::query("SELECT id,status,result FROM agent_jobs WHERE business_id=? AND agent_key='sales' ORDER BY id DESC LIMIT 15",[$id])->fetchAll();
        $defaultWeek=(new \DateTimeImmutable('monday this week',new \DateTimeZone('UTC')))->modify('-7 days')->format('Y-m-d');
        $page='crm'; require BASE_PATH.'/src/Views/app.php';
    }
    private function review(int $id): void {
        $status=$_POST['status']??'';
        if(!in_array($status,['pending','changes_requested','approved','rejected'],true)) { throw new \InvalidArgumentException('Decisión inválida.'); }
        $message=D::text($_POST['message']??null,2000); $notes=$_POST['review_notes']??'';
        if(!is_string($notes)||strlen($notes)>5000||!preg_match('//u',$notes)) { throw new \InvalidArgumentException('Notas inválidas.'); }
        $db=Database::connection(); $db->beginTransaction();
        try {
            Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
            $a=Database::query("SELECT * FROM approvals_queue WHERE business_id=? AND id=? AND agent_key='sales' FOR UPDATE",[$id,(int)($_POST['approval_id']??0)])->fetch();
            if(!$a) { throw new \RuntimeException('Mensaje no disponible.'); }
            $p=json_decode($a['payload'],true,32,JSON_THROW_ON_ERROR);
            if(($p['entity']??'')!=='crm_followup'||($p['version']??0)!==(int)($_POST['version']??0)||$a['status']==='approved') { throw new \RuntimeException('El mensaje cambió o ya fue aprobado. Recarga antes de revisar.'); }
            if($status==='approved') {
                $r=Database::query('SELECT version,opportunity_status FROM crm_records WHERE business_id=? AND id=? FOR UPDATE',[$id,$p['record_id']])->fetch();
                if(!$r||(int)$r['version']!==$p['record_version']||$r['opportunity_status']!=='open') { throw new \RuntimeException('La oportunidad cambió o se cerró. Rechaza el borrador y revísala en su CRM.'); }
            }
            $p['message']=$message; $p['version']++;
            Database::query('UPDATE approvals_queue SET payload=?,status=?,review_notes=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE business_id=? AND id=?',[D::json($p),$status,$notes,Auth::requireUser()['id'],$id,$a['id']]);
            if($status==='approved') { (new OrchestratorEngine())->dispatch($id,'crm_followup_approved',['approval_id'=>(int)$a['id'],'entity'=>'crm_followup'],'sales'); }
            $db->commit(); $_SESSION['flash']='Revisión guardada. No se envió ningún mensaje.';
        } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
    }
    public function webhook(int $id,string $source): never {
        header('Content-Type: application/json; charset=UTF-8');
        $reply=static function(int $status,array $data): never { http_response_code($status); echo D::json($data); exit; };
        if($_SERVER['REQUEST_METHOD']!=='POST') { header('Allow: POST'); $reply(405,['error'=>'Solo POST.']); }
        if((empty($_SERVER['HTTPS'])||strtolower((string)$_SERVER['HTTPS'])==='off')&&(int)($_SERVER['SERVER_PORT']??0)!==443) { $reply(400,['error'=>'Webhook disponible únicamente por HTTPS. Configura TLS en el servidor y su indicación HTTPS para PHP.']); }
        try {
            CrmData::source($source);
            $s=(new IntegrationService())->get($id,CrmData::integration($source)); $token=$_SERVER['HTTP_X_CRM_TOKEN']??'';
            if(empty($s['webhook_token'])||!is_string($token)||!hash_equals($s['webhook_token'],$token)) { $reply(401,['error'=>'No autorizado.']); }
            if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json') { $reply(415,['error'=>'Usa application/json.']); }
            $eventId=$_SERVER['HTTP_X_CRM_EVENT_ID']??'';
            if(!is_string($eventId)||!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$eventId)) { $reply(400,['error'=>'X-CRM-Event-ID obligatorio: identificador único por evento.']); }
            if((int)($_SERVER['CONTENT_LENGTH']??0)>131072) { $reply(413,['error'=>'Máximo 128 KiB por webhook.']); }
            $raw=file_get_contents('php://input',false,null,0,131073);
            if($raw===false||strlen($raw)>131072) { $reply(413,['error'=>'Máximo 128 KiB por webhook.']); }
            $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            if(!is_array($data)) { $reply(400,['error'=>'Se requiere objeto o lista JSON.']); }
            $mapping=array_intersect_key($s,array_flip(['field_map','status_map','list_path']));
            $r=CrmData::queue($id,['action'=>'webhook','source'=>$source,'data'=>$data,'mapping'=>$mapping,'received_at'=>gmdate('Y-m-d H:i:s'),'body_hash'=>hash('sha256',$raw)],'crm-hook:'.hash('sha256',$source.':'.$eventId));
            $reply($r['duplicate']?200:202,$r+['message'=>'Recibido para procesamiento por cola; consulta el trabajo para confirmar la importación.']);
        } catch(\DomainException $e) { $reply(409,['error'=>'ID webhook reutilizado con contenido distinto.']); }
        catch(\JsonException|\InvalidArgumentException $e) { $reply(400,['error'=>'JSON o identificador inválido.']); }
        catch(\Throwable $e) { $reply(503,['error'=>'CRM temporalmente no disponible. Revisa activación y cola del negocio.']); }
    }
}
