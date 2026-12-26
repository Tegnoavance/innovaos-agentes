<?php
declare(strict_types=1);
namespace App\Services;

final class MediaStorage {
    public static function directory(int $businessId): string {
        if ($businessId < 1) { throw new \InvalidArgumentException('Negocio inválido.'); }
        $root = BASE_PATH . '/storage/media';
        $dir = $root . '/' . $businessId;
        if ((!is_dir($dir) && !mkdir($dir, 0750, true)) || is_link($dir) || realpath(dirname($dir)) !== realpath($root)) { throw new \RuntimeException('Almacenamiento no disponible.'); }
        return $dir;
    }
    public static function resolve(int $businessId, string $relative): string {
        $dir = realpath(self::directory($businessId));
        $path = realpath(BASE_PATH . '/' . $relative);
        if (!$path || dirname($path) !== $dir || is_link(BASE_PATH . '/' . $relative) || !is_file($path)) { throw new \RuntimeException('Archivo no disponible.'); }
        return $path;
    }
    public static function save(int $businessId, string $bytes, string $format, bool $video = false): string {
        if (!in_array($format,MediaAsset::FORMATS,true)) { throw new \InvalidArgumentException('Formato inválido.'); }
        if ($bytes === '' || strlen($bytes) > ($video ? 52428800 : 20971520)) { throw new \RuntimeException('Archivo vacío o demasiado grande.'); }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($video) {
            $extension = match ($mime) { 'video/mp4' => 'mp4', 'video/webm' => 'webm', default => throw new \RuntimeException('El proveedor no devolvió un video MP4/WebM.') };
        } else {
            if (!in_array($mime, ['image/jpeg','image/png','image/webp'], true)) { throw new \RuntimeException('Solo se admiten imágenes JPEG, PNG o WebP.'); }
            $size = getimagesizefromstring($bytes);
            if (!$size || $size[0] * $size[1] > 26000000) { throw new \RuntimeException('Dimensiones de imagen fuera de límites.'); }
            $memoryLimit=trim((string)ini_get('memory_limit'));
            if (preg_match('/^(\d+)\s*([KMG]?)$/i',$memoryLimit,$parts)) {
                $factor=match (strtoupper($parts[2])) { 'G'=>1073741824,'M'=>1048576,'K'=>1024,default=>1 };
                $needed=$size[0]*$size[1]*6+strlen($bytes)*2+1920*1920*4+16777216;
                if (memory_get_usage(true)+$needed>(float)$parts[1]*$factor) { throw new \RuntimeException('La imagen excede la memoria PHP disponible. Reduce su resolución o amplía memory_limit.'); }
            }
            [$rw,$rh] = array_map('intval', explode(':', $format));
            // Encuadre central real: no se etiqueta una imagen con un formato que no tiene.
            $image = imagecreatefromstring($bytes);
            if (!$image) { throw new \RuntimeException('Imagen inválida.'); }
            $scale = min($size[0] / $rw, $size[1] / $rh, 1920 / max($rw,$rh));
            $w = max($rw, (int) floor($scale) * $rw); $h = max($rh, (int) floor($scale) * $rh);
            $cropW = min($size[0], (int) floor($size[1] * $rw / $rh));
            $cropH = min($size[1], (int) floor($size[0] * $rh / $rw));
            $canvas = imagecreatetruecolor($w,$h);
            imagefill($canvas,0,0,imagecolorallocate($canvas,255,255,255));
            imagecopyresampled($canvas,$image,0,0,(int)(($size[0]-$cropW)/2),(int)(($size[1]-$cropH)/2),$w,$h,$cropW,$cropH);
            ob_start(); imagejpeg($canvas,null,92); $bytes = (string) ob_get_clean();
            imagedestroy($image); imagedestroy($canvas); $extension = 'jpg';
        }
        $name = bin2hex(random_bytes(20)) . '.' . $extension;
        $path = self::directory($businessId) . '/' . $name;
        if (file_put_contents($path,$bytes,LOCK_EX) !== strlen($bytes)) { throw new \RuntimeException('No se pudo guardar el archivo.'); }
        chmod($path,0640);
        return 'storage/media/' . $businessId . '/' . $name;
    }
    public static function download(string $url, bool $video = false): string {
        // HttpClient valida HTTPS, DNS/IP pública y TLS; no redirige ni envía credenciales al CDN.
        $result = (new HttpClient())->request($url,'GET',[],null,$video ? 52428800 : 20971520);
        if ($result['status'] !== 200) { throw new \RuntimeException('Descarga no confirmada, HTTP ' . $result['status'] . '.'); }
        return $result['body'];
    }
}
