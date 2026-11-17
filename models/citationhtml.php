<?php

declare(strict_types=1);

namespace models;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

final class citationhtml
{
    private const FORMATTING = ['b', 'br', 'em', 'i', 'mark', 'p', 's', 'small', 'strong', 'sub', 'sup', 'u'];
    private const DISCARD = ['head', 'script', 'style', 'svg', 'math', 'iframe', 'object', 'embed', 'template', 'noscript'];

    public static function format(?string $content): string
    {
        if ($content === null || $content === '') {
            return '';
        }
        $document = new DOMDocument();
        if (!@$document->loadHTML('<!doctype html><meta charset="UTF-8"><body>' . $content,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return security::escape($content);
        }
        return self::children($document);
    }

    private static function children(DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $html .= security::escape($child->data);
            } elseif ($child instanceof DOMElement && !in_array($child->tagName, self::DISCARD, true)) {
                $tag = $child->tagName;
                $content = self::children($child);
                $html .= match (true) {
                    $tag === 'br' => '<br>',
                    in_array($tag, self::FORMATTING, true) => "<$tag>$content</$tag>",
                    default => $content,
                };
            }
        }
        return $html;
    }
}
