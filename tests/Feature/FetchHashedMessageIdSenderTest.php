<?php

namespace Tests\Feature;

use App\Console\Commands\FetchEmails;
use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

/**
 * A hashed FS_reply Message-ID lets its holder join the conversation,
 * but must not let an address which is not mentioned in the conversation
 * replace the customer or the CC.
 */
class FetchHashedMessageIdSenderTest extends TestCase
{
    private $mailbox;
    private $conversation;
    private $reply;
    private $customer_email;
    private $cc_email;

    protected function setUp(): void
    {
        parent::setUp();

        $user = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        $this->mailbox = factory(Mailbox::class)->create();

        $this->customer_email = 'victim-'.uniqid().'@example.com';
        $this->cc_email = 'colleague-'.uniqid().'@example.com';

        $customer = Customer::create($this->customer_email);
        Customer::create($this->cc_email);

        $this->conversation = factory(Conversation::class)->create([
            'mailbox_id'         => $this->mailbox->id,
            'customer_id'        => $customer->id,
            'customer_email'     => $this->customer_email,
            'created_by_user_id' => $user->id,
        ]);
        $this->conversation->setCc([$this->cc_email]);
        $this->conversation->save();

        $this->reply = new Thread();
        $this->reply->conversation_id = $this->conversation->id;
        $this->reply->type = Thread::TYPE_MESSAGE;
        $this->reply->state = Thread::STATE_PUBLISHED;
        $this->reply->body = 'Reply';
        $this->reply->setTo([$this->customer_email]);
        $this->reply->setCc([$this->cc_email]);
        $this->reply->customer_id = $customer->id;
        $this->reply->user_id = $user->id;
        $this->reply->created_by_user_id = $user->id;
        $this->reply->source_via = Thread::PERSON_USER;
        $this->reply->source_type = Thread::SOURCE_TYPE_EMAIL;
        $this->reply->save();
    }

    private function fetch($from, $cc, $in_reply_to, $reply_to = '')
    {
        $fetch = new class extends FetchEmails {
            public function setSeen($message, $mailbox)
            {
            }

            public function useOutput($output)
            {
                $this->output = $output;
            }
        };
        $fetch->useOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));

        $message_id = 'sender-'.uniqid().'@'.explode('@', $from)[1];

        new ClientManager(config('imap'));
        $raw = "Message-ID: <".$message_id.">\r\n"
            ."In-Reply-To: <".$in_reply_to.">\r\n"
            ."References: <".$in_reply_to.">\r\n"
            ."From: ".$from."\r\n"
            .($reply_to ? "Reply-To: ".$reply_to."\r\n" : '')
            ."To: ".$this->mailbox->email."\r\n"
            .($cc ? "Cc: ".$cc."\r\n" : '')
            ."Subject: Re: Test\r\n"
            ."Date: ".date('r')."\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n"
            ."\r\n"
            ."Hello\r\n";

        $fetch->processMessage(Message::fromString($raw), $message_id, $this->mailbox, [$this->mailbox]);

        return $this->conversation->fresh();
    }

    public function testUnlistedSenderWithHashedMessageIdDoesNotReplaceCustomerOrCc()
    {
        $conversation = $this->fetch(
            'holder@evil.example',
            'accomplice@evil.example',
            $this->reply->getMessageId($this->mailbox)
        );

        // The message is added to the conversation...
        $this->assertSame(1, Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_CUSTOMER)->where('from', 'holder@evil.example')->count());

        // ...but the customer and CC stay as they were.
        $this->assertSame($this->customer_email, $conversation->customer_email);
        $this->assertSame([$this->cc_email], $conversation->getCcArray());
    }

    public function testSenderWithInvalidHashDoesNotJoinConversation()
    {
        $message_id = 'FS_reply-'.$this->reply->id.'-0123456789abcdef@'.$this->mailbox->getEmailDomain();

        $conversation = $this->fetch('holder@evil.example', '', $message_id);

        $this->assertSame(0, Thread::where('conversation_id', $conversation->id)
            ->where('from', 'holder@evil.example')->count());
        $this->assertSame($this->customer_email, $conversation->customer_email);
    }

    public function testCustomerReplyWithHashedMessageIdStillWorks()
    {
        $conversation = $this->fetch(
            $this->customer_email,
            $this->cc_email,
            $this->reply->getMessageId($this->mailbox)
        );

        $this->assertSame(1, Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_CUSTOMER)->where('from', $this->customer_email)->count());
        $this->assertSame($this->customer_email, $conversation->customer_email);
        $this->assertSame([$this->cc_email], $conversation->getCcArray());
    }

    public function testUnlistedFromWithParticipantReplyToDoesNotReplaceCustomer()
    {
        // Reply-To is not authenticated: a stranger can name the customer there.
        $conversation = $this->fetch(
            'holder@evil.example',
            'accomplice@evil.example',
            $this->reply->getMessageId($this->mailbox),
            $this->customer_email
        );

        $this->assertSame($this->customer_email, $conversation->customer_email);
        $this->assertSame([$this->cc_email], $conversation->getCcArray());
    }
}
