<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
final class KnowledgeService {
    public function save(int $businessId, string $title, string $type, string $text, ?string $url = null): void {
        $text = trim($text);
        if ($text === '' || strlen($text) > 2000000 || !preg_match('//u', $text)) { throw new \RuntimeException('Se requiere texto UTF-8 legible de hasta 2 MB.'); }
        Database::query('INSERT INTO business_knowledge (business_id, title, source_type, source_url, content) VALUES (?, ?, ?, ?, ?)', [$businessId, substr($title, 0, 190), $type, $url, $text]);
    }
    public function fromUrl(int $businessId, string $url): void {
        $response = (new HttpClient())->request($url);
        if ($response['status'] !== 200) { throw new \RuntimeException('La página respondió HTTP ' . $response['status'] . '. Usa su URL final HTTPS.'); }
        $dom = new \DOMDocument(); $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="UTF-8">' . $response['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($dom);
            foreach ($xpath->query('//script|//style|//nav|//footer|//noscript') as $node) { $node->parentNode?->removeChild($node); }
            $text = preg_replace('/\s+/u', ' ', $dom->textContent) ?? '';
            $this->save($businessId, $url, 'url', $text, $url);
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }
    public function fromPdf(int $businessId, string $filename, string $title): void {
        // Extracción nativa limitada a PDFs textuales sencillos (Tj/TJ + FlateDecode).
        // No OCR ni interpretación de mapas de fuentes: se falla explícitamente si los necesita.
        if (!preg_match('/^[a-f0-9]{32}\.pdf$/D', $filename)) { throw new \RuntimeException('Archivo inválido.'); }
        $path = BASE_PATH . '/storage/media/' . $filename;
        try {
            $pdf = file_get_contents($path);
            if ($pdf === false || !str_starts_with($pdf, '%PDF-') || str_contains($pdf, '/Encrypt')) { throw new \RuntimeException('PDF inválido o protegido.'); }
            if (str_contains($pdf, '/ToUnicode')) { throw new \RuntimeException('Este PDF usa un mapa de fuentes no compatible. Exporta a TXT y vuelve a subirlo.'); }
            preg_match_all('/<<(.*?)>>\s*stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams, PREG_SET_ORDER); $text = '';
            foreach ($streams as $stream) {
                $data = $stream[2];
                if (str_contains($stream[1], '/FlateDecode')) { $data = @gzuncompress($data, 2000000); if ($data === false) { continue; } }
                elseif (str_contains($stream[1], '/Filter')) { continue; }
                if (preg_match('/<(?:[0-9a-fA-F\s]+)>\s*Tj/', $data) || preg_match('/<[^>]+>[^\]]*\]\s*TJ/', $data)) { throw new \RuntimeException('PDF con texto codificado no compatible. Exporta a TXT.'); }
                preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)\s*Tj|\[((?:[^\]]|\\\\\])*)\]\s*TJ/s', $data, $operations, PREG_SET_ORDER);
                foreach ($operations as $operation) {
                    $pieces = [$operation[1]];
                    if (isset($operation[2]) && $operation[2] !== '') { preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $operation[2], $strings); $pieces = $strings[1]; }
                    foreach ($pieces as $piece) {
                        $piece = preg_replace_callback('/\\\\([0-7]{1,3}|[nrtbf()\\\\])/', static fn(array $m): string => ctype_digit($m[1]) ? chr(octdec($m[1])) : strtr($m[1], ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => '', 'f' => '']), $piece);
                        $text .= $piece;
                    }
                    $text .= "\n";
                    if (strlen($text) > 2000000) { throw new \RuntimeException('El texto del PDF supera 2 MB.'); }
                }
            }
            if (strlen(trim($text)) < 10) { throw new \RuntimeException('No se encontró texto extraíble. Los PDF escaneados requieren exportar el texto mediante OCR fuera de InnovaOS.'); }
            if (!preg_match('//u', $text)) { $text = iconv('Windows-1252', 'UTF-8', $text) ?: ''; }
            $this->save($businessId, $title, 'pdf', $text);
        } finally { if (is_file($path)) { unlink($path); } }
    }
}
