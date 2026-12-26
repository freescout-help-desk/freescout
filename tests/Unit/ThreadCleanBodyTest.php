<?php

namespace Tests\Unit;

use App\Thread;
use Tests\TestCase;

class ThreadCleanBodyTest extends TestCase
{
    /**
     * An MSO comment whose closing part is HTML-encoded ends at its own "-->"
     * and does not remove the content up to the next MSO comment.
     * https://github.com/freescout-help-desk/freescout/issues/5927
     */
    public function testEncodedMsoCommentDoesNotRemoveFollowingContent()
    {
        $body = '<p>BEGIN</p><!--[if mso]>&lt;table>&lt;![endif]--><p>MIDDLE</p><!--[if mso]></table><![endif]--><p>END</p>';

        $clean = (new Thread)->getCleanBody($body);

        $this->assertStringContainsString('BEGIN', $clean);
        $this->assertStringContainsString('MIDDLE', $clean);
        $this->assertStringContainsString('END', $clean);
        $this->assertStringNotContainsString('table', $clean);
    }

    /**
     * Ordinary MSO blocks are still removed completely.
     */
    public function testMsoBlocksAreRemoved()
    {
        $body = "<p>BEGIN</p>\n<!--[if mso]>\n<table><tr><td>MSO ONLY<![endif]-->\n<p>MIDDLE</p>\n<!--[IF MSO]></td></tr></table><![endif]-->\n<p>END</p>";

        $clean = (new Thread)->getCleanBody($body);

        $this->assertStringContainsString('BEGIN', $clean);
        $this->assertStringContainsString('MIDDLE', $clean);
        $this->assertStringContainsString('END', $clean);
        $this->assertStringNotContainsString('MSO ONLY', $clean);
        $this->assertStringNotContainsString('<table', $clean);
    }

    /**
     * Content meant for non-Outlook clients is kept.
     */
    public function testNotMsoContentIsKept()
    {
        $body = '<p>BEGIN</p><!--[if !mso]><!--><p><a href="https://example.org/">LINK</a></p><!--<![endif]--><p>END</p>';

        $clean = (new Thread)->getCleanBody($body);

        $this->assertStringContainsString('href="https://example.org/"', $clean);
        $this->assertStringContainsString('LINK', $clean);
        $this->assertStringNotContainsString('endif', $clean);
    }

    /**
     * Outlook "downlevel-revealed" conditional comments are removed,
     * both raw and HTML-encoded, preserving the data inside.
     */
    public function testDownlevelRevealedCommentsAreRemoved()
    {
        $body = '<p><![if !vml]>FIRST<![endif]></p><p>&lt;![if !vml]&gt;SECOND&lt;![endif]&gt;</p>';

        $clean = (new Thread)->getCleanBody($body);

        $this->assertStringContainsString('FIRST', $clean);
        $this->assertStringContainsString('SECOND', $clean);
        $this->assertStringNotContainsString('if !vml', $clean);
        $this->assertStringNotContainsString('endif', $clean);
    }

    /**
     * Classes which hide elements are cut out.
     * https://github.com/freescout-helpdesk/freescout/issues/2560
     */
    public function testHidingClassesAreRemoved()
    {
        $body = '<div class="collapse">FIRST</div><div class="hidden">SECOND</div>';

        $clean = (new Thread)->getCleanBody($body);

        $this->assertStringContainsString('FIRST', $clean);
        $this->assertStringContainsString('SECOND', $clean);
        $this->assertStringNotContainsString('collapse', $clean);
        $this->assertStringNotContainsString('hidden', $clean);
    }

    /**
     * Zero font-size is cut out of inline styles, as the font-size set
     * in the <style> block is not kept. Elements having a height keep it.
     * https://github.com/freescout-help-desk/freescout/issues/5928
     */
    public function testZeroFontSizeIsRemoved()
    {
        $body = '<style>.text { font-size: 16px !important; }</style>'
            .'<table><tr><td class="text" style="font-size:0px;color:#333">FIRST</td></tr>'
            .'<tr><td style="font-family:\'Arial\', sans-serif; FONT-SIZE: 0 !important"><div class="text">SECOND</div></td></tr>'
            .'<tr><td height="10" style="font-size:0;line-height:0;">&nbsp;</td></tr>'
            .'<tr><td style="height:1px;font-size:0px;background-color:#cccccc;">&nbsp;</td></tr></table>'
            .'<p style=\'font-size:0pt;color:red\'>THIRD</p><p style="font-size:0.8em">FOURTH</p>';

        $clean = (new Thread)->getCleanBody($body);

        $this->assertStringContainsString('<td style="color:#333;">FIRST</td>', $clean);
        $this->assertStringContainsString('<td style="font-family:Arial, sans-serif;"><div>SECOND</div></td>', $clean);
        $this->assertStringContainsString('<td style="font-size:0;line-height:0;">', $clean);
        $this->assertStringContainsString('<td style="height:1px;font-size:0px;background-color:#cccccc;">', $clean);
        $this->assertStringContainsString('<p style="color:#FF0000;">THIRD</p>', $clean);
        $this->assertStringContainsString('<p style="font-size:0.8em;">FOURTH</p>', $clean);
    }

    /**
     * Unsafe HTML is removed by the purifier.
     */
    public function testUnsafeHtmlIsRemoved()
    {
        $body = '<p onclick="alert(1)">TEXT</p><script>alert(2)</script><a href="javascript:alert(3)">LINK</a>';

        $clean = (new Thread)->getCleanBody($body);

        $this->assertStringContainsString('TEXT', $clean);
        $this->assertStringContainsString('LINK', $clean);
        $this->assertStringNotContainsString('alert', $clean);
    }

    /**
     * Plain text bodies are converted into paragraphs.
     * The body of the thread is used when nothing is passed.
     * https://github.com/freescout-help-desk/freescout/issues/5850
     */
    public function testPlainTextThreadBodyIsConvertedToHtml()
    {
        $thread = new Thread;
        $thread->body = "FIRST\nSECOND\n\nTHIRD";

        $clean = $thread->getCleanBody();

        $this->assertMatchesRegularExpression('/<p>FIRST<br ?\/?>\s*SECOND<\/p>/', $clean);
        $this->assertStringContainsString('<p>THIRD</p>', $clean);
    }
}
