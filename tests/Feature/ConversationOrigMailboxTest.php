<?php

namespace Tests\Feature;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\TestCase;

class ConversationOrigMailboxTest extends TestCase
{
    // https://github.com/freescout-help-desk/freescout/issues/6051
    public function testConversationMovedBefore18258()
    {
        $admin = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        [$orig, $second, $third] = factory(Mailbox::class, 3)->create(['in_server' => '127.0.0.1', 'in_port' => 1]);
        $conversation = factory(Conversation::class)->create([
            'mailbox_id'         => $second->id,
            'status'             => Conversation::STATUS_ACTIVE,
            'state'              => Conversation::STATE_PUBLISHED,
            'user_id'            => null,
            'created_by_user_id' => $admin->id,
            'meta'               => ['orig_mailbox_id' => $orig->id],
        ]);
        $thread = factory(Thread::class)->create([
            'conversation_id' => $conversation->id,
            'type'            => Thread::TYPE_CUSTOMER,
            'message_id'      => uniqid().'@example.org',
        ]);
        $this->assertEquals($orig->id, $thread->getOrigMailboxId());

        // The email is searched in the original mailbox and then in the current one.
        $searched = [];
        \Eventy::addFilter('log_exception.text', function ($text) use (&$searched) {
            $searched[] = $text;

            return $text;
        });
        $thread->fetchBody();
        $this->assertStringStartsWith('('.$orig->name.')', $searched[0]);
        $this->assertStringStartsWith('('.$second->name.')', end($searched));

        $conversation->moveToMailbox($third, $admin);
        $this->assertEquals($orig->id, Thread::find($thread->id)->getOrigMailboxId());
    }
}
