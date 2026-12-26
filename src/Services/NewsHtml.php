<?php
declare(strict_types=1);
namespace App\Services;
final class NewsHtml {
    /** Reconstruye etiquetas editoriales sin atributos ni elementos activos. */
    public static function clean(string $html): string {
        $doc = new \DOMDocument(); $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $walk = static function (\DOMNode $node) use (&$walk): string {
                if ($node instanceof \DOMText) { return htmlspecialchars($node->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
                if (!$node instanceof \DOMElement) { return ''; }
                $tag = strtolower($node->tagName);
                if (in_array($tag, ['script','style','iframe','object','svg','math','template'], true)) { return ''; }
                $text = ''; foreach ($node->childNodes as $child) { $text .= $walk($child); }
                return in_array($tag, ['p','h2','h3','ul','ol','li','strong','em','blockquote','br'], true) ? '<' . $tag . '>' . $text . ($tag === 'br' ? '' : '</' . $tag . '>') : $text;
            };
            return $walk($doc->documentElement);
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }
    public static function safeUrl(string $url): bool {
        $parts = parse_url($url);
        return strlen($url) <= 2000 && (bool) filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) && !isset($parts['user']) && !isset($parts['pass']);
    }
}
