<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database};
use App\Agents\AgentRegistry;
use App\Services\AnalyticsData as A;
final class AnalyticsController {
    public function index(): void {
        $business=Auth::business(); $id=(int)$business['id'];
        if($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $action=$_POST['action']??'';
            if($action==='save') {
                $row=A::row($_POST); $expected=(int)($_POST['expected_version']??0);
                if($expected>0&&($_POST['original_start']??'')!==$row['period_start']) { throw new \RuntimeException('Usa Nueva carga para crear otra semana; aquí estás reemplazando la seleccionada.'); }
                $source=$_POST['crm_source']??'none'; if(!in_array($source,['none','whatsapp_crm','business_crm','all'],true)) { throw new \InvalidArgumentException('Fuente CRM inválida.'); }
                A::queue($id,['action'=>'save','row'=>$row,'expected_version'=>$expected,'crm_source'=>$source,'collect_email'=>isset($_POST['collect_email'])]);
            } elseif($action==='csv') {
                $file=$_FILES['csv']??[];
                if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']??'')||($file['size']??0)>1048576||strtolower(pathinfo($file['name']??'',PATHINFO_EXTENSION))!=='csv') { throw new \InvalidArgumentException('Sube un CSV de hasta 1 MiB.'); }
                $csv=file_get_contents($file['tmp_name']);
                if($csv===false||strlen($csv)>1048576||!preg_match('//u',$csv)) { throw new \InvalidArgumentException('CSV UTF-8 requerido, máximo 1 MiB.'); }
                A::queue($id,['action'=>'csv','csv'=>$csv]);
            } elseif($action==='report') {
                if(!AgentRegistry::get('analytics',$id)->checkRequirements()['ready']) { throw new \RuntimeException('Configura modelo y conexión IA de analytics.'); }
                A::input($id,(int)($_POST['snapshot_id']??0)); A::queue($id,['action'=>'report','snapshot_id'=>(int)$_POST['snapshot_id']]);
            } elseif($action==='forward') {
                $index=filter_var($_POST['action_index']??null,FILTER_VALIDATE_INT);
                if($index===false||$index===null) { throw new \InvalidArgumentException('Acción inválida.'); }
                $target=$_POST['target']??''; if(!is_string($target)) { throw new \InvalidArgumentException('Destino inválido.'); }
                $job=A::forward($id,(int)($_POST['report_id']??0),$index,$target,$_POST);
                $_SESSION['flash']='Acción revisada encolada como trabajo #'.$job.'. El destino generará una propuesta; no se publica ni se aumenta inversión.'; redirect('analitica?report='.(int)$_POST['report_id']);
            } else { throw new \InvalidArgumentException('Acción de Analítica inválida.'); }
            $_SESSION['flash']='Trabajo encolado. Ejecuta cron/worker.php y recarga para ver los resultados.'; redirect('analitica');
        }
        $weeks=Database::query('SELECT id,period_start,currency FROM analytics_snapshots WHERE business_id=? ORDER BY period_start DESC LIMIT 52',[$id])->fetchAll();
        $report=null; $reportInput=null; $reportFresh=false; $input=null;
        if(isset($_GET['report'])) {
            $report=Database::query('SELECT * FROM analytics_reports WHERE business_id=? AND id=?',[$id,(int)$_GET['report']])->fetch();
            if(!$report) { throw new \RuntimeException('Reporte no disponible.'); } $snapshotId=(int)$report['snapshot_id'];
        } else { $snapshotId=(int)($_GET['snapshot']??($weeks[0]['id']??0)); }
        if($snapshotId) {
            $input=A::input($id,$snapshotId);
            if(!$report) { $report=Database::query('SELECT * FROM analytics_reports WHERE business_id=? AND snapshot_id=? ORDER BY id DESC LIMIT 1',[$id,$snapshotId])->fetch()?:null; }
            if($report) { $reportInput=json_decode($report['input_json'],true,32,JSON_THROW_ON_ERROR); $reportFresh=A::fingerprint($input)===$report['input_hash']; }
        }
        $history=Database::query('SELECT * FROM analytics_snapshots WHERE business_id=? ORDER BY period_start DESC LIMIT 12',[$id])->fetchAll();
        $chart=['labels'=>[],'leads'=>[],'conversion_rate'=>[],'ads_spend'=>[],'estimated_revenue'=>[]]; $chartCurrency=$input['snapshot']['currency']??$business['currency'];
        foreach(array_reverse($history) as $h) { $k=A::kpis($h); $chart['labels'][]=$h['period_start']; $chart['leads'][]=$k['leads']; $chart['conversion_rate'][]=$k['conversion_rate']; foreach(['ads_spend','estimated_revenue'] as $f) { $chart[$f][]=$h['currency']===$chartCurrency?$k[$f]:null; } }
        $reports=Database::query('SELECT r.id,s.period_start,r.created_at FROM analytics_reports r JOIN analytics_snapshots s ON s.business_id=r.business_id AND s.id=r.snapshot_id WHERE r.business_id=? ORDER BY r.id DESC LIMIT 20',[$id])->fetchAll();
        $research=Database::query('SELECT id,created_at FROM market_research_reports WHERE business_id=? ORDER BY id DESC LIMIT 20',[$id])->fetchAll();
        $jobs=Database::query("SELECT id,status,result FROM agent_jobs WHERE business_id=? AND agent_key='analytics' ORDER BY id DESC LIMIT 10",[$id])->fetchAll();
        $form=isset($_GET['new'])?null:($input['snapshot']??null); $defaultStart=(new \DateTimeImmutable('monday this week',new \DateTimeZone('UTC')))->modify('-7 days')->format('Y-m-d');
        $page='analitica'; require BASE_PATH.'/src/Views/app.php';
    }
}
