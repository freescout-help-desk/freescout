<?php

namespace Tests\Unit;

use Tests\TestCase;
use Webklex\PHPIMAP\Header;

/**
 * Header::convertEncoding() needs the Helper and MailHelper aliases,
 * so the application has to be booted.
 */
class WebklexConvertEncodingTest extends TestCase
{
    public function testConvertEncoding()
    {
        $header = new Header('');

        // String, charset, expected result.
        $cases = [
            ["\xCF\xF0\xE8\xE2\xE5\xF2", 'windows-1251', 'Привет'],
            ["\xF9\xEC\xE5\xED", 'hebrew', 'שלום'],
            ['Привет', 'UTF-8', 'Привет'],
            ['John', 'us-ascii', 'John'],
            // iconv does not know iso-2022-jp-ms, mbstring does.
            ["\x1B\$B%F%9%H\x1B(B", 'iso-2022-jp', 'テスト'],
        ];

        foreach ($cases as [$str, $from, $expected]) {
            $this->assertSame($expected, $header->convertEncoding($str, $from), $from);
        }
    }

    /**
     * Bytes which do not exist in the charset used to cause an endless recursion.
     */
    public function testConvertEncodingSkipsUndefinedBytes()
    {
        $header = new Header('');

        // Charset => byte which is not defined in it.
        $cases = [
            'iso-8859-3'  => "\xA5",
            'iso-8859-6'  => "\xA1",
            'iso-8859-7'  => "\xD2",
            'iso-8859-8'  => "\xA1",
            'iso-8859-11' => "\xDB",
            'iso88598'    => "\xA1",
        ];

        foreach ($cases as $from => $byte) {
            $this->assertSame('ab', $header->convertEncoding('a'.$byte.'b', $from), $from);
        }

        // ISO-8859-12 does not exist: the string is returned as is.
        $this->assertSame('John', $header->convertEncoding('John', 'iso885912'));
    }
}
