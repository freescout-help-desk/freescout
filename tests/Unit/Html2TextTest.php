<?php

namespace Tests\Unit;

use Html2Text\Html2Text;
use PHPUnit\Framework\TestCase;

class Html2TextTest extends TestCase
{
    public function testPreAndBlockquote()
    {
        $html = 'Привіт<blockquote type="cite">one<blockquote>two</blockquote></blockquote>'
            .'<pre>a  b</pre><blockquote>three</blockquote><pre>c<br>d</pre>end';

        $text = $this->toText($html);

        foreach (['Привіт', '> one', '>>  two', 'a  b', '> three', "c\nd", 'end'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
    }

    public function testBlockquoteDepthIsLimited()
    {
        $html = str_repeat('<blockquote>', 5000).'text'.str_repeat('</blockquote>', 5000);

        $text = $this->toText($html);

        $this->assertMatchesRegularExpression('/^>{'.Html2Text::MAX_BLOCKQUOTE_DEPTH.'} +text$/', trim($text));
    }

    public function testLargeContentIsConvertedInSimplifiedWay()
    {
        $html = '<p>first &amp; <b>bold</b></p><div>second<br>third</div>'
            .str_repeat('<b>', (int)(Html2Text::MAX_HTML_SIZE / 3));

        $this->assertSame("first & bold\nsecond\nthird", $this->toText($html));
    }

    private function toText(string $html): string
    {
        $text = (new Html2Text($html, ['width' => 0]))->getText();

        // Spaces in quotes and PRE elements are non-breaking.
        return str_replace("\xC2\xA0", ' ', $text);
    }
}
