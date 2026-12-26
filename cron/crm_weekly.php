<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') { http_response_code(403); exit('Solo consola.'); }
require dirname(__DIR__).'/config/config.php';
use App\Core\Database;
use App\Services\CrmData;
// Encola análisis de la última semana completa; el worker realiza el trabajo pesado.
[$start]=CrmData::week((new DateTimeImmutable('monday this week',new DateTimeZone('UTC')))->modify('-7 days')->format('Y-m-d'));
$last=0;
do {
    $ids=Database::query("SELECT business_id FROM agents_config WHERE agent_key='sales' AND is_active=1 AND business_id>? ORDER BY business_id LIMIT 100",[$last])->fetchAll(PDO::FETCH_COLUMN);
    foreach($ids as $id) {
        $last=(int)$id;
        if(Database::query('SELECT id FROM crm_insights WHERE business_id=? AND week_start=?',[$id,$start])->fetchColumn()) { continue; }
        try { CrmData::queue((int)$id,['action'=>'analyze','week_start'=>$start],'crm-week:'.$start); }
        catch(Throwable $e) { fwrite(STDERR,'Negocio '.(int)$id.": no se pudo encolar; revisa configuración y cola.\n"); }
    }
} while(count($ids)===100);
echo "Programación semanal CRM terminada. Ejecuta cron/worker.php.\n";
