<?php
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Fixtures\FixtureWebklexMessage;
use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapBadRequestException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\InvalidMessageDateException;
use Webklex\PHPIMAP\Exceptions\MaskNotFoundException;
use Webklex\PHPIMAP\Exceptions\MessageContentFetchingException;
use Webklex\PHPIMAP\Exceptions\ResponseException;
use Webklex\PHPIMAP\Exceptions\RuntimeException;
use Webklex\PHPIMAP\Message;

class WebklexTest extends FixtureWebklexMessage {

    /**
     * @throws RuntimeException
     * @throws MessageContentFetchingException
     * @throws ResponseException
     * @throws ImapBadRequestException
     * @throws InvalidMessageDateException
     * @throws ConnectionFailedException
     * @throws \ReflectionException
     * @throws ImapServerErrorException
     * @throws AuthFailedException
     * @throws MaskNotFoundException
     */
    public function testMessage1() {
        $message = $this->getFixture("message-1.eml");

        self::assertSame("☆第132号　「ガーデン&エクステリア」専門店のためのＱ&Ａサロン　【月刊エクステリア・ワーク】", (string)$message->subject);
        self::assertSame("------------B832AF745285AEEC6D5AEE42", $message->header->getBoundary());

        $attachments = $message->getAttachments();

        self::assertSame(1, $attachments->count());

        $attachment = $attachments->first();
        self::assertSame("☆第132号　「ガーデン&エクステリア」専門店のためのＱ&Ａサロン　【月刊エクステリア・ワーク】", $attachment->filename);
        self::assertSame("☆第132号　「ガーデン&エクステリア」専門店のためのＱ&Ａサロン　【月刊エクステリア・ワーク】", $attachment->name);

        // https://github.com/freescout-help-desk/freescout/issues/4506
        $from = $message->getFrom();
        self::assertSame(1, count($from->get()));
        self::assertSame('Análisis EC Madrid', $from[0]->personal);
    }

    /**
     * @throws RuntimeException
     * @throws MessageContentFetchingException
     * @throws ResponseException
     * @throws ImapBadRequestException
     * @throws InvalidMessageDateException
     * @throws ConnectionFailedException
     * @throws \ReflectionException
     * @throws ImapServerErrorException
     * @throws AuthFailedException
     * @throws MaskNotFoundException
     */
    public function testMessage1B() {
        $message = $this->getFixture("message-1b.eml");

        self::assertSame("386 - 400021804 - 19., Heiligenstädter Straße 80 - 0819306 - Anfrage Vergabevorschlag", (string)$message->subject);

        $attachments = $message->getAttachments();

        self::assertSame(1, $attachments->count());

        $attachment = $attachments->first();
        //self::assertSame("2021_Mängelliste_0819306.xlsx", $attachment->description);
        self::assertSame("2021_Mängelliste_0819306.xlsx", $attachment->filename);
        //self::assertSame("2021_Mängelliste_0819306.xlsx", $attachment->name);
    }

    /**
     * @throws RuntimeException
     * @throws MessageContentFetchingException
     * @throws ResponseException
     * @throws ImapBadRequestException
     * @throws ConnectionFailedException
     * @throws InvalidMessageDateException
     * @throws ImapServerErrorException
     * @throws AuthFailedException
     * @throws \ReflectionException
     * @throws MaskNotFoundException
     */
    public function testMessage1Symbols() {
        $message = $this->getFixture("message-1symbols.eml");

        $attachments = $message->getAttachments();

        self::assertSame(1, $attachments->count());

        /** @var Attachment $attachment */
        $attachment = $attachments->first();
        // self::assertSame("Checkliste 10.,DAVIDGASSE 76-80;2;2.pdf", $attachment->description);
        // self::assertSame("Checkliste 10.,DAVIDGASSE 76-80;2;2.pdf", $attachment->name);
        self::assertSame("Checkliste 10.,DAVIDGASSE 76-80;2;2.pdf", $attachment->filename);
    }

    // https://github.com/Webklex/php-imap/commit/0a9b263eb4e29c2822cf7d68bec27a9af33ced2f
    public function testMessageParts() {
        $message = $this->getFixture("message-2.eml");

        self::assertSame("Test bad boundary", (string)$message->subject);
        self::assertSame("-", $message->header->getBoundary());

        $attachments = $message->getAttachments();
        self::assertSame(1, $attachments->count());

        
        $attachment = $attachments->first();
        //self::assertSame("file.pdf", $attachment->name);
        self::assertSame("file.pdf", $attachment->filename);
        self::assertStringStartsWith("%PDF-1.4", $attachment->content);
        self::assertStringEndsWith("%%EOF\n", $attachment->content);
        self::assertSame(14938, $attachment->size);
    }

