<?php
declare(strict_types=1);
namespace App\Services;

final class SeoHtml {
    public static function document(string $html): \DOMDocument {
        $doc = new \DOMDocument(); $previous = libxml_use_internal_errors(true);
        try { $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        return $doc;
    }
    public static function clean(string $html): string {
        $walk = static function (\DOMNode $node) use (&$walk): string {
            if ($node instanceof \DOMText) { return htmlspecialchars($node->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
            if (!$node instanceof \DOMElement || in_array(strtolower($node->nodeName), ['script','style','iframe','object','svg','math','template'], true)) { return ''; }
            $text = ''; foreach ($node->childNodes as $child) { $text .= $walk($child); }
            $tag = strtolower($node->nodeName);
            if ($tag === 'a' && NewsHtml::safeUrl($node->getAttribute('href'))) { return '<a href="' . htmlspecialchars($node->getAttribute('href'), ENT_QUOTES, 'UTF-8') . '">' . $text . '</a>'; }
            return in_array($tag, ['p','h2','h3','ul','ol','li','strong','em','blockquote','br'], true) ? '<' . $tag . '>' . $text . ($tag === 'br' ? '' : '</' . $tag . '>') : $text;
        };
        return $walk(self::document($html)->documentElement);
    }
    public static function slug(string $value): string {
        $value = strtr($value, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ü'=>'u','Ñ'=>'n']);
        return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($value)) ?? '', '-');
    }
}
