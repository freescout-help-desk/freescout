<?php

namespace Tests\Unit;

use App\Thread;
use Tests\TestCase;

class ThreadBodyLinksTest extends TestCase
{
    /**
     * Get attributes of the first link in HTML.
     */
    protected function getLinkAttributes($html)
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>');

        $links = $doc->getElementsByTagName('a');
        $this->assertSame(1, $links->length);

        $attrs = [];
        foreach ($links->item(0)->attributes as $attr) {
            $attrs[$attr->name] = $attr->value;
        }

        return $attrs;
    }

    /**
     * Text "href=" inside the title must not become an attribute of the link.
     */
    public function testHrefInsideTitleIsNotAnAttribute()
    {
        $body = '<p>Hi <a title="a href=https://attacker.example/login style=position:fixed;top:0;left:0;width:100vw;height:100vh;z-index:2147483647 id=own-marker data-own=" href="https://example.org/order">my order</a></p>';

        $attrs = (new Thread)->getBodyWithFormatedLinks($body);
        $attrs = $this->getLinkAttributes($attrs);

        $this->assertSame('https://example.org/order', $attrs['href']);
        $this->assertSame('_blank', $attrs['target']);
        $this->assertArrayNotHasKey('style', $attrs);
        $this->assertArrayNotHasKey('id', $attrs);
        $this->assertArrayNotHasKey('data-own', $attrs);
    }

    /**
     * An ordinary link gets target="_blank".
     */
    public function testOrdinaryLinkOpensInNewTab()
    {
        $attrs = $this->getLinkAttributes(
            (new Thread)->getBodyWithFormatedLinks('<p><a title="Our invoice" href="https://example.org/invoice">invoice</a></p>')
        );

        $this->assertSame('Our invoice', $attrs['title']);
        $this->assertSame('https://example.org/invoice', $attrs['href']);
        $this->assertSame('_blank', $attrs['target']);
    }

    /**
     * "www." is a part of the host name and must stay in the address.
     */
    public function testWwwAddressKeepsWww()
    {
        $urls = [
            'www.example.org/order?id=1' => 'http://www.example.org/order?id=1',
            // The scheme is not repeated, "www." stays.
            'https://www.example.org' => 'https://www.example.org',
            'http://example.org/www.html' => 'http://example.org/www.html',
        ];

        foreach ($urls as $text => $href) {
            $body = (new Thread)->getBodyWithFormatedLinks('<p>See '.$text.'.</p>');

            $this->assertSame($href, $this->getLinkAttributes($body)['href']);
            $this->assertStringContainsString('>'.$text.'</a>.', $body);
        }
    }

    /**
     * Schemes which can execute code are not turned into links.
     */
    public function testDangerousSchemesAreNotLinked()
    {
        $urls = [
            'javascript://%0Aalert(1)',
            'JavaScript://%0Aalert(1)',
            'javascript:/example',
            'vbscript://example.org',
            'data://text/html,test',
        ];

        foreach ($urls as $text) {
            $body = (new Thread)->getBodyWithFormatedLinks('<p>See '.$text.' now</p>');

            $this->assertStringNotContainsString('<a ', $body);
            $this->assertStringContainsString($text, $body);
        }
    }

    /**
     * Anchor links are left as is.
     */
    public function testAnchorLinkIsNotChanged()
    {
        $attrs = $this->getLinkAttributes(
            (new Thread)->getBodyWithFormatedLinks('<p><a href="#top">top</a></p>')
        );

        $this->assertSame('#top', $attrs['href']);
        $this->assertArrayNotHasKey('target', $attrs);
    }
}
