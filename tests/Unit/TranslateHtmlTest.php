<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Test __h(): translates the text and escapes it for using in HTML.
 */
class TranslateHtmlTest extends TestCase
{
    const LOCALE = 'xx';

    protected function setUp(): void
    {
        parent::setUp();

        app('translator')->addLines([
            '*.Desk & "mailbox" of :name' => 'Bureau & "boîte" de :name',
            '*.Hello :name'               => 'Bonjour <b>:name</b>',
            '*.:user and :user_name'      => ':user_name et :user',
            '*.First'                     => 'Second',
            '*.Second'                    => 'Third',
        ], self::LOCALE);
    }

    public function testTextWithSpecialCharsIsTranslated(): void
    {
        $this->assertEquals(
            'Bureau &amp; &quot;boîte&quot; de John',
            __h('Desk & "mailbox" of :name', ['name' => 'John'], self::LOCALE)
        );
    }

    public function testEmailFooterIsTranslated(): void
    {
        $this->assertEquals(
            'Support unterstützt durch <a href="#">FreeScout</a> - Kostenloser quelloffener Helpdesk &amp; geteiltes Postfach',
            __h('Support powered by :app_name — Free open source help desk & shared mailbox', ['app_name' => '<a href="#">FreeScout</a>'], 'de')
        );
    }

    public function testTranslationIsEscapedButReplacementsAreNot(): void
    {
        $this->assertEquals(
            'Bonjour &lt;b&gt;<i>John</i>&lt;/b&gt;',
            __h('Hello :name', ['name' => '<i>John</i>'], self::LOCALE)
        );
    }

    public function testReplacementsAreEscapedOnDemand(): void
    {
        $this->assertEquals(
            'Bonjour &lt;b&gt;&lt;i&gt;John&lt;/i&gt;&lt;/b&gt;',
            __h('Hello :name', ['name' => '<i>John</i>'], self::LOCALE, true)
        );
    }

    public function testTextWithoutTranslationIsEscaped(): void
    {
        $this->assertEquals(
            'Unknown &lt;text&gt; &amp; John',
            __h('Unknown <text> & :name', ['name' => 'John'], self::LOCALE)
        );
    }

    public function testReplacementsWorkTheSameWayAsInTranslator(): void
    {
        $replace = ['user' => 'john', 'user_name' => 'john smith', '%a_begin%' => '<a>', 'URL' => 'http://a.b'];

        foreach ([':user and :user_name', ':User :USER :User_name', ':%a_begin%here', ':URL', 'No placeholders'] as $text) {
            $this->assertEquals(__($text, $replace, self::LOCALE), __h($text, $replace, self::LOCALE));
        }
    }

    public function testTranslatedTextIsNotTranslatedAgain(): void
    {
        $this->assertEquals('Second', __h('First', [], self::LOCALE));
    }
}
