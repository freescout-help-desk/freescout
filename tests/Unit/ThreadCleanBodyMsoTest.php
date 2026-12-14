<?php

namespace Tests\Unit;

use App\Thread;
use Tests\TestCase;

class ThreadCleanBodyMsoTest extends TestCase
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
}
