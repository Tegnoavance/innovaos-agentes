<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth, Database};
use App\Agents\NewsRadarAgent;
use App\Orchestrator\OrchestratorEngine;
use App\Services\{CryptoService, NewsHtml};
final class NewsController {
    private function text(string $key, int $max = 190): string {
        $value = $_POST[$key] ?? '';
        if (!is_string($value) || strlen($value) > $max || !preg_match('//u',$value)) { throw new \InvalidArgumentException('Campo inválido: ' . $key); }
        return trim($value);
    }
    public function index(): void {
        $business = Auth::business(); $id = (int) $business['id'];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verify_csrf(); $action = $this->text('action',30); $message = 'Configuración guardada.';
            if ($action === 'settings') {
                $threshold = filter_var($_POST['threshold'] ?? null,FILTER_VALIDATE_INT,['options' => ['min_range' => 1,'max_range' => 100]]);
                $recipient = $this->text('recipient'); $sender = $this->text('sender'); $mode = $this->text('link_mode',20); $token = $this->text('telegraph_token',2000);
                if (!$threshold || !in_array($mode,['own','telegraph','both'],true) || ($recipient !== '' && (!filter_var($recipient,FILTER_VALIDATE_EMAIL) || !filter_var($sender,FILTER_VALIDATE_EMAIL))) || preg_match('/[\r\n]/',$recipient . $sender)) { throw new \InvalidArgumentException('Revisa umbral, modo y direcciones de correo.'); }
                $encrypted = $token !== '' ? (new CryptoService())->encrypt($token) : null;
                $old = Database::query('SELECT telegraph_token_encrypted FROM news_radar_settings WHERE business_id=?',[$id])->fetchColumn();
                if ($mode !== 'own' && !$encrypted && !$old) { throw new \InvalidArgumentException('Introduce el access_token de una cuenta de Telegraph.'); }
                Database::query('INSERT INTO news_radar_settings (business_id,threshold,recipient,sender,link_mode,telegraph_token_encrypted) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE threshold=VALUES(threshold),recipient=VALUES(recipient),sender=VALUES(sender),link_mode=VALUES(link_mode),telegraph_token_encrypted=COALESCE(VALUES(telegraph_token_encrypted),telegraph_token_encrypted)',[$id,$threshold,$recipient,$sender,$mode,$encrypted]);
            } elseif ($action === 'source') {
                $name = $this->text('name'); $type = $this->text('source_type',20); $feed = $this->text('feed_url',2000); $keywords = $this->text('keywords',500);
                if (!$name || !in_array($type,['rss','google_news','keywords'],true)) { throw new \InvalidArgumentException('Nombre y tipo de fuente obligatorios.'); }
                if (($type === 'keywords' && !$keywords) || ($type !== 'keywords' && (!NewsHtml::safeUrl($feed) || parse_url($feed,PHP_URL_SCHEME) !== 'https'))) { throw new \InvalidArgumentException('Introduce palabras clave o una URL RSS HTTPS.'); }
                if ($type === 'google_news' && strtolower(parse_url($feed,PHP_URL_HOST) ?: '') !== 'news.google.com') { throw new \InvalidArgumentException('Google News RSS requiere news.google.com.'); }
                if ((int) Database::query('SELECT COUNT(*) FROM news_sources WHERE business_id=?',[$id])->fetchColumn() >= 20) { throw new \RuntimeException('Máximo 20 fuentes por negocio.'); }
                Database::query('INSERT INTO news_sources (business_id,name,source_type,feed_url,keywords) VALUES (?,?,?,?,?)',[$id,$name,$type,$type === 'keywords' ? null : $feed,$keywords]);
            } elseif ($action === 'toggle') {
                Database::query('UPDATE news_sources SET is_active=1-is_active WHERE id=? AND business_id=?',[(int) ($_POST['source_id'] ?? 0),$id]);
            } elseif ($action === 'scan') {
                if (!Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='news_radar'",[$id])->fetchColumn()) { throw new \RuntimeException('Activa y configura Radar de Noticias en Mis agentes.'); }
                NewsRadarAgent::queue($id,['action' => 'scan']); $message = 'Revisión encolada; cron procesará fuentes y notas aprobadas.';
            } elseif (in_array($action,['approve','send'],true)) {
                $itemId = (int) ($_POST['item_id'] ?? 0); $db = Database::connection(); $db->beginTransaction();
                try {
                    Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE',[$id]);
                    $item = Database::query('SELECT * FROM news_items WHERE id=? AND business_id=? FOR UPDATE',[$itemId,$id])->fetch();
                    if (!$item || !$item['full_html']) { throw new \RuntimeException('Noticia no disponible.'); }
                    if ($action === 'approve') {
                        if ($item['status'] !== 'pending_approval') { throw new \RuntimeException('La noticia no está pendiente de aprobación.'); }
                        Database::query("UPDATE approvals_queue SET status='approved',reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND business_id=? AND agent_key='news_radar'",[Auth::requireUser()['id'],$item['approval_id'],$id]);
                        NewsRadarAgent::queue($id,['action' => 'publish','item_id' => $itemId]); $message = 'Nota aprobada; publicación y correo encolados.';
                    } else {
                        $target = $this->text('target',20);
                        if (!in_array($target,['seo','social','email'],true)) { throw new \InvalidArgumentException('Destino inválido.'); }
                        $result = (new OrchestratorEngine())->dispatch($id,'manual_campaign_trigger',['news_item_id' => $itemId,'title' => $item['title'],'summary' => $item['summary'],'html' => $item['full_html'],'original_url' => $item['original_url']], 'news_radar',[$target]);
                        $message = $result['jobs'] ? 'Tarea encolada. El especialista ejecutará la lógica disponible en su fase.' : 'No se encoló: ' . implode('; ', array_merge(...array_values($result['skipped'])));
                    }
                    $db->commit();
                } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }
            } else { throw new \InvalidArgumentException('Acción desconocida.'); }
            $_SESSION['flash'] = $message; redirect('noticias');
        }
        $settings = Database::query('SELECT threshold,recipient,sender,link_mode FROM news_radar_settings WHERE business_id=?',[$id])->fetch() ?: ['threshold' => 75,'recipient' => '', 'sender' => '', 'link_mode' => 'own'];
        $sources = Database::query('SELECT * FROM news_sources WHERE business_id=? ORDER BY id',[$id])->fetchAll();
        $min = max(1,min(100,(int) ($_GET['min_score'] ?? 1)));
        $items = Database::query('SELECT n.*,a.payload AS approval_payload FROM news_items n LEFT JOIN approvals_queue a ON a.id=n.approval_id AND a.business_id=n.business_id WHERE n.business_id=? AND (n.score>=? OR (?=1 AND n.score IS NULL)) ORDER BY n.id DESC LIMIT 100',[$id,$min,$min])->fetchAll();
        $page = 'noticias'; require BASE_PATH . '/src/Views/app.php';
    }
    public function show(string $slug): void {
        $item = Database::query('SELECT n.*,b.name AS business_name FROM news_items n JOIN businesses b ON b.id=n.business_id JOIN approvals_queue a ON a.id=n.approval_id AND a.business_id=n.business_id WHERE n.public_slug=? AND n.own_published=1 AND a.status=\'approved\'',[$slug])->fetch();
        if (!$item) { http_response_code(404); echo 'Nota no encontrada.'; return; }
        header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; frame-ancestors \'none\'');
        require BASE_PATH . '/src/Views/news_public.php';
    }
}
