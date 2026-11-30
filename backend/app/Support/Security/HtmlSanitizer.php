<?php

namespace App\Support\Security;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Allow-list HTML cleaner for text that admins and white-label partners
 * type into the website (policy pages, banners). Anything not on the list
 * below is removed, so script tags, event handlers (onload=, onerror=...),
 * javascript:/data: links, <svg>, <form>, <meta>, <base> and style tricks
 * can never reach a visitor's browser. Replaces a pattern-based filter that
 * missed cases like <svg/onload=...>.
 */
class HtmlSanitizer
{
    /** Tags kept (with their text); everything else is unwrapped or dropped. */
    protected const TAGS = [
        'p', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'sub', 'sup',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'blockquote', 'pre', 'code', 'span', 'div', 'section', 'article',
        'a', 'img', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'figure', 'figcaption',
    ];

    /** Tags removed together with everything inside them. */
    protected const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'textarea',
        'select', 'option', 'meta', 'link', 'base', 'frame', 'frameset', 'applet', 'template', 'noscript', 'title', 'head', 'video', 'audio', 'source'];

    protected const ATTRS = [
        '*' => ['class', 'title', 'id', 'align', 'dir', 'lang'],
        'a' => ['href', 'target', 'rel', 'name'],
        'img' => ['src', 'alt', 'width', 'height', 'loading'],
        'td' => ['colspan', 'rowspan'],
        'th' => ['colspan', 'rowspan', 'scope'],
        'ol' => ['start', 'type'],
    ];

    public static function clean(?string $html): string
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body><div id="__root">'.$html.'</div></body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('__root');
        if (! $root) {
            return htmlspecialchars($html, ENT_QUOTES, 'UTF-8');
        }
        self::walk($root);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }

    protected static function walk(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $node->removeChild($child);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP, true)) {
                $node->removeChild($child);

                continue;
            }
            self::walk($child);
            if (! in_array($tag, self::TAGS, true)) {
                // Unknown tag: keep its (already cleaned) content, drop the tag.
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }
            self::cleanAttributes($child, $tag);
        }
    }

    protected static function cleanAttributes(DOMElement $el, string $tag): void
    {
        $allowed = array_merge(self::ATTRS['*'], self::ATTRS[$tag] ?? []);
        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->name);
            if (! in_array($name, $allowed, true)) {
                $el->removeAttribute($attr->name);

                continue;
            }
            if (in_array($name, ['href', 'src'], true) && ! self::safeUrl($attr->value, $name === 'src')) {
                $el->removeAttribute($attr->name);
            }
        }
        if ($tag === 'a' && strtolower($el->getAttribute('target')) === '_blank') {
            $el->setAttribute('rel', 'noopener noreferrer');
        }
    }

    public static function safeUrl(string $url, bool $image = false): bool
    {
        // Strip control characters and whitespace browsers ignore inside schemes.
        $u = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($u === '' || str_starts_with($u, '#') || str_starts_with($u, '/') && ! str_starts_with($u, '//')) {
            return true;
        }
        if (! preg_match('/^([a-z][a-z0-9+.-]*):/', $u, $m)) {
            return true; // relative link like "terms.html"
        }

        return in_array($m[1], $image ? ['https', 'http'] : ['https', 'http', 'mailto', 'tel'], true);
    }
}
