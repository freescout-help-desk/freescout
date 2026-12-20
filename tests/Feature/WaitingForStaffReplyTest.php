<?php

namespace Tests\Feature;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\TestCase;

class WaitingForStaffReplyTest extends TestCase
{
    public function testWaitingForStaffReplySearchUsesReplyAgeAndAccessRules()
    {
        $user = factory(User::class)->create(['role' => User::ROLE_USER]);
        $mailbox = factory(Mailbox::class)->create();
        $mailbox->users()->sync([$user->id]);
        $private_mailbox = factory(Mailbox::class)->create();
        $conversations = [];
        foreach ([
            'newer' => ['last_reply_at' => '2025-03-03 10:00:00', 'user_id' => $user->id],
            'older' => ['last_reply_at' => '2025-03-01 10:00:00'],
            'answered' => ['last_reply_from' => Conversation::PERSON_USER],
            'pending' => ['status' => Conversation::STATUS_PENDING],
            'closed' => ['status' => Conversation::STATUS_CLOSED],
            'draft' => ['state' => Conversation::STATE_DRAFT],
            'private' => ['mailbox_id' => $private_mailbox->id],
        ] as $name => $attributes) {
            $conversation = factory(Conversation::class)->create($attributes + [
                'mailbox_id' => $mailbox->id,
                'created_by_user_id' => $user->id,
                'status' => Conversation::STATUS_ACTIVE,
                'state' => Conversation::STATE_PUBLISHED,
                'last_reply_from' => Conversation::PERSON_CUSTOMER,
                'last_reply_at' => '2025-03-02 10:00:00',
                'subject' => 'Synthetic queue '.$name,
            ]);
            factory(Thread::class)->create(['conversation_id' => $conversation->id]);
            // Creating a customer thread updates the conversation reply metadata.
            Conversation::where('id', $conversation->id)->update($attributes + [
                'last_reply_from' => Conversation::PERSON_CUSTOMER,
                'last_reply_at' => '2025-03-02 10:00:00',
            ]);
            $conversations[$name] = $conversation;
        }

        $this->actingAs($user);
        $filter = ['waiting_for_reply' => 'yes'];
        $oldest_first = ['sort_by' => 'date', 'order' => 'asc'];
        $response = $this->get(route('conversations.search', ['f' => $filter, 'sorting' => $oldest_first]));
        $response->assertStatus(200);
        $this->assertSame(
            [$conversations['older']->id, $conversations['newer']->id],
            $response->original->getData()['conversations']->pluck('id')->all()
        );

        $this->withSession(['_token' => 'synthetic-queue-csrf']);
        $ajax = $this->post('/conversation/ajax', [
            'action' => 'conversations_pagination',
            'filter' => ['q' => '', 'f' => $filter],
            'sorting' => ['sort_by' => 'date', 'order' => 'desc'],
            '_token' => 'synthetic-queue-csrf',
        ], ['X-Requested-With' => 'XMLHttpRequest']);
        $ajax->assertStatus(200);
        $this->assertSame('success', $ajax->json()['status']);
        $html = $ajax->json()['html'];
        $this->assertStringContainsString('Synthetic queue newer', $html);
        $this->assertStringContainsString('Synthetic queue older', $html);
        $this->assertLessThan(strpos($html, 'Synthetic queue older'), strpos($html, 'Synthetic queue newer'));
        $this->assertStringNotContainsString('Synthetic queue private', $html);

        $user->permissions = [User::PERM_ONLY_ASSIGNED_TICKETS => true];
        $user->save();
        $restricted = $this->get(route('conversations.search', ['f' => $filter, 'sorting' => $oldest_first]));
        $restricted->assertStatus(200);
        $this->assertSame(
            [$conversations['newer']->id],
            $restricted->original->getData()['conversations']->pluck('id')->all()
        );
    }
}
