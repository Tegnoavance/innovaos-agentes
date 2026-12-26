<?php
declare(strict_types=1);
namespace App\Services;
use App\Agents\AgentRegistry;
use PDO;
final class InstallationService {
    public const VERSION='1.0.0';
    public function __construct(private string $root) { $this->root=rtrim($root,'/\\'); }
    public function blocked(): bool {
        return file_exists($this->root.'/storage/installed.lock')||file_exists($this->root.'/config/env.php')||file_exists($this->root.'/storage/install.inprogress');
    }
    public function requirements(): array {
        $checks=['PHP >= 8.2'=>PHP_VERSION_ID>=80200,'PDO MySQL'=>extension_loaded('pdo_mysql'),'cURL'=>extension_loaded('curl'),'OpenSSL'=>extension_loaded('openssl'),'ZipArchive'=>class_exists(\ZipArchive::class)];
        foreach(['dom','mbstring','gd','fileinfo','iconv','zlib','simplexml'] as $ext) { $checks['Extensión '.$ext]=extension_loaded($ext); }
        foreach(['config','storage','storage/logs','storage/media'] as $dir) { $checks['Escritura en '.$dir.'/']=is_dir($this->root.'/'.$dir)&&is_writable($this->root.'/'.$dir); }
        return $checks;
    }
    public static function validate(array $p): array {
        $r=[];
        foreach(['db_host'=>253,'db_name'=>64,'db_user'=>128,'db_password'=>1000,'app_url'=>2000,'admin_name'=>150,'admin_email'=>190,'admin_password'=>72,'business_name'=>150] as $key=>$max) {
            $v=$p[$key]??'';
            if(!is_string($v)||strlen($v)>$max||str_contains($v,"\0")||!preg_match('//u',$v)) { throw new \InvalidArgumentException('Campo inválido: '.$key); }
            $r[$key]=in_array($key,['db_password','admin_password'],true)?$v:trim($v);
        }
        if(!preg_match('/^[A-Za-z0-9.-]+$/D',$r['db_host'])||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$r['db_name'])||$r['db_user']===''||preg_match('/[\x00-\x1F\x7F]/',$r['db_user'])) { throw new \InvalidArgumentException('Revisa host, base de datos y usuario MySQL. El puerto se indica por separado.'); }
        $port=filter_var($p['db_port']??3306,FILTER_VALIDATE_INT);
        if(!$port||$port<1||$port>65535) { throw new \InvalidArgumentException('Puerto MySQL inválido.'); } $r['db_port']=$port;
        $url=parse_url($r['app_url']);
        if(!filter_var($r['app_url'],FILTER_VALIDATE_URL)||!$url||($url['scheme']??'')!=='https'||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment'])||preg_match('/[\x00-\x20\x7F]/',$r['app_url'])) { throw new \InvalidArgumentException('La URL base debe ser HTTPS, sin credenciales, consulta ni fragmento. Usa la URL final del dominio o subcarpeta pública.'); }
        $r['app_url']=rtrim($r['app_url'],'/');
        if($r['admin_name']===''||$r['business_name']===''||!filter_var($r['admin_email'],FILTER_VALIDATE_EMAIL)||strlen($r['admin_password'])<12||preg_match('/[\x00-\x1F\x7F]/',$r['admin_password'])) { throw new \InvalidArgumentException('Completa nombre, negocio y correo válido. Contraseña del SuperAdmin: 12–72 bytes, sin caracteres de control.'); }
        return $r;
    }
    public function migrations(): array {
        $files=glob($this->root.'/database/migrations/*.sql')?:[]; sort($files,SORT_STRING);
        if(count($files)!==12) { throw new \RuntimeException('El paquete v1.0.0 debe contener las 12 migraciones originales.'); }
        foreach($files as $i=>$f) { if(!preg_match('/^'.sprintf('%03d',$i+1).'_[a-z0-9_]+\.sql$/D',basename($f))) { throw new \RuntimeException('Orden o nombre de migración inválido.'); } } return $files;
    }
    /** Divide SQL nativo sin separar punto y coma dentro de cadenas, identificadores o comentarios. */
    public static function statements(string $sql): array {
        $sql=preg_replace('/^\xEF\xBB\xBF/','',$sql); $result=[]; $buffer=''; $quote=null; $line=false; $block=false; $len=strlen($sql);
        for($i=0;$i<$len;$i++) {
            $c=$sql[$i]; $next=$sql[$i+1]??'';
            if($line) { if($c==="\n") { $line=false; $buffer.="\n"; } continue; }
            if($block) { if($c==='*'&&$next==='/') { $block=false; $i++; $buffer.=' '; } continue; }
            if($quote!==null) {
                $buffer.=$c;
                if($c==='\\'&&$quote!=='`'&&$next!=='') { $buffer.=$next; $i++; continue; }
                if($c===$quote) { if($next===$quote) { $buffer.=$next; $i++; } else { $quote=null; } } continue;
            }
            if($c==='"'||$c==="'"||$c==='`') { $quote=$c; $buffer.=$c; continue; }
            if($c==='#'||($c==='-'&&$next==='-'&&ctype_space($sql[$i+2]??' '))) { $line=true; $buffer.=' '; continue; }
            if($c==='/'&&$next==='*') { $block=true; $i++; continue; }
            if($c===';') { if(trim($buffer)!=='') { $result[]=trim($buffer); } $buffer=''; } else { $buffer.=$c; }
        }
        if($quote!==null||$block) { throw new \RuntimeException('Archivo SQL incompleto.'); }
        if(trim($buffer)!=='') { $result[]=trim($buffer); } return $result;
    }
    private static function writeExclusive(string $path,string $content): void {
        $mask=umask(0077);
        try { $h=@fopen($path,'xb'); } finally { umask($mask); }
        if(!$h) { throw new \RuntimeException('No se pudo crear el archivo de instalación sin sobrescribir datos.'); }
        try { if(fwrite($h,$content)!==strlen($content)||!fflush($h)) { throw new \RuntimeException('No se pudo escribir el archivo completo.'); } } finally { fclose($h); }
        @chmod($path,0600);
    }
    public function install(array $payload): array {
        $p=self::validate($payload);
        if($this->blocked()) { throw new \RuntimeException('Instalador deshabilitado: ya existe configuración, bloqueo o instalación incompleta.'); }
        if(in_array(false,$this->requirements(),true)) { throw new \RuntimeException('Faltan requisitos del hosting.'); }
        $files=$this->migrations(); $guard=@fopen($this->root.'/storage/install.guard','c');
        if(!$guard||!flock($guard,LOCK_EX|LOCK_NB)) { if($guard) { fclose($guard); } throw new \RuntimeException('Hay otra instalación en proceso.'); }
        $stage='conexión MySQL';
        try {
            if($this->blocked()) { throw new \RuntimeException('Instalador deshabilitado.'); }
            $pdo=new PDO('mysql:host='.$p['db_host'].';port='.$p['db_port'].';dbname='.$p['db_name'].';charset=utf8mb4',$p['db_user'],$p['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
            $server=(string)$pdo->query('SELECT VERSION()')->fetchColumn();
            preg_match('/\d+\.\d+\.\d+/',$server,$version);
            $maria=stripos($server,'mariadb')!==false;
            if(!$version||version_compare($version[0],$maria?'10.4.0':'8.0.0','<')) { throw new \RuntimeException('Requiere MySQL 8+ o MariaDB 10.4+.'); }
            $stage='comprobación de base vacía';
            $n=$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn();
            if((int)$n!==0) { throw new \RuntimeException('La base debe estar completamente vacía.'); }
            $pdo->exec("SET time_zone='+00:00'");
            $stage='reserva y configuración';
            self::writeExclusive($this->root.'/storage/install.inprogress',json_encode(['version'=>self::VERSION,'started_at'=>gmdate('c')],JSON_THROW_ON_ERROR));
            $env=require $this->root.'/config/env.example.php';
            if(!is_array($env)) { throw new \RuntimeException('Plantilla de configuración inválida.'); }
            $env=array_replace($env,['APP_URL'=>$p['app_url'],'APP_KEY'=>base64_encode(random_bytes(32)),'DB_HOST'=>$p['db_host'],'DB_PORT'=>$p['db_port'],'DB_NAME'=>$p['db_name'],'DB_USER'=>$p['db_user'],'DB_PASS'=>$p['db_password'],'SESSION_SECURE'=>true]);
            self::writeExclusive($this->root.'/config/env.php',"<?php\n// Generado por el instalador. No versionar ni cambiar APP_KEY tras guardar credenciales.\nreturn ".var_export($env,true).";\n");
            foreach($files as $file) { $stage=basename($file); $sql=file_get_contents($file); if($sql===false) { throw new \RuntimeException('No se pudo leer la migración.'); } foreach(self::statements($sql) as $statement) { $pdo->exec($statement); } }
            $stage='SuperAdmin y catálogo'; $pdo->beginTransaction();
            try {
                $q=$pdo->prepare('UPDATE users SET name=?,email=?,password_hash=?,is_active=1,failed_logins=0,locked_until=NULL WHERE id=1');
                $q->execute([$p['admin_name'],$p['admin_email'],password_hash($p['admin_password'],PASSWORD_DEFAULT)]);
                $pdo->prepare('UPDATE businesses SET name=? WHERE id=1 AND owner_user_id=1')->execute([$p['business_name']]);
                // Solo instalación nueva: elimina los tres placeholders sin datos operativos.
                $keys=array_keys(AgentRegistry::CATALOG); $placeholders=implode(',',array_fill(0,count($keys),'?'));
                $pdo->prepare('DELETE FROM agents_config WHERE business_id=1 AND agent_key NOT IN ('.$placeholders.')')->execute($keys);
                $q=$pdo->prepare('UPDATE agents_config SET display_name=? WHERE business_id=1 AND agent_key=?');
                foreach(AgentRegistry::CATALOG as $key=>[$name]) { $q->execute([$name,$key]); }
                if((int)$pdo->query('SELECT COUNT(*) FROM agents_config WHERE business_id=1')->fetchColumn()!==13) { throw new \RuntimeException('Catálogo incompleto.'); }
                $pdo->commit();
            } catch(\Throwable $e) { if($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
            $stage='bloqueo final';
            self::writeExclusive($this->root.'/storage/installed.lock',json_encode(['version'=>self::VERSION,'installed_at'=>gmdate('c'),'migration'=>basename(end($files))],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
            @unlink($this->root.'/storage/install.inprogress');
            return ['version'=>self::VERSION,'url'=>$p['app_url'],'migrations'=>array_map('basename',$files),'cron'=>$this->cronLine(),'server'=>$server];
        } catch(\Throwable $e) {
            // MySQL DDL no es atómico: no se eliminan tablas ni configuración al fallar.
            throw new \RuntimeException('No se completó la instalación en «'.$stage.'». Revisa conexión/permisos y usa una base vacía. Si existen env.php o install.inprogress, sigue la recuperación manual de INSTALL_CPANEL.md. No se ha borrado ningún dato.',0,$e);
        } finally { flock($guard,LOCK_UN); fclose($guard); }
    }
    public function cronLine(): string {
        $path=str_replace('\\','/',$this->root.'/cron/worker.php');
        $safe=preg_match('~^/[A-Za-z0-9_./-]+$~D',$path)?$path:"'".str_replace("'","'\\''",$path)."'";
        // En crontab incluso un % entre comillas inicia la entrada estándar.
        $safe=str_replace('%','\\%',$safe);
        return '* * * * * /usr/local/bin/php '.$safe.' >/dev/null 2>&1';
    }
}
