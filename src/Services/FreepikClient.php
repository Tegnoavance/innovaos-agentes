<?php
declare(strict_types=1);
namespace App\Services;

final class FreepikClient {
    // API oficial actual de Freepik/Magnific. No se siguen redirecciones con credenciales.
    private const BASE = 'https://api.magnific.com';
    public function __construct(private int $businessId) {}
    private function request(string $path, ?array $body = null): array {
        $key=(new IntegrationService())->get($this->businessId,'freepik')['api_key']??'';
        if (!$key || preg_match('/[\r\n]/',$key)) { throw new \RuntimeException('Configura la API Key de Freepik.'); }
        $r=(new HttpClient())->request(self::BASE.$path,$body===null?'GET':'POST',['x-magnific-api-key: '.$key,'Content-Type: application/json','Accept: application/json'],$body===null?null:MediaAsset::json($body));
        if ($r['status']<200 || $r['status']>=300) { throw new \RuntimeException('Freepik respondió HTTP '.$r['status'].'.'); }
        $out=json_decode($r['body'],true,64,JSON_THROW_ON_ERROR);
        if (!is_array($out)) { throw new \RuntimeException('Respuesta Freepik inválida.'); } return $out;
    }
    public function search(string $query): array {
        if (trim($query)==='' || strlen($query)>2000) { throw new \InvalidArgumentException('Búsqueda Freepik inválida.'); }
        $out=$this->request('/v1/resources?'.http_build_query(['term'=>$query,'limit'=>3,'filters'=>['content_type'=>['photo'=>1]]],'','&',PHP_QUERY_RFC3986));
        $rows=[];
        foreach (array_slice($out['data']??[],0,3) as $r) {
            if (!is_array($r) || empty($r['id']) || empty($r['image']['source']['url'])) { continue; }
            $rows[]=['id'=>(int)$r['id'],'title'=>$r['title']??'Stock','preview_url'=>$r['image']['source']['url'],'resource_url'=>$r['url']??'','author'=>$r['author']['name']??'','licenses'=>$r['licenses']??[]];
        }
        if (!$rows) { throw new \RuntimeException('Freepik no devolvió fotografías. Ajusta la búsqueda y genera otra propuesta.'); } return $rows;
    }
    public function stockDownload(int $resourceId): array {
        if ($resourceId<1) { throw new \InvalidArgumentException('Recurso inválido.'); }
        // Solicitar JPEG evita descargar ZIP/PSD y no requiere crear ni extraer archivos ZIP.
        $result=$this->request('/v1/resources/'.$resourceId.'/download/jpg');
        $url=$result['data']['url']??null;
        if (!is_string($url)) { throw new \RuntimeException('El recurso no ofrece descarga JPEG con esta licencia.'); }
        return ['url'=>$url];
    }
    public static function path(string $engine): string {
        return match ($engine) { 'mystic'=>'/v1/ai/mystic','flux'=>'/v1/ai/text-to-image/flux-dev','magnific'=>'/v1/ai/image-upscaler',default=>throw new \InvalidArgumentException('Motor no admitido.') };
    }
    public static function ratio(string $format): string {
        return match ($format) { '4:5'=>'social_post_4_5','1:1'=>'square_1_1','9:16'=>'social_story_9_16','16:9'=>'widescreen_16_9',default=>throw new \InvalidArgumentException('Formato inválido.') };
    }
    public function generate(array $asset, ?string $referenceBytes = null): array {
        MediaAsset::authorize($asset);
        $engine=$asset['engine']; $path=self::path($engine);
        $body=['prompt'=>$asset['prompt'],'aspect_ratio'=>self::ratio($asset['format'])];
        if ($engine==='mystic') { $body+=['resolution'=>'1k','model'=>'realism','filter_nsfw'=>true]; }
        if ($engine==='magnific') {
            if (!$referenceBytes) { throw new \RuntimeException('Magnific necesita una imagen de referencia local aprobada.'); }
            $body=['image'=>base64_encode($referenceBytes),'prompt'=>$asset['prompt'],'scale_factor'=>'2x','filter_nsfw'=>true];
        }
        return (new LLMClient())->mediaRequest($this->businessId,'freepik',$engine,(int)$asset['source_approval_id'],fn()=>self::normalize($this->request($path,$body)));
    }
    public function status(string $engine, string $id): array {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,190}$/D',$id)) { throw new \RuntimeException('ID de tarea inválido.'); }
        return self::normalize($this->request(self::path($engine).'/'.rawurlencode($id)));
    }
    public static function normalize(array $response): array {
        $d=$response['data']??null;
        if (!is_array($d)) { throw new \RuntimeException('Respuesta de tarea inválida.'); }
        $state=strtoupper((string)($d['status']??''));
        if (in_array($state,['FAILED','ERROR','CANCELED','CANCELLED'],true)) { throw new \RuntimeException('La tarea Freepik no pudo completarse.'); }
        $url=$d['generated'][0]??null;
        if (is_array($url)) { $url=$url['url']??null; }
        if (in_array($state,['COMPLETED','SUCCESS','SUCCEEDED'],true) && (!is_string($url) || $url==='')) { throw new \RuntimeException('Freepik completó la tarea sin una URL de imagen utilizable.'); }
        $id=$d['task_id']??null;
        if (!is_string($url) && !is_string($id)) { throw new \RuntimeException('El proveedor no devolvió archivo ni task_id.'); }
        return ['task_id'=>$id,'url'=>is_string($url)?$url:null,'status'=>is_string($url)?'completed':'pending'];
    }
    /** Adaptador opcional de Images; el punto de control y gasto sigue siendo LLMClient. */
    public function openAIImage(array $asset): array {
        MediaAsset::authorize($asset);
        $key=(new IntegrationService())->get($this->businessId,'openai')['api_key']??'';
        if (!$key || preg_match('/[\r\n]/',$key)) { throw new \RuntimeException('Configura la API Key OpenAI.'); }
        $size=match ($asset['format']) { '1:1'=>'1024x1024','16:9'=>'1536x1024',default=>'1024x1536' };
        return (new LLMClient())->mediaRequest($this->businessId,'openai',$asset['engine'],(int)$asset['source_approval_id'],function() use ($asset,$key,$size): array {
            $r=(new HttpClient())->request('https://api.openai.com/v1/images/generations','POST',['Authorization: Bearer '.$key,'Content-Type: application/json'],MediaAsset::json(['model'=>$asset['engine'],'prompt'=>$asset['prompt'],'n'=>1,'size'=>$size,'quality'=>'low','output_format'=>'png']),31457280);
            if ($r['status']!==200) { throw new \RuntimeException('OpenAI Images respondió HTTP '.$r['status'].'.'); }
            $d=json_decode($r['body'],true,64,JSON_THROW_ON_ERROR);
            $bytes=base64_decode($d['data'][0]['b64_json']??'',true);
            if (!$bytes) { throw new \RuntimeException('OpenAI no devolvió imagen.'); }
            return ['bytes'=>$bytes,'usage'=>$d['usage']??[]];
        });
    }
}
