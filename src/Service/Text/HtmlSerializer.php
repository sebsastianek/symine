<?php

declare(strict_types=1);

namespace App\Service\Text;

use Dom\Attr;
use Dom\Comment;
use Dom\DocumentType;
use Dom\Element;
use Dom\Node;
use Dom\ProcessingInstruction;
use Dom\Text;

/**
 * innerHTML of the sanitized document, with "<" and ">" escaped in attribute values (&lt; &gt;) as libxml2 /
 * Nokogiri write them for Redmine, and as the HTML standard serializes them since 2025.
 *
 * PHP's HTML5 serializer leaves them as they are. Everything after the sanitizer works on the HTML as a string and
 * takes the first ">" for the end of a tag (TextFormatter's link, macro and heading passes, TCPDF and
 * PdfImageResolver in PDF exports): from title="> [[#a|<img src=x onerror=...>]]" they would read and rewrite an
 * <img> that is no element at all, and write it out as one.
 *
 * Otherwise the output is the one of the HTML fragment serialization algorithm, i.e. of Dom\Element::$innerHTML.
 */
final class HtmlSerializer
{
    private const string HTML = 'http://www.w3.org/1999/xhtml';

    /** Elements that serialize as void: no content, no end tag */
    private const array VOID = [
        'area' => true, 'base' => true, 'basefont' => true, 'bgsound' => true, 'br' => true, 'col' => true, 'embed' => true,
        'frame' => true, 'hr' => true, 'img' => true, 'input' => true, 'keygen' => true, 'link' => true, 'meta' => true,
        'param' => true, 'source' => true, 'track' => true, 'wbr' => true,
    ];

    /** Elements whose text is written as it is */
    private const array RAW_TEXT = [
        'style' => true, 'script' => true, 'xmp' => true, 'iframe' => true, 'noembed' => true, 'noframes' => true, 'plaintext' => true,
    ];

    private const array TEXT_ESCAPES = ['&' => '&amp;', "\u{A0}" => '&nbsp;', '<' => '&lt;', '>' => '&gt;'];
    private const array ATTRIBUTE_ESCAPES = ['&' => '&amp;', "\u{A0}" => '&nbsp;', '"' => '&quot;', '<' => '&lt;', '>' => '&gt;'];

    public static function innerHtml(Node $node): string
    {
        $html = '';
        for ($child = $node->firstChild; null !== $child; $child = $child->nextSibling) {
            $html .= self::node($child, $node);
        }

        return $html;
    }

    private static function node(Node $node, Node $parent): string
    {
        if ($node instanceof Element) {
            return self::element($node);
        }
        if ($node instanceof Text) {
            return $parent instanceof Element && self::HTML === $parent->namespaceURI && isset(self::RAW_TEXT[$parent->localName])
                ? $node->data
                : strtr($node->data, self::TEXT_ESCAPES);
        }
        if ($node instanceof Comment) {
            return '<!--'.$node->data.'-->';
        }
        if ($node instanceof ProcessingInstruction) {
            return '<?'.$node->target.' '.$node->data.'>';
        }
        if ($node instanceof DocumentType) {
            return '<!DOCTYPE '.$node->name.'>';
        }

        return '';
    }

    private static function element(Element $el): string
    {
        $namespace = $el->namespaceURI;
        $name = \in_array($namespace, [self::HTML, 'http://www.w3.org/2000/svg', 'http://www.w3.org/1998/Math/MathML'], true)
            ? $el->localName
            : $el->tagName;
        $html = '<'.$name;
        foreach ($el->attributes as $attr) {
            $html .= ' '.self::attributeName($attr).'="'.strtr($attr->value, self::ATTRIBUTE_ESCAPES).'"';
        }
        $html .= '>';
        if (self::HTML === $namespace && isset(self::VOID[$el->localName])) {
            return $html;
        }

        return $html.self::innerHtml($el).'</'.$name.'>';
    }

    private static function attributeName(Attr $attr): string
    {
        return match ($attr->namespaceURI) {
            null => $attr->localName,
            'http://www.w3.org/XML/1998/namespace' => 'xml:'.$attr->localName,
            'http://www.w3.org/2000/xmlns/' => 'xmlns' === $attr->localName ? 'xmlns' : 'xmlns:'.$attr->localName,
            'http://www.w3.org/1999/xlink' => 'xlink:'.$attr->localName,
            default => $attr->name,
        };
    }
}
