<?php
declare(strict_types=1);
namespace App\Services;
final class TelegraphClient {
    public function publish(string $token, string $title, string $html, string $author): string {
        if (PHP_SAPI !== 'cli') { throw new \RuntimeException('Telegraph se procesa únicamente en la cola.'); }
        if ($token === '' || preg_match('/[\r\n]/', $token)) { throw new \RuntimeException('Falta el token de Telegraph.'); }
        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . NewsHtml::clean($html) . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $convert = static function (\DOMNode $node) use (&$convert): mixed {
            if ($node instanceof \DOMText) { return $node->nodeValue; }
            $children = []; foreach ($node->childNodes as $child) { $children[] = $convert($child); }
            return ['tag' => strtolower($node->nodeName), 'children' => $children];
        };
        $nodes = []; foreach ($doc->getElementsByTagName('body')->item(0)->childNodes as $child) { $nodes[] = $convert($child); }
        $content = json_encode($nodes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($content) > 60000) { throw new \RuntimeException('La nota excede el límite de Telegraph.'); }
        $response = (new HttpClient())->request('https://api.telegra.ph/createPage', 'POST', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['access_token' => $token, 'title' => $title, 'author_name' => $author, 'content' => $content, 'return_content' => 'false']));
        $data = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR); $url = $data['result']['url'] ?? '';
        if ($response['status'] !== 200 || empty($data['ok']) || !is_string($url) || !preg_match('~^https://telegra\.ph/[A-Za-z0-9_%-]+$~D', $url)) { throw new \RuntimeException('Telegraph no confirmó la publicación. Revisa antes de reintentar.'); }
        return $url;
    }
}
