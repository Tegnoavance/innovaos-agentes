<?php
declare(strict_types=1);
namespace App\Services;

final class SeoArticle {
    public const FIELDS = ['focus_keyword','secondary_keywords','seo_title','meta_description','slug','h1_title','html_content','internal_links_json','image_prompts_json'];
    public static function prepare(array $input, string $siteUrl): array {
        $article = [];
        foreach (['focus_keyword'=>190,'seo_title'=>300,'meta_description'=>500,'slug'=>200,'h1_title'=>300,'html_content'=>100000] as $field=>$max) {
            $value = $input[$field] ?? null;
            if (!is_string($value) || !preg_match('//u',$value) || strlen($value)>$max || trim($value)==='') { throw new \InvalidArgumentException('Campo SEO inválido o demasiado largo: ' . $field); }
            $article[$field] = $field === 'html_content' ? SeoHtml::clean($value) : trim(strip_tags($value));
        }
        if (trim(strip_tags($article['html_content'])) === '' || $article['focus_keyword'] === '') { throw new \InvalidArgumentException('El artículo y la keyword deben contener texto.'); }
        $article['slug'] = SeoHtml::slug($article['slug']);
        if ($article['slug'] === '' || strlen($article['slug'])>200) { throw new \InvalidArgumentException('Slug inválido.'); }
        foreach (['secondary_keywords','image_prompts_json'] as $field) {
            $value = $input[$field] ?? [];
            if (is_string($value)) { $value = json_decode($value,true,16,JSON_THROW_ON_ERROR); }
            if (!is_array($value) || !array_is_list($value) || count($value)>20) { throw new \InvalidArgumentException('Usa una lista JSON de hasta 20 textos: ' . $field); }
            foreach ($value as $text) { if (!is_string($text) || strlen($text)>2000 || !preg_match('//u',$text)) { throw new \InvalidArgumentException('Lista SEO inválida.'); } }
            $article[$field] = json_encode($value,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $validation = (new RankMathValidator())->validate($article,$siteUrl);
        $article['internal_links_json'] = json_encode($validation['internal_links'],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $article['rankmath_score'] = $validation['score'];
        $article['rankmath_checklist_json'] = json_encode($validation['checklist'],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return $article;
    }
}
