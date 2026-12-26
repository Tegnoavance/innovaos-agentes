<?php
declare(strict_types=1);
namespace App\Services;

/** Heurística editorial local; no reproduce el algoritmo privado del plugin. */
final class RankMathValidator {
    public function validate(array $article, string $siteUrl): array {
        $doc = SeoHtml::document($article['html_content']);
        $normalize = static fn(string $s): string => trim(preg_replace('/\s+/u', ' ', mb_strtolower(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8')) ?? '');
        $keyword = $normalize($article['focus_keyword']);
        $contains = static fn(string $s): bool => $keyword !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($keyword, '/') . '(?![\p{L}\p{N}])/u', $normalize($s)) === 1;
        $text = $normalize(preg_replace('/<[^>]*>/', ' ', $article['html_content']) ?? '');
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $words); $count = count($words[0]);
        $mentions = $keyword === '' ? 0 : preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($keyword,'/') . '(?![\p{L}\p{N}])/u', $text);
        $density = $count ? round($mentions / $count * 100, 2) : 0;
        $heading = false; $faq = false;
        foreach (['h2','h3'] as $tag) { foreach ($doc->getElementsByTagName($tag) as $node) { $heading = $heading || $contains($node->textContent); $faq = $faq || (bool) preg_match('/preguntas\s+frecuentes|\bfaq\b/ui', $node->textContent); } }
        $internal = []; $external = 0; $host = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));
        foreach ($doc->getElementsByTagName('a') as $node) {
            $href = $node->getAttribute('href'); if (!NewsHtml::safeUrl($href)) { continue; }
            if ($host !== '' && strtolower((string) parse_url($href, PHP_URL_HOST)) === $host) { $internal[] = ['title' => $node->textContent, 'url' => $href]; } else { $external++; }
        }
        $titleLength = mb_strlen($article['seo_title'], 'UTF-8'); $metaLength = mb_strlen($article['meta_description'], 'UTF-8');
        $checks = [
            ['Keyword en H1', $contains($article['h1_title'])],
            ['Keyword en primer párrafo', $contains($doc->getElementsByTagName('p')->item(0)?->textContent ?? '')],
            ['Keyword en H2 o H3', $heading],
            ['Keyword en slug', str_contains('-' . $article['slug'] . '-', '-' . SeoHtml::slug($article['focus_keyword']) . '-')],
            ['Título SEO: 30–60 caracteres (' . $titleLength . ')', $titleLength >= 30 && $titleLength <= 60],
            ['Metadescripción: 120–160 caracteres (' . $metaLength . ')', $metaLength >= 120 && $metaLength <= 160],
            ['Al menos 600 palabras (' . $count . ')', $count >= 600],
            ['Densidad: 0,5–2,5 % (' . $density . ' %)', $density >= 0.5 && $density <= 2.5],
            ['Enlaces internos (' . count($internal) . ')', count($internal) > 0],
            ['Enlaces externos (' . $external . ')', $external > 0],
            ['Sección de preguntas frecuentes', $faq],
        ];
        $checklist = array_map(static fn(array $c): array => ['label' => $c[0], 'passed' => $c[1]], $checks);
        return ['score' => (int) round(count(array_filter($checklist, static fn(array $c): bool => $c['passed'])) / count($checklist) * 100), 'checklist' => $checklist, 'internal_links' => $internal];
    }
}
