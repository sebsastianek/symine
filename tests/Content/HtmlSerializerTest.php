<?php

declare(strict_types=1);

namespace App\Tests\Content;

use App\Service\Text\HtmlSerializer;
use PHPUnit\Framework\TestCase;

/** HtmlSerializer: Dom\Element::$innerHTML, but "<" and ">" of attribute values escaped */
final class HtmlSerializerTest extends TestCase
{
    private static function body(string $html): \Dom\HTMLElement
    {
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body>'.$html.'</body></html>', \LIBXML_NOERROR, 'UTF-8');
        self::assertNotNull($doc->body);

        return $doc->body;
    }

    public function testSameOutputAsInnerHtml(): void
    {
        foreach ([
            '<p class="a" title="x &amp; &quot;y&quot; \'z\' &#160;">a &lt; b &gt; c &amp; d &#160; "q" \'s\'</p>',
            "<pre>\nfirst line\n\nthird</pre><pre>\n\ntwo</pre>",
            '<br><hr><img src="a.png" alt=""><input type="checkbox" checked disabled><wbr>',
            '<table><tbody><tr><td colspan="2">x</td></tr></tbody></table><ul><li>a<ul><li>b</li></ul></li></ul>',
            '<svg class="s18 icon-svg" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons.svg#icon--copy" xlink:href="#a"></use></svg>',
            '<math><mi>x</mi></math><p xml:lang="en" data-X="1">u</p>',
            '<style>a > b { color: red }</style><div><!-- comment --> text</div>',
        ] as $html) {
            $body = self::body($html);
            self::assertSame($body->innerHTML, HtmlSerializer::innerHtml($body), $html);
        }
    }

    public function testLessThanAndGreaterThanAreEscapedInAttributes(): void
    {
        $body = self::body('<a href="https://example.com/?a=<b>" title="> [[#a|<img src=x onerror=alert(1)//]]">x &lt;y&gt;</a>');

        self::assertSame('<a href="https://example.com/?a=&lt;b&gt;" title="&gt; [[#a|&lt;img src=x onerror=alert(1)//]]">x &lt;y&gt;</a>', HtmlSerializer::innerHtml($body));
    }
}
