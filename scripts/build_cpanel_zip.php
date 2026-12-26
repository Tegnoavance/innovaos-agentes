<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') { http_response_code(403); exit('Solo consola.'); }
if(PHP_VERSION_ID<80200||!class_exists(ZipArchive::class)) { fwrite(STDERR,"Requiere PHP 8.2+ y ZipArchive. En Windows puedes ejecutar php -d extension=zip scripts/build_cpanel_zip.php.\n"); exit(1); }
$root=realpath(dirname(__DIR__));
if($root===false) { throw new RuntimeException('No se encontró la raíz del proyecto.'); }
$root=str_replace('\\','/',$root); $dist=$root.'/dist';
if(!is_dir($dist)&&!mkdir($dist,0755,true)) { throw new RuntimeException('No se pudo crear dist/.'); }
$target=$dist.'/innovaos-cpanel-v1.0.0.zip'; $temporary=$target.'.tmp';
$excluded=static function(string $relative): bool {
    $p=strtolower(str_replace('\\','/',$relative)); $base=basename($p);
    if(preg_match('~(?:^|/)(?:\.git|dist|node_modules|vendor|tests|\.idea|\.vscode)(?:/|$)~',$p)) { return true; }
    if($base==='.env'||str_starts_with($base,'.env.')||$p==='config/env.php'||$base==='installed.lock') { return true; }
    if(preg_match('/(?:\.(?:log|tmp|temp|bak|dump|zip|gz|pem|key|p12|pfx|lock)|~)$/D',$base)||in_array($base,['desktop.ini','thumbs.db','.ds_store'],true)) { return true; }
    if(str_starts_with($p,'storage/')) { return !in_array($p,['storage/.htaccess','storage/logs/.gitkeep','storage/media/.gitkeep'],true); }
    if(str_starts_with($p,'config/')) { return !in_array($p,['config/config.php','config/env.example.php'],true); }
    return false;
};
$files=[];
foreach(['README.md','INSTALL_CPANEL.md','PROJECT_STATUS.md','AGENTS.md','.gitignore','.htaccess','storage/.htaccess','storage/logs/.gitkeep','storage/media/.gitkeep'] as $relative) {
    if(!is_file($root.'/'.$relative)) { if($relative==='.htaccess') { continue; } throw new RuntimeException('Falta archivo del paquete: '.$relative); }
    $files[$relative]=$root.'/'.$relative;
}
foreach(['src','public','config','cron','database/migrations','scripts'] as $dir) {
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir,FilesystemIterator::SKIP_DOTS));
    foreach($iterator as $item) {
        $path=str_replace('\\','/',$item->getPathname()); $relative=substr($path,strlen($root)+1);
        if($excluded($relative)) { continue; }
        if($item->isLink()||!$item->isFile()) { throw new RuntimeException('No se empaquetan enlaces o archivos especiales: '.$relative); }
        $resolved=realpath($path);
        if($resolved===false||!str_starts_with(str_replace('\\','/',$resolved),$root.'/')) { throw new RuntimeException('Archivo fuera de la raíz autorizada.'); }
        $files[$relative]=$path;
    }
}
ksort($files,SORT_STRING);
if(count(array_filter(array_keys($files),static fn($p)=>preg_match('~^database/migrations/\d{3}_[a-z0-9_]+\.sql$~D',$p)))!==12) { throw new RuntimeException('Se requieren las 12 migraciones.'); }
foreach($files as $relative=>$file) {
    if($excluded($relative)) { throw new RuntimeException('Archivo excluido en la selección: '.$relative); }
    $text=file_get_contents($file);
    if($text===false) { throw new RuntimeException('No se pudo leer '.$relative); }
    // Solo se informa el nombre del archivo; nunca se imprime un secreto detectado.
    if(preg_match('~(?:sk-(?:ant-)?[A-Za-z0-9_-]{24,}|gh[pousr]_[A-Za-z0-9]{24,}|AKIA[0-9A-Z]{16}|-----BEGIN(?: RSA| EC| OPENSSH)? PRIVATE KEY-----)~',$text)) { throw new RuntimeException('Posible secreto: revisa '.$relative); }
}
$zip=new ZipArchive();
if($zip->open($temporary,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) { throw new RuntimeException('No se pudo crear el ZIP temporal.'); }
$opened=true;
try {
    foreach(['storage','storage/logs','storage/media'] as $dir) { if(!$zip->addEmptyDir($dir)) { throw new RuntimeException('No se pudo agregar la carpeta '.$dir); } $zip->setExternalAttributesName($dir.'/',ZipArchive::OPSYS_UNIX,(0040755<<16)); }
    foreach($files as $relative=>$file) {
        if(!$zip->addFile($file,$relative)||!$zip->setCompressionName($relative,ZipArchive::CM_DEFLATE,9)||!$zip->setExternalAttributesName($relative,ZipArchive::OPSYS_UNIX,(0100644<<16))) { throw new RuntimeException('No se pudo agregar '.$relative); }
    }
    if(!$zip->close()) { throw new RuntimeException('No se pudo finalizar el archivo ZIP.'); }
    $opened=false;
    $check=new ZipArchive();
    if($check->open($temporary,ZipArchive::CHECKCONS)!==true) { throw new RuntimeException('Falló la comprobación de integridad ZIP.'); }
    try {
        for($i=0;$i<$check->numFiles;$i++) {
            $name=$check->getNameIndex($i);
            if($name===false||str_starts_with($name,'/')||str_contains($name,'..')||(!str_ends_with($name,'/')&&$excluded($name))) { throw new RuntimeException('Entrada no autorizada en ZIP.'); }
            if(!str_ends_with($name,'/')) { $content=$check->getFromIndex($i); if($content===false||!hash_equals(hash_file('sha256',$files[$name]),hash('sha256',$content))) { throw new RuntimeException('Contenido ZIP no coincide: '.$name); } }
        }
    } finally { $check->close(); }
    if(is_file($target)&&!unlink($target)) { throw new RuntimeException('No se pudo sustituir el ZIP anterior.'); }
    if(!rename($temporary,$target)) { throw new RuntimeException('No se pudo mover el ZIP final.'); }
} catch(Throwable $e) {
    if($opened) { try { $zip->close(); } catch(Throwable $ignored) {} }
    if(is_file($temporary)) { unlink($temporary); } throw $e;
}
clearstatcache(true,$target);
echo 'ZIP: '.$target.PHP_EOL.'Archivos: '.count($files).PHP_EOL.'Bytes: '.filesize($target).PHP_EOL.'SHA-256: '.hash_file('sha256',$target).PHP_EOL;
