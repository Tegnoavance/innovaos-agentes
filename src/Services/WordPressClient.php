<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;

final class WordPressClient {
    public function __construct(private int $businessId) {}
    public function siteUrl(): string { return rtrim((new IntegrationService())->get($this->businessId, 'wordpress')['url'] ?? '', '/'); }
    private function request(string $path, string $method = 'GET', ?array $data = null): array {
        if (PHP_SAPI !== 'cli') { throw new \RuntimeException('WordPress se consulta mediante cron/worker.php.'); }
        $c = (new IntegrationService())->get($this->businessId, 'wordpress');
        if (empty($c['url']) || empty($c['username']) || empty($c['password']) || str_contains($c['username'], ':')) { throw new \RuntimeException('Configura URL, usuario y Application Password de WordPress.'); }
        $response = (new HttpClient())->request(rtrim($c['url'], '/') . '/wp-json/wp/v2/' . $path, $method, ['Accept: application/json','Content-Type: application/json','Authorization: Basic ' . base64_encode($c['username'] . ':' . $c['password'])], $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR));
        if ($response['status'] < 200 || $response['status'] >= 300) { throw new \RuntimeException('WordPress respondió HTTP ' . $response['status'] . '. Revisa permisos y el registro REST de los meta Rank Math.'); }
        return json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
    }
    public function publishedPosts(): array {
        $posts = [];
        // Hasta 500 publicaciones recientes, en páginas de 100 para acotar el contexto.
        for ($page = 1; $page <= 5; $page++) {
            $rows = $this->request('posts?' . http_build_query(['status'=>'publish','per_page'=>100,'page'=>$page,'_fields'=>'id,title,link']));
            foreach ($rows as $row) { if (isset($row['title']['rendered'],$row['link']) && NewsHtml::safeUrl($row['link'])) { $posts[] = ['title'=>html_entity_decode(strip_tags($row['title']['rendered']),ENT_QUOTES | ENT_HTML5,'UTF-8'),'url'=>$row['link']]; } }
            if (count($rows) < 100) { break; }
        }
        return $posts;
    }
    public function createDraft(int $articleId): int {
        $db = Database::connection(); $db->beginTransaction();
        try {
            Database::query('SELECT id FROM businesses WHERE id=? FOR UPDATE', [$this->businessId]);
            $a = Database::query("SELECT s.*,q.status AS approval_status,q.payload AS approval_payload FROM seo_articles s JOIN approvals_queue q ON q.id=s.approval_id AND q.business_id=s.business_id AND q.agent_key='seo' WHERE s.id=? AND s.business_id=? FOR UPDATE", [$articleId,$this->businessId])->fetch();
            if (!$a || $a['approval_status'] !== 'approved' || $a['status'] !== 'sending' || $a['wp_post_id']) { throw new \RuntimeException('El borrador requiere aprobación vigente y un envío nuevo.'); }
            $snapshot = json_decode($a['approval_payload'], true, 64, JSON_THROW_ON_ERROR);
            foreach (SeoArticle::FIELDS as $field) {
                $expected = $snapshot[$field] ?? null; $actual = $a[$field];
                $isJson = in_array($field,['secondary_keywords','internal_links_json','image_prompts_json'],true);
                if ($isJson) {
                    $expected = is_string($expected) ? json_decode($expected,true,32,JSON_THROW_ON_ERROR) : null;
                    $actual = json_decode($actual,true,32,JSON_THROW_ON_ERROR);
                }
                // MySQL normaliza el orden de las claves de objetos JSON.
                if ($isJson ? $expected != $actual : $expected !== $actual) { throw new \RuntimeException('El artículo no coincide con la versión aprobada.'); }
            }
            // Mantener bloqueo durante la petición impide revocar/cambiar la versión en pleno envío.
            $response = $this->request('posts', 'POST', ['status'=>'draft','title'=>$a['h1_title'],'content'=>$a['html_content'],'slug'=>$a['slug'],'meta'=>['rank_math_focus_keyword'=>$a['focus_keyword'],'rank_math_title'=>$a['seo_title'],'rank_math_description'=>$a['meta_description']]]);
            if (empty($response['id']) || ($response['status'] ?? '') !== 'draft') { throw new \RuntimeException('Respuesta inesperada de WordPress; comprueba los borradores antes de actuar.'); }
            foreach (['rank_math_focus_keyword'=>'focus_keyword','rank_math_title'=>'seo_title','rank_math_description'=>'meta_description'] as $meta=>$field) {
                if (($response['meta'][$meta] ?? null) !== $a[$field]) { throw new \RuntimeException('WordPress creó el borrador pero no confirmó sus meta SEO. Revisa el snippet REST y el borrador antes de actuar.'); }
            }
            Database::query("UPDATE seo_articles SET wp_post_id=?,status='draft',error_message=NULL WHERE id=? AND business_id=?",[(int) $response['id'],$articleId,$this->businessId]);
            (new \App\Orchestrator\OrchestratorEngine())->dispatch($this->businessId,'blog_approved',['article_id'=>$articleId,'approval_id'=>(int) $a['approval_id'],'title'=>$a['h1_title'],'wp_post_id'=>(int) $response['id']], 'seo');
            $db->commit(); return (int) $response['id'];
        } catch (\Throwable $error) {
            if ($db->inTransaction()) { $db->rollBack(); }
            // Conservar el ID conocido incluso si falla la comprobación de meta o el evento.
            if (!empty($response['id']) && is_numeric($response['id'])) {
                Database::query("UPDATE seo_articles SET wp_post_id=?,status='failed' WHERE id=? AND business_id=?",[(int) $response['id'],$articleId,$this->businessId]);
            }
            throw $error;
        }
    }
    public static function metaSnippet(): string {
        return <<<'PHP'
// Pegar dentro de PHP en functions.php del tema hijo o un plugin propio.
add_action('init', function () {
    foreach (['rank_math_focus_keyword', 'rank_math_title', 'rank_math_description'] as $key) {
        register_post_meta('post', $key, [
            'type' => 'string', 'single' => true, 'show_in_rest' => true,
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback' => static function ($allowed, $meta_key, $post_id) {
                return current_user_can('edit_post', $post_id);
            },
        ]);
    }
});
PHP;
    }
}
