<?php

namespace Tests\Feature;

use App\Console\Commands\FetchEmails;
use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\TestCase;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

/**
 * A reply sent from a mailbox which comes back into the same mailbox
 * (for example via a plus address in CC) must not be saved as a customer reply.
 * https://github.com/freescout-help-desk/freescout/issues/5967
 */
class FetchOwnReplyTest extends TestCase
{
    private $mailbox;
    private $reply;

    protected function setUp(): void
    {
        parent::setUp();

        $user = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        $this->mailbox = factory(Mailbox::class)->create();
        $customer = Customer::create('customer-'.uniqid().'@example.org');

        $conversation = factory(Conversation::class)->create([
            'mailbox_id'         => $this->mailbox->id,
            'customer_id'        => $customer->id,
            'customer_email'     => $customer->getMainEmail(),
            'created_by_user_id' => $user->id,
        ]);

        $this->reply = new Thread();
        $this->reply->conversation_id = $conversation->id;
        $this->reply->type = Thread::TYPE_MESSAGE;
        $this->reply->state = Thread::STATE_PUBLISHED;
        $this->reply->body = 'Reply';
        $this->reply->setTo([$customer->getMainEmail()]);
        $this->reply->customer_id = $customer->id;
        $this->reply->user_id = $user->id;
        $this->reply->created_by_user_id = $user->id;
        $this->reply->source_via = Thread::PERSON_USER;
        $this->reply->source_type = Thread::SOURCE_TYPE_EMAIL;
        $this->reply->save();
    }

    public function testReplySentFromMailboxIsOwnReply()
    {
        $fetch = new FetchEmails();
        $message_id = $this->reply->getMessageId($this->mailbox);

        $this->assertTrue($fetch->isOwnReply($message_id, $this->mailbox));

        new ClientManager(config('imap'));
        $header = Message::fromString("Message-ID: <".$message_id.">\r\nSubject: Re: Test\r\n\r\n");
        $this->assertTrue($fetch->isFetchedBefore($header, $this->mailbox));
    }

    public function testReplySentFromAnotherMailboxIsNotOwnReply()
    {
        $other_mailbox = factory(Mailbox::class)->create();

        $this->assertFalse((new FetchEmails())->isOwnReply($this->reply->getMessageId($this->mailbox), $other_mailbox));
    }

    public function testMessageIdWithInvalidHashIsNotOwnReply()
    {
        $message_id = 'FS_reply-'.$this->reply->id.'-0123456789abcdef@example.org';

        $this->assertFalse((new FetchEmails())->isOwnReply($message_id, $this->mailbox));
    }
}
