<?php
declare(strict_types=1);
namespace Squidly\Reader;

final class Content {
    /** Return plain text; do not forward active HTML or script content to a model or widget. */
    public static function text(string $html,int $limit): string {
        $html=preg_replace('~<(script|style|template)\b[^>]*>.*?</\1\s*>~is','',$html)??'';
        $html=preg_replace('~</?(?:p|div|br|li|h[1-6])\b[^>]*>~i',"\n",$html)??'';
        $text=html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
        $text=preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u','',$text)??'';
        return mb_substr(trim($text),0,$limit,'UTF-8');
    }
    /** Resource links only, not credentials, hidden feed subscription URLs or arbitrary URI schemes. */
    public static function link(string $url): ?string {
        if (!filter_var($url,FILTER_VALIDATE_URL) || !in_array(parse_url($url,PHP_URL_SCHEME),['https','http'],true)
           || parse_url($url,PHP_URL_USER)!==null || parse_url($url,PHP_URL_PASS)!==null
           || preg_match('/[\x00-\x20\x7f]/',$url)) return null;
        $query=parse_url($url,PHP_URL_QUERY);
        if (is_string($query) && preg_match('/(?:^|&)(?:[^=&]*(?:token|key|password|auth|secret|signature|credential|session)[^=&]*)=/i',rawurldecode($query))) return null;
        return $url;
    }
}
