<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database};
use App\Agents\AgentRegistry;
use App\Services\{CopyAsset,StrategyData};
final class CopywritingController {
    public function index(): void {
        $business=Auth::business(); $id=(int)$business['id'];
        if($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $action=$_POST['action']??'';
            if($action==='generate') {
                $type=StrategyData::text($_POST['type']??null,40); CopyAsset::fields($type);
                $brief=StrategyData::text($_POST['brief']??null,4000);
                if(!Database::query("SELECT is_active FROM agents_config WHERE business_id=? AND agent_key='content'",[$id])->fetchColumn()||!AgentRegistry::get('content',$id)->checkRequirements()['ready']) { throw new \RuntimeException('Activa y configura el Copywriter y aprueba un plan del mes actual.'); }
                Database::query("INSERT INTO agent_jobs (business_id,agent_key,job_type,payload) VALUES (?,'content','agent',?)",[$id,StrategyData::json(['type'=>$type,'brief'=>$brief])]);
                $_SESSION['flash']='Generación encolada. Ejecuta el cron y recarga para ver el resultado.'; redirect('copywriting');
            }
            if($action!=='save') { throw new \InvalidArgumentException('Acción inválida.'); }
            $assetId=(int)($_POST['asset_id']??0);
            $asset=Database::query('SELECT * FROM copy_assets WHERE business_id=? AND id=?',[$id,$assetId])->fetch();
            if(!$asset) { throw new \RuntimeException('Pieza no disponible.'); }
            $data=$_POST['piece']??null;
            if(!is_array($data)) { throw new \InvalidArgumentException('El contenido debe ser un objeto JSON.'); }
            if(strlen(StrategyData::json($data))>100000) { throw new \InvalidArgumentException('El contenido supera el tamaño permitido.'); }
            $data=CopyAsset::validate($asset['type'],$data); $exports=CopyAsset::exports($asset['type'],$data);
            $status=$_POST['status']??'draft';
            if(!in_array($status,['draft','reviewed'],true)) { throw new \InvalidArgumentException('Estado inválido.'); }
            $saved=Database::query('UPDATE copy_assets SET title=?,content=?,export_html=?,status=?,version=version+1 WHERE business_id=? AND id=? AND version=?',[$data['title'],StrategyData::json($data),$exports['html'],$status,$id,$assetId,(int)($_POST['version']??0)]);
            if($saved->rowCount()!==1) { throw new \RuntimeException('La pieza cambió en otra pestaña. Recarga antes de guardar.'); }
            $_SESSION['flash']='Pieza guardada. Vista previa y exportaciones actualizadas.'; redirect('copywriting?id='.$assetId);
        }
        $assets=Database::query('SELECT id,type,title,status FROM copy_assets WHERE business_id=? ORDER BY id DESC LIMIT 30',[$id])->fetchAll();
        $asset=null; $exports=[];
        if(isset($_GET['id'])) {
            $asset=Database::query('SELECT * FROM copy_assets WHERE business_id=? AND id=?',[$id,(int)$_GET['id']])->fetch();
            if(!$asset) { throw new \RuntimeException('Pieza no disponible.'); }
            $data=json_decode($asset['content'],true,32,JSON_THROW_ON_ERROR); $exports=CopyAsset::exports($asset['type'],$data);
        }
        $jobs=Database::query("SELECT id,status,result FROM agent_jobs WHERE business_id=? AND agent_key='content' ORDER BY id DESC LIMIT 10",[$id])->fetchAll();
        try { $offer=CopyAsset::offer($id); } catch(\RuntimeException $e) { $offer=null; }
        $page='copywriting'; require BASE_PATH.'/src/Views/app.php';
    }
}