    // https://github.com/freescout-help-desk/freescout/issues/4567
    public function testIssue4567() {
        $message = $this->getFixture("issue-4567.eml");

        self::assertSame("------3f0eb27c226a6efc44713e1b8f40befd34d8d3c9199e2ad04dab9839cbbd3524", $message->header->getBoundary());
    }

    /**
     * This test also makes sure that 
     * headers of multipart message are parsed properly
     * when there is a ";" at the end:
     * 
     * Content-Type: text/html; charset="UTF-8";
     */
    public function testRegularEmail() {
        $message = $this->getFixture("message-3.eml");

        self::assertSame("1", (string)$message->getSubject());
        self::assertSame("1\n", $message->getTextBody());
        self::assertSame('<div dir="ltr"><div>1</div></div>', $message->getHtmlBody());
    }

    // https://github.com/freescout-help-desk/freescout/issues/5292
    public function testNullBytesInBody() {
        $message = $this->getFixture("message-4-null-bytes.eml");

        self::assertStringEndsWith("</html>", $message->getHtmlBody());
    }

    // https://github.com/freescout-help-desk/freescout/issues/5356
    public function testIso2022JpCharset() {
        $message = $this->getFixture("message-5-iso-2022-jp.eml");

        self::assertStringEndsWith("※ アマゾン 配送部", $message->getTextBody());
    }

    // Read email containing only text body.
    // https://github.com/freescout-help-desk/freescout/issues/5624
    public function testPlainBodyRead() {
        $message = $this->getFixture("message-6.eml");

        self::assertStringContainsString("7200", $message->getTextBody() ?? '');
        self::assertStringNotContainsString('7200', $message->getHtmlBody() ?? '');
    }

    // Binary is not an encoding: the body is sent as is.
    // https://datatracker.ietf.org/doc/html/rfc2045#section-6.2
    public function testBinaryTransferEncoding() {
        $message = Message::fromString("Content-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: binary\r\n\r\n<p>Please find the café menu</p>");

        self::assertSame("<p>Please find the café menu</p>", $message->getHTMLBody());
    }

    // https://github.com/freescout-help-desk/freescout/pull/5659
    public function testFromToCc() {
        $message = $this->getFixture("message-7.eml");

        self::assertSame('Smith, John', $message->getFrom()[0]->personal);
        self::assertSame('Company Test', $message->getTo()[0]->personal);
        self::assertSame('Test', $message->getCc()[0]->personal);
    }


    /**
     * Single-part message sent by HCL Notes: the "name" parameter of the X-KeepSent header
     * must not turn the HTML body into an attachment named "$KeepSent".
     */
    public function testXKeepSentHeader() {
        $message = $this->getFixture("issue-hcl-notes-keepsent.eml");

        self::assertSame(0, $message->getAttachments()->count());
        self::assertTrue($message->hasHTMLBody());
        self::assertStringContainsString("Hello from HCL Notes", $message->getHTMLBody());
    }

    // Extended "filename*" parameter: charset'language'percent-encoded-value
    // https://datatracker.ietf.org/doc/html/rfc2231#section-4
    public function testExtendedAttachmentNames() {
        $names = [
            "filename*=utf-8''%C2%A3%20rates.pdf"                         => '£ rates.pdf',
            "filename*=iso-8859-1'en-US'%A3%20rates.pdf"                  => '£ rates.pdf',
            "filename*=windows-1251''%EE%F2%F7%E5%F2.pdf"                 => 'отчет.pdf',
            "filename*0*=iso-8859-1''r%E9; filename*1*=sum%E9.pdf"        => 'résumé.pdf',
            "filename*=utf-8''C++%20notes.pdf"                            => 'C++ notes.pdf',
            "filename=\"rates.pdf\"; filename*=utf-8''%C2%A3%20rates.pdf" => '£ rates.pdf',
            "filename*=utf-8''%C2%A3%20rates.pdf; filename=\"rates.pdf\"" => '£ rates.pdf',
            "filename=\"it's 'ok' now.pdf\""                              => "it's 'ok' now.pdf",
        ];

        foreach ($names as $parameters => $name) {
            $message = Message::fromString("Content-Type: application/pdf\r\nContent-Disposition: attachment; ".$parameters."\r\n\r\ntest");

            self::assertSame($name, $message->getAttachments()->first()->name, $parameters);
        }
    }
}
