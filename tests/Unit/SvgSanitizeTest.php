<?php

namespace Tests\Unit;

use Tests\TestCase;

class SvgSanitizeTest extends TestCase
{
    public function testScriptIsRemoved()
    {
        $result = \Helper::sanitizeSvgContent($this->svg('<script>alert(1)</script><rect width="10"/>'));

        $this->assertStringContainsString('<rect', $result);
        $this->assertStringNotContainsString('script', $result);
    }

    public function testLongCommentIsRemoved()
    {
        $comment = '<!--'.str_repeat('a', 10240).'-->';

        $result = \Helper::sanitizeSvgContent($this->svg($comment.'<rect width="10"/>'));

        $this->assertStringContainsString('<rect', $result);
        $this->assertStringNotContainsString('<!--', $result);
    }

    /**
     * @dataProvider invalidSvgProvider
     */
    public function testInvalidSvgBecomesEmpty($content)
    {
        $libxml_previous = libxml_use_internal_errors(false);

        try {
            $this->assertSame('', \Helper::sanitizeSvgContent($content));
            // The libxml setting is restored after a failure.
            $this->assertFalse(libxml_use_internal_errors());
        } finally {
            libxml_use_internal_errors($libxml_previous);
        }
    }

    public static function invalidSvgProvider()
    {
        return [
            'only PHP tag' => ['<?php echo 1; ?>'],
            'no svg root'  => ['<html><body>test</body></html>'],
        ];
    }

    private function svg($body)
    {
        return '<svg xmlns="http://www.w3.org/2000/svg">'.$body.'</svg>';
    }
}
