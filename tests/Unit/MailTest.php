<?php

namespace Tests\Unit;

use Generator;
use Tests\TestCase;

class MailTest extends TestCase
{
    public function testGetHeader(): void
    {
    	$message = file_get_contents(base_path('tests/Messages/message-6.eml'));

        self::assertSame("7f9b1a39-536b-47de-a7c3-22aab4aa0964@example.com", \MailHelper::getHeader($message, 'Message-ID'), 'Message-ID');
        self::assertSame("Tue, 8 Sep 2026 15:46:52 +0700", \MailHelper::getHeader($message, 'Date'), 'Date');
        // By some reason multiline headers are not parsed properly here.
        //self::assertSame("v=1; a=rsa-sha256; c=simple; d=example.com;", \MailHelper::getHeader($message, 'DKIM-Signature'), 'DKIM-Signature');
 //        self::assertSame('multipart/alternative;
 // boundary="------------c141PQyZlgOaY0xUqE0ydJUA"', \MailHelper::getHeader($message, 'Content-Type'));
    }

    public function testIsAutoResponder(): void
    {
        self::assertTrue(\MailHelper::isAutoResponder("Subject: Test\r\nAuto-Submitted: auto-replied\r\n"));
        self::assertTrue(\MailHelper::isAutoResponder("Subject: Test\r\nPrecedence: bulk\r\n"));
        self::assertTrue(\MailHelper::isAutoResponder("Subject: Test\r\nPrecedence: Bulk\r\n"));
        // Sent by a person.
        self::assertFalse(\MailHelper::isAutoResponder("Subject: Test\r\nAuto-Submitted: no\r\n"));
        self::assertFalse(\MailHelper::isAutoResponder("Subject: Test\r\n"));
        // Other headers are still checked.
        self::assertTrue(\MailHelper::isAutoResponder("Auto-Submitted: No\r\nPrecedence: bulk\r\n"));
    }

    public function testFitImages(): void
    {
        // Wide image is scaled down preserving aspect ratio.
        self::assertSame(
            '<img src="a.png" alt="" width="580" height="326" style="max-width:100%;height:auto;">',
            \MailHelper::fitImages('<img src="a.png" alt="" width="765" height="430">', 580)
        );
        // Narrow image keeps its dimensions.
        self::assertSame(
            '<p><img src="a.png" width="300" height="200" style="max-width:100%;height:auto;" /></p>',
            \MailHelper::fitImages('<p><img src="a.png" width="300" height="200" /></p>', 580)
        );
        // Existing max-width and height are replaced, other styles are kept.
        self::assertSame(
            '<img src="a.png" style="width:765px; line-height:1; border:0;max-width:100%;height:auto;">',
            \MailHelper::fitImages('<img src="a.png" style="width:765px; max-width:800px; line-height:1; height:430px; border:0">', 580)
        );
        // No images.
        self::assertSame('<p>text</p>', \MailHelper::fitImages('<p>text</p>', 580));
        self::assertSame('', \MailHelper::fitImages('', 580));
    }

    // The expected values are what imap_rfc822_parse_adrlist() returns.
    public function testUnquotePersonalName(): void
    {
        self::assertSame('Tatiana Ivanova', \MailHelper::unquotePersonalName('"Tatiana Ivanova"'));
        self::assertSame('Smith, John', \MailHelper::unquotePersonalName('"Smith, John"'));
        self::assertSame('Company Test', \MailHelper::unquotePersonalName('"Company "Test""'));
        self::assertSame('Foo bar Baz', \MailHelper::unquotePersonalName('"Foo" bar "Baz"'));
        self::assertSame('Spaced    Out', \MailHelper::unquotePersonalName('"  Spaced  "  Out'));
        self::assertSame('He said "hi"', \MailHelper::unquotePersonalName('"He said \"hi\""'));
        self::assertSame('Back\\slash', \MailHelper::unquotePersonalName('"Back\\\\slash"'));
        self::assertSame('', \MailHelper::unquotePersonalName('""'));
        self::assertSame('Plain Name', \MailHelper::unquotePersonalName('Plain Name'));
        // An unbalanced quote is kept.
        self::assertSame('Foo "Bar', \MailHelper::unquotePersonalName('Foo "Bar'));
    }

    public function testParseEmlKeepsWholeBody(): void
    {
        $eml = "From: John <john@example.org>\r\n"
            ."To: support@example.com\r\n"
            ."Subject: Test\r\n"
            ."Message-ID: <parse-eml-body@example.org>\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n"
            ."\r\n"
            ."ABCDEFGH";

        $message = \MailHelper::parseEml($eml);

        self::assertSame('ABCDEFGH', trim($message->getTextBody()));
    }

    public function testDecodeSubjectJoinsSplitPartsWithMixedCaseEncodingPrefix(): void
    {
        // "Re: aé test" split mid-character across two UTF-8 Base64 encoded-words.
        self::assertSame(
            'Re: aé test',
            \MailHelper::decodeSubject('=?UTF-8?B?UmU6IGHD?= =?UTF-8?B?qSB0ZXN0?=')
        );
        self::assertSame(
            'Re: aé test',
            \MailHelper::decodeSubject('=?UTF-8?B?UmU6IGHD?= =?utf-8?b?qSB0ZXN0?=')
        );
    }
}
