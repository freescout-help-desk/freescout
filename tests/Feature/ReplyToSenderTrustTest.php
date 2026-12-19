<?php

namespace Tests\Feature;

use App\Console\Commands\FetchEmails;
use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use Tests\TestCase;

/**
 * Reply-To is not authenticated, so it must not give full trust
 * to a sender who found a conversation by an unsigned Message-ID.
 */
class ReplyToSenderTrustTest extends TestCase
{
    private $conversation;
    private $victim;

    protected function setUp(): void
    {
        parent::setUp();

        $mailbox = factory(Mailbox::class)->create();
        $this->victim = 'victim-'.uniqid().'@example.com';
        $customer = Customer::create($this->victim);

        $this->conversation = factory(Conversation::class)->create([
            'mailbox_id'     => $mailbox->id,
            'customer_id'    => $customer->id,
            'customer_email' => $this->victim,
        ]);
    }

    public function testFromParticipantIsFullyTrusted()
    {
        $fetch = new FetchEmails();
        $this->assertSame(FetchEmails::SENDER_PARTICIPANT, $fetch->getSenderTrust($this->conversation, $this->victim, $this->victim));
        // Reply-To is something else, From is the participant.
        $this->assertSame(FetchEmails::SENDER_PARTICIPANT, $fetch->getSenderTrust($this->conversation, 'other@example.net', $this->victim));
    }

    public function testReplyToOnlyParticipantIsRestricted()
    {
        $fetch = new FetchEmails();
        $this->assertSame(FetchEmails::SENDER_REPLY_TO, $fetch->getSenderTrust($this->conversation, $this->victim, 'attacker@evil.example'));
    }

    public function testStrangerIsRejected()
    {
        $fetch = new FetchEmails();
        $this->assertSame(FetchEmails::SENDER_NEW, $fetch->getSenderTrust($this->conversation, 'a@evil.example', 'a@evil.example'));
        $this->assertSame(FetchEmails::SENDER_NEW, $fetch->getSenderTrust($this->conversation, 'a@evil.example', 'b@evil.example'));
    }

    public function testMissingFromFallsBackToReplyTo()
    {
        $fetch = new FetchEmails();
        $this->assertSame(FetchEmails::SENDER_PARTICIPANT, $fetch->getSenderTrust($this->conversation, $this->victim, ''));
    }

    public function testFromHeaderIgnoresFromInsideOtherHeaders()
    {
        // "from:" is in the h= list of the DKIM signature before the real From header.
        $thread = new Thread();
        $thread->headers = "ARC-Message-Signature: i=1; a=rsa-sha256; d=example.net;\r\n"
            ."        h=to:subject:message-id:date:from:mime-version:dkim-signature;\r\n"
            ."        bh=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\r\n"
            ."DKIM-Signature: v=1; a=rsa-sha256; d=example.org;\r\n"
            ."        h=content-type:to:subject:message-id:date:from:mime-version:from:to\r\n"
            ."         :cc:subject:date:message-id:reply-to:content-type;\r\n"
            ."MIME-Version: 1.0\r\n"
            ."From: John Doe <john.doe@example.org>\r\n"
            ."Subject: 11\r\n";

        $this->assertSame('john.doe@example.org', $thread->getFromHeader());
        $this->assertSame('', $thread->getReplyToHeader());
        $this->assertFalse($thread->isReplyToDifferentFromFrom());
    }

    public function testReplyToHeaderDetection()
    {
        $thread = new Thread();
        $thread->headers = "From: Attacker <attacker@evil.example>\nReply-To: victim@example.com\nSubject: x\n";
        $this->assertTrue($thread->isReplyToDifferentFromFrom());

        $thread->headers = "From: a@example.com\nReply-To: a@example.com\n";
        $this->assertFalse($thread->isReplyToDifferentFromFrom());

        $thread->headers = "From: a@example.com\nSubject: x\n";
        $this->assertFalse($thread->isReplyToDifferentFromFrom());

        $thread->headers = "From: a@example.com\nReply-To: \"Doe, John\" <victim@example.com> (work)\n";
        $this->assertTrue($thread->isReplyToDifferentFromFrom());
        $this->assertSame('victim@example.com', $thread->getReplyToHeader());
    }
}
