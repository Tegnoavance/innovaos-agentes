<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database};
use App\Agents\EmailMarketingAgent;
use App\Services\{EmailCampaign,MailService,IntegrationService};

final class EmailController {
    private function ready(int $businessId,bool $sending=false): void {
        if (!Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='email'",[$businessId])->fetchColumn()) { throw new \RuntimeException('Activa el Agente 9 en Mis agentes.'); }
        if ($sending) {
            if (!Database::query("SELECT id FROM business_integrations WHERE business_id=? AND integration_type='smtp' AND test_status='ok'",[$businessId])->fetchColumn()) { throw new \RuntimeException('Configura y prueba Correo SMTP / API en Integraciones.'); }
            EmailCampaign::address((new IntegrationService())->get($businessId,'smtp')['sender'] ?? '');
        }
    }
    public function index(): void {
        $business=Auth::business(); $id=(int)$business['id'];
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $action=$_POST['action'] ?? '';
            if ($action==='import') { $this->import($id); $_SESSION['flash']='CSV importado. Los contactos dados de baja no se reactivan.'; redirect('email'); }
            if ($action==='unsubscribe') {
                Database::query("UPDATE email_subscribers SET status='unsubscribed' WHERE id=? AND business_id=?",[(int)($_POST['subscriber_id'] ?? 0),$id]); redirect('email');
            }
            if ($action==='generate') {
                $this->ready($id);
                if (!(new EmailMarketingAgent($id))->checkRequirements()['ready']) { throw new \RuntimeException('Configura IA y modelo del Agente 9.'); }
                $p=['origin'=>$_POST['origin'] ?? '', 'source_id'=>(int)($_POST['source_id'] ?? 0),'type'=>$_POST['type'] ?? '', 'brief'=>$_POST['brief'] ?? '', 'cta_url'=>EmailCampaign::text($_POST['cta_url'] ?? '',2000),'media_asset_id'=>(int)($_POST['media_asset_id'] ?? 0)];
                EmailCampaign::source($id,$p); EmailCampaign::utm($p['cta_url'],[]); EmailCampaign::image($id,$p['media_asset_id']);
                if (!in_array($p['type'],['newsletter','promo','secuencia'],true)) { throw new \InvalidArgumentException('Tipo inválido.'); }
                EmailMarketingAgent::queue($id,$p); $_SESSION['flash']='Campaña encolada. Ejecuta cron y recarga para revisarla.'; redirect('email');
            }
            if (!in_array($action,['save','approve','test'],true)) { throw new \InvalidArgumentException('Acción Email inválida.'); }
            $this->ready($id,$action!=='save');
            $db=Database::connection(); $db->beginTransaction();
            try {
                Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
                $c=EmailCampaign::get($id,(int)($_POST['campaign_id'] ?? 0),true);
                if ($c['status']!=='pending_approval' || (int)($_POST['version'] ?? 0)!==(int)$c['version']) { throw new \RuntimeException('Campaña bloqueada o modificada. Recarga antes de continuar.'); }
                $subjects=json_decode($c['subjects_json'],true,64,JSON_THROW_ON_ERROR); $choice=$_POST['chosen_subject'] ?? '';
                if (!in_array($choice,$subjects,true)) { throw new \InvalidArgumentException('Selecciona uno de los tres asuntos.'); }
                $c['chosen_subject']=$choice;
                Database::query('UPDATE email_campaigns SET chosen_subject=?,version=version+1 WHERE id=? AND business_id=?',[$choice,$c['id'],$id]);
                $c['transport_hash']=(new MailService())->configurationHash($id);
                if ($action==='approve') {
                    $selected=$_POST['recipients'] ?? [];
                    if (!is_array($selected) || !$selected || count($selected)>100) { throw new \InvalidArgumentException('Selecciona entre 1 y 100 destinatarios para este envío controlado.'); }
                    foreach ($selected as $subscriber) { if (!is_string($subscriber) || !ctype_digit($subscriber) || (int)$subscriber<1) { throw new \InvalidArgumentException('Destinatario inválido.'); } }
                    $recipients=[];
                    foreach (array_unique(array_map('intval',$selected)) as $subscriber) {
                        $email=Database::query("SELECT email FROM email_subscribers WHERE id=? AND business_id=? AND status='active' FOR UPDATE",[$subscriber,$id])->fetchColumn();
                        if (!$email) { throw new \RuntimeException('Destinatario no disponible o dado de baja.'); } $recipients[]=EmailCampaign::address($email);
                    }
                    $c['recipients_json']=EmailCampaign::json($recipients);
                    $image=EmailCampaign::image($id,(int)$c['media_asset_id']);
                    if (($image?hash('sha256',$image['content']):null)!==$c['image_hash']) { throw new \RuntimeException('La imagen cambió. Genera una nueva campaña.'); }
                    Database::query("UPDATE email_campaigns SET status='queued',recipients_json=?,transport_hash=? WHERE id=? AND business_id=?",[$c['recipients_json'],$c['transport_hash'],$c['id'],$id]);
                    Database::query("UPDATE approvals_queue SET status='approved',title=?,payload=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND business_id=? AND agent_key='email'",[mb_substr($choice,0,60),EmailCampaign::json(EmailCampaign::snapshot($c)),Auth::requireUser()['id'],$c['approval_id'],$id]);
                    EmailMarketingAgent::queue($id,['action'=>'send','campaign_id'=>(int)$c['id'],'cursor'=>0]);
                } else {
                    Database::query("UPDATE approvals_queue SET status='pending',title=?,payload=? WHERE id=? AND business_id=? AND agent_key='email'",[mb_substr($choice,0,60),EmailCampaign::json(EmailCampaign::snapshot($c)),$c['approval_id'],$id]);
                    if ($action==='test') {
                        $to=EmailCampaign::address(Auth::requireUser()['email']);
                        Database::query("INSERT INTO approvals_queue (business_id,agent_key,title,payload,status,reviewed_by,reviewed_at) VALUES (?,'email',?,?,'approved',?,UTC_TIMESTAMP())",[$id,'Prueba: '.mb_substr($choice,0,50),EmailCampaign::json(['entity'=>'email_test','campaign_id'=>(int)$c['id'],'campaign'=>$c,'recipient'=>$to,'delivery_status'=>'queued']),Auth::requireUser()['id']]);
                        EmailMarketingAgent::queue($id,['action'=>'test','approval_id'=>(int)$db->lastInsertId()]);
                    }
                }
                $db->commit();
            } catch (\Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } throw $e; }
            $_SESSION['flash']=match($action) {'approve'=>'Campaña aprobada. Destinatarios y contenido fijados; entregas en cola.','test'=>'Prueba autorizada y encolada exclusivamente a tu correo.',default=>'Asunto guardado.'};
            redirect('email?campaign='.(int)$c['id']);
        }
        $campaign=null;
        if (isset($_GET['campaign']) || isset($_GET['approval'])) {
            $campaignId=(int)($_GET['campaign'] ?? Database::query('SELECT id FROM email_campaigns WHERE business_id=? AND approval_id=?',[$id,(int)($_GET['approval'] ?? 0)])->fetchColumn());
            if (!$campaignId && isset($_GET['approval'])) {
                $q=Database::query("SELECT payload FROM approvals_queue WHERE id=? AND business_id=? AND agent_key='email'",[(int)$_GET['approval'],$id])->fetchColumn();
                $p=$q?json_decode($q,true,64,JSON_THROW_ON_ERROR):[]; $campaignId=(int)($p['campaign_id'] ?? 0);
            }
            $campaign=EmailCampaign::get($id,$campaignId);
            $preview=EmailCampaign::preview($campaign);
            if (isset($_GET['export'])) { header('Content-Type: text/html; charset=UTF-8'); header('Content-Disposition: attachment; filename="campana-'.(int)$campaign['id'].'.html"'); echo $preview; return; }
        }
        $campaigns=Database::query('SELECT id,chosen_subject,type,status,sent_count,error_message FROM email_campaigns WHERE business_id=? ORDER BY id DESC LIMIT 100',[$id])->fetchAll();
        $blogs=Database::query("SELECT s.id,s.h1_title AS title FROM seo_articles s JOIN approvals_queue q ON q.id=s.approval_id AND q.business_id=s.business_id AND q.status='approved' AND q.agent_key='seo' WHERE s.business_id=? ORDER BY s.id DESC LIMIT 100",[$id])->fetchAll();
        $news=Database::query('SELECT id,title FROM news_items WHERE business_id=? AND summary IS NOT NULL ORDER BY id DESC LIMIT 100',[$id])->fetchAll();
        $images=Database::query("SELECT m.id,m.prompt FROM media_assets m JOIN approvals_queue q ON q.id=m.approval_id AND q.business_id=m.business_id AND q.status='approved' WHERE m.business_id=? AND m.status='approved' AND (m.file_path LIKE '%.jpg' OR m.file_path LIKE '%.png') ORDER BY m.id DESC LIMIT 100",[$id])->fetchAll();
        $subscribers=Database::query('SELECT id,email,name,status FROM email_subscribers WHERE business_id=? ORDER BY id DESC LIMIT 100',[$id])->fetchAll();
        $jobs=Database::query("SELECT id,status,result FROM agent_jobs WHERE business_id=? AND agent_key='email' ORDER BY id DESC LIMIT 10",[$id])->fetchAll();
        $page='email'; require BASE_PATH.'/src/Views/app.php';
    }
    private function import(int $businessId): void {
        $f=$_FILES['csv'] ?? null;
        if (!$f || $f['error']!==UPLOAD_ERR_OK || $f['size']>100000 || !is_uploaded_file($f['tmp_name'])) { throw new \InvalidArgumentException('Selecciona un CSV UTF-8 de hasta 100 KB.'); }
        $note=EmailCampaign::text($_POST['consent_note'] ?? '',500);
        if (($_POST['consent_confirmed'] ?? '')!=='1') { throw new \InvalidArgumentException('Confirma el permiso de los destinatarios.'); }
        $h=fopen($f['tmp_name'],'r'); if (!$h) { throw new \RuntimeException('CSV no disponible.'); }
        try {
            $header=fgetcsv($h,4096,',','"',''); if ($header) { $header[0]=ltrim($header[0],"\xEF\xBB\xBF"); }
            if ($header!==['email','name']) { throw new \InvalidArgumentException('Cabecera requerida: email,name (separador coma).'); }
            $rows=[];
            while (($r=fgetcsv($h,4096,',','"',''))!==false) {
                if ($r===[null]) { continue; }
                if (count($rows)>=100 || count($r)!==2) { throw new \InvalidArgumentException('Máximo 100 filas con email,name.'); }
                $email=EmailCampaign::address(trim($r[0])); $name=trim($r[1]);
                if (strlen($name)>190 || !preg_match('//u',$name)) { throw new \InvalidArgumentException('Nombre inválido.'); } $rows[]=[$email,$name];
            }
        } finally { fclose($h); }
        if (!$rows) { throw new \InvalidArgumentException('CSV vacío.'); }
        $db=Database::connection(); $db->beginTransaction();
        try {
            foreach ($rows as [$email,$name]) { Database::query('INSERT INTO email_subscribers (business_id,email,name,consent_note) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name)',[$businessId,$email,$name,$note]); }
            $db->commit();
        } catch (\Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } throw $e; }
    }
}
