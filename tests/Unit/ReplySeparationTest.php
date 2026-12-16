<?php

namespace Tests\Unit;

use Tests\TestCase;

class ReplySeparationTest extends TestCase
{
    // Original body and body after separating the reply.
    public $test_bodies = [
        'Hi
<hr style="display:inline-block;width:98%" tabindex="-1">
<div id="divRplyFwdMsg" dir="ltr"><font face="Calibri, sans-serif" style="font-size:11pt" color="#000000"><b>Von:</b> ...<br>
<b>Gesendet:</b> ...<br></div>' => '<p>Hi
</p>',
    ];

    // libxml2 < 2.14 wraps top-level text in an implied <p>, newer versions do not.
    // Strip the wrapper so that the tests do not depend on the libxml2 version.
    protected function normalizeHtml($html)
    {
        return preg_replace('#^<p>(.*)</p>$#s', '$1', $html);
    }

    public function testIncomingMailReplySeparation()
    {
        $fetch_emails = new \App\Console\Commands\FetchEmails();
        
        foreach ($this->test_bodies as $body_original => $body_separated) {
            $separated_reply = $fetch_emails->separateReply($body_original, $is_html = true, $is_reply = true);
            $this->assertEquals($this->normalizeHtml($body_separated), $this->normalizeHtml($separated_reply));
        }
    }

    // Original body and body after separating the user's reply to the email notification.
    // Outlook places its reply header (<hr> + div#divRplyFwdMsg) above the quoted
    // notification, so it has to be removed from the extracted reply separately.
    // https://github.com/freescout-help-desk/freescout/issues/5545
    public $test_notification_bodies = [
        // Outlook mobile / OWA / new Outlook rewrite id and class of the notification
        // marker table to "x_fsNotifReplyAbove" but keep the data-fs attribute intact.
        'Hi
<hr style="display:inline-block;width:98%" tabindex="-1">
<div id="divRplyFwdMsg" dir="ltr"><font face="Calibri, sans-serif" style="font-size:11pt" color="#000000"><b>Von:</b> ...<br>
<b>Gesendet:</b> ...<br></font>
<div>&nbsp;</div>
</div>
<table bgcolor="#f8f9f9" width="100%" id="x_fsNotifReplyAbove" class="x_fsNotifReplyAbove" data-fs="fsNotifReplyAbove"><tbody><tr><td>Quoted notification</td></tr></tbody></table>' => '<p>Hi
</p>',
    ];

    public function testIncomingNotificationReplySeparation()
    {
        $fetch_emails = new \App\Console\Commands\FetchEmails();

        foreach ($this->test_notification_bodies as $body_original => $body_separated) {
            $separated_reply = $fetch_emails->separateReply($body_original, $is_html = true, $is_reply = true, $user_reply_to_notification = true);
            $this->assertEquals($this->normalizeHtml($body_separated), $this->normalizeHtml($separated_reply));
        }
    }

    // A message forwarded from Gmail and matched to a conversation via References
    // keeps the forwarded message, while replies are still separated.
    // https://github.com/freescout-help-desk/freescout/issues/5952
    public function testGmailForwardIsNotSeparated()
    {
        $fetch_emails = new \App\Console\Commands\FetchEmails();

        $forwarded = '<div dir="ltr">The delivery moves to Friday.</div><br>'
            .'<div class="gmail_quote gmail_quote_container"><div dir="ltr" class="gmail_attr">On Fri, Dec 11, 2026 at 3:00 PM Sender B &lt;b@example.org&gt; wrote:<br></div>'
            .'<blockquote class="gmail_quote" style="margin:0px 0px 0px 0.8ex;border-left:1px solid rgb(204,204,204);padding-left:1ex"><div dir="ltr">When will it be delivered?</div></blockquote></div>';
        $forward = '<div class="gmail_quote gmail_quote_container"><div dir="ltr" class="gmail_attr">---------- Forwarded message ---------<br>'
            .'From: <strong class="gmail_sendername" dir="auto">Sender A</strong> <span dir="auto">&lt;a@example.com&gt;</span><br>'
            .'Date: Mon, Dec 14, 2026 at 9:00 AM<br>Subject: Re: Order 1001<br>To: Sender B &lt;b@example.org&gt;<br></div><br><br>'
            .$forwarded.'</div>';

        $body = '<div dir="ltr">Please update using the forwarded email below<br><br>'.$forward.'</div>';
        $separated_reply = $fetch_emails->separateReply($body, $is_html = true, $is_reply = true);
        $this->assertStringContainsString('Please update using the forwarded email below', $separated_reply);
        $this->assertStringContainsString('Forwarded message', $separated_reply);
        $this->assertStringContainsString('The delivery moves to Friday.', $separated_reply);
        $this->assertStringContainsString('When will it be delivered?', $separated_reply);

        // Gmail reply quoting a forward.
        $body = '<div dir="ltr">Thanks, that works.</div><br>'
            .'<div class="gmail_quote gmail_quote_container"><div dir="ltr" class="gmail_attr">On Tue, Dec 15, 2026 at 10:00 AM Support &lt;support@example.org&gt; wrote:<br></div>'
            .'<blockquote class="gmail_quote" style="margin:0px 0px 0px 0.8ex;border-left:1px solid rgb(204,204,204);padding-left:1ex">'.$forward.'</blockquote></div>';
        $separated_reply = $fetch_emails->separateReply($body, $is_html = true, $is_reply = true);
        $this->assertStringContainsString('Thanks, that works.', $separated_reply);
        $this->assertStringNotContainsString('Forwarded message', $separated_reply);
        $this->assertStringNotContainsString('The delivery moves to Friday.', $separated_reply);

        // Outlook reply quoting a forward.
        $body = 'Hi<hr style="display:inline-block;width:98%" tabindex="-1">'
            .'<div id="divRplyFwdMsg" dir="ltr"><font face="Calibri, sans-serif" style="font-size:11pt" color="#000000"><b>From:</b> Support<br><b>Sent:</b> ...<br></font></div>'
            .'<div>Quoted reply'.$forward.'</div>';
        $separated_reply = $fetch_emails->separateReply($body, $is_html = true, $is_reply = true);
        $this->assertStringContainsString('Hi', $separated_reply);
        $this->assertStringNotContainsString('Quoted reply', $separated_reply);
        $this->assertStringNotContainsString('The delivery moves to Friday.', $separated_reply);
    }
}
