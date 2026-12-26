<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database};
use App\Services\StrategyData as D;
use App\Orchestrator\OrchestratorEngine;
final class StrategyController {
    public function index(): void {
        $business=Auth::business(); $id=(int)$business['id'];
        if($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $action=$_POST['action']??'';
            switch($action) {
                case 'competitor':
                    Database::query("INSERT INTO business_knowledge (business_id,title,source_type,content) VALUES (?,?,'competitor',?)",[$id,D::text($_POST['name']??null,190),D::text($_POST['notes']??null,4000)]);
                    break;
                case 'research': D::queue($id,'research',['niche'=>D::text($_POST['niche']??null)]); break;
                case 'strategy':
                    $reportId=(int)($_POST['report_id']??0);
                    if(!Database::query('SELECT id FROM market_research_reports WHERE business_id=? AND id=?',[$id,$reportId])->fetchColumn()) { throw new \RuntimeException('Investigación no disponible.'); }
                    D::queue($id,'strategy',['report_id'=>$reportId,'month'=>D::month($_POST['month']??null),'goals'=>D::text($_POST['goals']??null,4000)]); break;
                case 'send':
                    $report=Database::query('SELECT opportunities FROM market_research_reports WHERE business_id=? AND id=?',[$id,(int)($_POST['report_id']??0)])->fetch();
                    $rows=$report?json_decode($report['opportunities'],true,64,JSON_THROW_ON_ERROR):[];
                    $index=filter_var($_POST['opportunity']??null,FILTER_VALIDATE_INT);
                    if($index===false||$index===null||!isset($rows[$index])) { throw new \RuntimeException('Oportunidad no disponible.'); }
                    $target=$_POST['target']??'';
                    if(!in_array($target,['seo','social'],true)) { throw new \InvalidArgumentException('Destino inválido.'); }
                    $op=$rows[$index]; $brief=D::brief($op);
                    // Ambos destinos consumen la oportunidad guardada, no texto recibido del navegador.
                    D::queue($id,$target,['topic'=>$op['title'],'title'=>$op['title'],'opportunity'=>$op,'objective'=>'Desarrollar esta oportunidad de mercado: '.$brief,'research_report_id'=>(int)$_POST['report_id'],'opportunity_index'=>$index]); break;
                case 'approve': case 'reject': case 'changes':
                    $this->review($id,$action); break;
                default: throw new \InvalidArgumentException('Acción inválida.');
            }
            $_SESSION['flash']='Solicitud registrada. Las generaciones se procesan mediante cron.';
            redirect('estrategia?tab='.(in_array($action,['strategy','approve','reject','changes'],true)?'plan':'research'));
        }
        $reports=Database::query('SELECT * FROM market_research_reports WHERE business_id=? ORDER BY id DESC LIMIT 20',[$id])->fetchAll();
        $plans=Database::query("SELECT p.*,a.status AS approval_status FROM commercial_plans p JOIN approvals_queue a ON a.id=p.approval_id AND a.business_id=p.business_id AND a.agent_key='strategy' WHERE p.business_id=? ORDER BY p.id DESC LIMIT 30",[$id])->fetchAll();
        $competitors=Database::query("SELECT id,title,content FROM business_knowledge WHERE business_id=? AND source_type='competitor' ORDER BY id DESC LIMIT 20",[$id])->fetchAll();
        $jobs=Database::query("SELECT id,agent_key,status,result FROM agent_jobs WHERE business_id=? AND agent_key IN ('research','strategy') ORDER BY id DESC LIMIT 10",[$id])->fetchAll();
        $page='estrategia'; require BASE_PATH.'/src/Views/app.php';
    }
    private function review(int $id,string $action): void {
        $db=Database::connection(); $db->beginTransaction();
        try {
            Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
            $p=Database::query("SELECT p.*,a.status AS approval_status FROM commercial_plans p JOIN approvals_queue a ON a.id=p.approval_id AND a.business_id=p.business_id AND a.agent_key='strategy' WHERE p.business_id=? AND p.id=? FOR UPDATE",[$id,(int)($_POST['plan_id']??0)])->fetch();
            if(!$p||(string)$p['version']!==($_POST['version']??'')) { throw new \RuntimeException('El plan cambió. Recarga antes de revisar.'); }
            $status=match($action) {'approve'=>'approved','reject'=>'rejected',default=>'changes_requested'};
            if($p['approval_status']===$status) { $db->commit(); return; }
            $plan=D::plan(['hook_offer'=>$p['hook_offer'],'focus_services'=>json_decode($p['focus_services'],true,64,JSON_THROW_ON_ERROR),'key_messages'=>json_decode($p['key_messages'],true,64,JSON_THROW_ON_ERROR),'objections'=>json_decode($p['objections'],true,64,JSON_THROW_ON_ERROR),'weekly_priorities'=>json_decode($p['weekly_priorities'],true,64,JSON_THROW_ON_ERROR)]);
            Database::query('UPDATE approvals_queue SET status=?,payload=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND business_id=?',[$status,D::json(['entity'=>'monthly_plan','plan_id'=>(int)$p['id'],'month'=>$p['month'],'goals'=>$p['goals'],'plan'=>$plan]),Auth::requireUser()['id'],$p['approval_id'],$id]);
            // Un solo plan activo por negocio. La fila del negocio serializa aprobaciones simultáneas.
            if($action==='approve') { Database::query('UPDATE commercial_plans SET is_active_plan=0 WHERE business_id=? AND is_active_plan=1',[$id]); }
            Database::query('UPDATE commercial_plans SET is_active_plan=?,version=version+1 WHERE business_id=? AND id=?',[$action==='approve'?1:0,$id,$p['id']]);
            if($action==='approve') { (new OrchestratorEngine())->dispatch($id,'monthly_plan_approved',['entity'=>'monthly_plan','plan_id'=>(int)$p['id'],'approval_id'=>(int)$p['approval_id'],'month'=>$p['month'],'title'=>'Plan Comercial '.$p['month']],'strategy'); }
            $db->commit();
        } catch(\Throwable $e) { if($db->inTransaction()) { $db->rollBack(); } throw $e; }
    }
}
