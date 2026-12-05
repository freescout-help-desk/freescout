<?php

namespace Tests\Feature;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\TestCase;

class ConversationMergeTest extends TestCase
{
    public function testMergeUpdatesThreadCountsForBothConversations()
    {
        $user = factory(User::class)->create([
            'role' => User::ROLE_ADMIN,
        ]);
        $mailbox = factory(Mailbox::class)->create();
        $first = factory(Conversation::class)->create([
            'mailbox_id'         => $mailbox->id,
            'created_by_user_id' => $user->id,
        ]);
        $second = factory(Conversation::class)->create([
            'mailbox_id'         => $mailbox->id,
            'created_by_user_id' => $user->id,
        ]);

        factory(Thread::class)->create([
            'conversation_id' => $first->id,
            'type'            => Thread::TYPE_CUSTOMER,
        ]);
        factory(Thread::class)->create([
            'conversation_id' => $second->id,
            'type'            => Thread::TYPE_CUSTOMER,
        ]);
        factory(Thread::class)->create([
            'conversation_id'    => $second->id,
            'type'               => Thread::TYPE_MESSAGE,
            'user_id'            => $user->id,
            'created_by_user_id' => $user->id,
            'source_via'         => Thread::PERSON_USER,
            'source_type'        => Thread::SOURCE_TYPE_WEB,
        ]);

        $this->assertEquals(1, $first->fresh()->threads_count);
        $this->assertEquals(2, $second->fresh()->threads_count);

        $first->mergeConversations($second, $user);

        $this->assertEquals(3, $first->fresh()->threads_count);
        $this->assertEquals(0, $second->fresh()->threads_count);
    }
}
