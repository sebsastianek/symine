<?php

declare(strict_types=1);

namespace App\Tests\Content;

use App\Service\Settings;

/**
 * Markup in attribute values of formatted text. PHP's HTML5 serializer leaves "<" and ">" as they are in them, and
 * the passes that follow the sanitizer (wiki links, Redmine links, <pre> blocks, headings; TCPDF in PDF exports)
 * took the first ">" for the end of the tag: title="> [[#a|<img src=x onerror=...>]]" came out as a working
 * <img onerror>. Nokogiri escapes them (&lt; &gt;), so does HtmlSerializer.
 */
final class TextRenderingXssTest extends ContentWebTestCase
{
    private ?string $token = null;

    private function render(string $text, string $formatting): string
    {
        static::getContainer()->get(Settings::class)->set('text_formatting', $formatting);
        $this->token ??= $this->csrf();
        $this->client->request('POST', '/issues/preview?project_id=ecommerce', ['text' => $text, '_token' => $this->token]);
        self::assertSame(200, $this->httpStatus());

        return trim((string) $this->client->getResponse()->getContent());
    }

    /** What a browser makes of it: no event handler, no image the text did not ask for */
    private static function assertInert(string $html, string $text): void
    {
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body>'.$html.'</body></html>', \LIBXML_NOERROR, 'UTF-8');
        foreach ($doc->querySelectorAll('*') as $el) {
            foreach ($el->attributes as $attribute) {
                self::assertStringStartsNotWith('on', strtolower($attribute->name), $text."\n".$html);
            }
        }
        self::assertNull($doc->querySelector('img[src="x"]'), $text."\n".$html);
    }

    /** @param array<string, string> $cases text => expected HTML */
    private function assertRendered(string $formatting, array $cases): void
    {
        foreach ($cases as $text => $expected) {
            $html = $this->render((string) $text, $formatting);
            self::assertSame($expected, $html, "Formatting the following text failed:\n===\n$text\n===\n");
            self::assertInert($html, (string) $text);
        }
    }

    public function testCommonMarkAttributesCannotCarryMarkup(): void
    {
        $this->login('jsmith');
        $this->assertRendered('common_mark', [
            // wiki link pass: the "tag" ended at the ">" of the title, the link text was taken as HTML
            '[x](https://example.com/ "> [[#a|<img src=x onerror=alert(1)//]]")' => '<p><a href="https://example.com/" title="&gt; [[#a|&lt;img src=x onerror=alert(1)//]]" class="external">x</a></p>',
            '<a href="https://example.com" title="> [[#a|<img src=x onerror=alert(1)//]]">x</a>' => '<p><a href="https://example.com" title="&gt; [[#a|&lt;img src=x onerror=alert(1)//]]" class="external">x</a></p>',
            // Redmine link pass: the quotes of the issue link closed the attribute, the <img> after it was a tag
            '<span title="> #13 <img src=x onerror=alert(2)//">y</span>' => '<p><span title="&gt; #13 &lt;img src=x onerror=alert(2)//">y</span></p>',
            '![> [[#a|<img src=x onerror=alert(1)//]]](https://example.com/a.png "> #13 <img src=x onerror=alert(1)//")' => '<p><img src="https://example.com/a.png" alt="&gt; [[#a|&lt;img src=x onerror=alert(1)//]]" title="&gt; #13 &lt;img src=x onerror=alert(1)//"></p>',
            // headings and <pre> blocks are found in attributes no more
            '# <span title="></h1><img src=x onerror=alert(1)//">t</span>' => "<a name=\"t\"></a>\n<h1><span title=\"&gt;&lt;/h1&gt;&lt;img src=x onerror=alert(1)//\">t</span><a href=\"#t\" class=\"wiki-anchor\">&para;</a></h1>",
            '<span title="<pre>">[[#a|z]]</span>' => '<p><span title="&lt;pre&gt;"><a href="#a" class="wiki-page">z</a></span></p>',
            // TCPDF looks for <link type="text/css" href> anywhere in the HTML of a PDF export
            '<a title="<link" type="text/css" href="http://169.254.169.254/latest/meta-data/">x</a>' => '<p><a title="&lt;link" type="text/css" href="http://169.254.169.254/latest/meta-data/" class="external">x</a></p>',
        ]);
    }

    public function testTextileAttributesCannotCarryMarkup(): void
    {
        $this->login('jsmith');
        $this->assertRendered('textile', [
            '"x(t > #13 <i>)":https://example.com' => '<p><a href="https://example.com" title="t &gt; #13 &amp;lt;i&amp;gt;" class="external">x</a></p>',
            '!https://example.com/a.png(t > #13 <i>)!' => '<p><img alt="t &gt; #13 &amp;lt;i&amp;gt;" src="https://example.com/a.png" title="t &gt; #13 &amp;lt;i&amp;gt;"></p>',
            '<span title="> [[#a|<img src=x onerror=alert(1)//]]">y</span>' => '<p>&lt;span title="&gt; <a href="#a" class="wiki-page">&lt;img src=x onerror=alert(1)//</a>"&gt;y&lt;/span&gt;</p>',
            'p{color:red}(cls#id). para [[#a|z]]' => '<p class="wiki-class-cls" id="wiki-id-id" style="color:red;">para <a href="#a" class="wiki-page">z</a></p>',
        ]);
    }

    public function testWikiLinkTextNeverEndsInsideATag(): void
    {
        $this->login('jsmith');
        $this->assertRendered('common_mark', [
            // the link used to end in the title attribute, and the rest of the tag to be read as text of the page
            '[[#a|<span title="]] #13 onmouseover=alert(1) ">x</span>' => '<p>[[#a|<span title="]] #13 onmouseover=alert(1) ">x</span></p>',
            // whole tags are still part of the text of a link
            '[[#a|<strong>bold</strong> text]] and [[Wiki|<em>x</em>]]' => '<p><a href="#a" class="wiki-page"><strong>bold</strong> text</a> and <a href="/projects/ecommerce/wiki/Wiki" class="wiki-page"><em>x</em></a></p>',
        ]);
    }
}
