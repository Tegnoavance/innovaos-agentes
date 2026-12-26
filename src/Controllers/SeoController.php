<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth, Database};
use App\Agents\SeoWriterAgent;
use App\Services\{SeoArticle, WordPressClient};

final class SeoController {
    public function index(): void {
        $business = Auth::business(); $id = (int) $business['id'];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verify_csrf(); $action = $_POST['action'] ?? '';
            if ($action === 'generate') {
                $topic = $_POST['topic'] ?? '';
                if (!is_string($topic) || trim($topic)==='' || strlen($topic)>2000 || !preg_match('//u',$topic)) { throw new \InvalidArgumentException('Introduce un tema válido de hasta 2000 bytes.'); }
                if (!Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='seo'",[$id])->fetchColumn() || !(new SeoWriterAgent($id))->checkRequirements()['ready']) { throw new \RuntimeException('Activa y configura el redactor SEO, su modelo y las conexiones IA/WordPress.'); }
                SeoWriterAgent::queue($id,['topic'=>trim($topic)]);
                $_SESSION['flash'] = 'Redacción encolada. El cron generará el artículo y su aprobación.'; redirect('seo');
            }
            if (!in_array($action,['save','approve','reject','changes'],true)) { throw new \InvalidArgumentException('Acción SEO inválida.'); }
            $articleId = (int) ($_POST['article_id'] ?? 0);
            $a = SeoArticle::prepare($_POST,(new WordPressClient($id))->siteUrl());
            $db = Database::connection(); $db->beginTransaction();
            try {
                Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
                $old = Database::query('SELECT s.*,q.status AS approval_status FROM seo_articles s JOIN approvals_queue q ON q.id=s.approval_id AND q.business_id=s.business_id AND q.agent_key=\'seo\' WHERE s.id=? AND s.business_id=? FOR UPDATE',[$articleId,$id])->fetch();
                if (!$old || $old['status'] !== 'pending_approval') { throw new \RuntimeException('Solo se editan artículos pendientes. Los envíos iniciados o inciertos requieren revisión manual.'); }
                if (($_POST['version'] ?? '') !== hash('sha256',json_encode($old,JSON_THROW_ON_ERROR))) { throw new \RuntimeException('El artículo cambió en otra pestaña. Recarga antes de guardar.'); }
                if ($action === 'approve' && !Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='seo'",[$id])->fetchColumn()) { throw new \RuntimeException('Activa el redactor SEO para procesar el envío.'); }
                $sets = []; foreach (array_keys($a) as $field) { $sets[] = $field . '=?'; }
                Database::query('UPDATE seo_articles SET ' . implode(',',$sets) . ',status=? WHERE id=? AND business_id=?',array_merge(array_values($a),[$action === 'approve' ? 'queued' : 'pending_approval',$articleId,$id]));
                $status = match($action) {'approve'=>'approved','reject'=>'rejected','changes'=>'changes_requested',default=>'pending'};
                Database::query('UPDATE approvals_queue SET title=?,payload=?,status=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND business_id=?',[mb_substr($a['h1_title'],0,60,'UTF-8'),json_encode(['entity'=>'blog','article_id'=>$articleId]+$a,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),$status,Auth::requireUser()['id'],$old['approval_id'],$id]);
                if ($action === 'approve') { SeoWriterAgent::queue($id,['action'=>'send','article_id'=>$articleId]); }
                $db->commit();
            } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }
            $_SESSION['flash'] = $action === 'approve' ? 'Versión aprobada y envío de borrador encolado. blog_approved se emitirá al confirmar WordPress.' : 'Artículo guardado y puntuación recalculada.';
            redirect('seo?article=' . $articleId);
        }
        $items = Database::query('SELECT s.id,s.h1_title,s.rankmath_score,s.status,s.wp_post_id,q.status AS approval_status FROM seo_articles s JOIN approvals_queue q ON q.id=s.approval_id AND q.business_id=s.business_id WHERE s.business_id=? ORDER BY s.id DESC LIMIT 100',[$id])->fetchAll();
        $article = null;
        if (isset($_GET['article']) || isset($_GET['approval'])) {
            $byApproval = isset($_GET['approval']);
            $article = Database::query('SELECT s.*,q.status AS approval_status FROM seo_articles s JOIN approvals_queue q ON q.id=s.approval_id AND q.business_id=s.business_id AND q.agent_key=\'seo\' WHERE s.business_id=? AND s.' . ($byApproval ? 'approval_id' : 'id') . '=?',[$id,(int) ($byApproval ? $_GET['approval'] : $_GET['article'])])->fetch();
            if (!$article) { throw new \RuntimeException('Artículo no disponible para este negocio.'); }
        }
        $jobs = Database::query("SELECT id,status,result FROM agent_jobs WHERE business_id=? AND agent_key='seo' ORDER BY id DESC LIMIT 10",[$id])->fetchAll();
        $page = 'seo'; require BASE_PATH . '/src/Views/app.php';
    }
}
