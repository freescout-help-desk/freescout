<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Events\RealtimeConvThreadOpened;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class RealtimeConvThreadOpenedTest extends TestCase
{
    private $admin;
    private $unprivUser;
    private $mailbox;
    private $customer;
    private $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = factory(User::class)->create([
            'role' => User::ROLE_ADMIN,
        ]);

        $this->mailbox = factory(Mailbox::class)->create();
        $this->mailbox->users()->sync([$this->admin->id]);

        $this->unprivUser = factory(User::class)->create([
            'role' => User::ROLE_USER,
        ]);

        $this->customer = factory(Customer::class)->create([
            'first_name' => 'Test',
            'last_name'  => 'Customer',
        ]);
        $this->customer->syncEmails(['customer@example.org']);

        $this->conversation = factory(Conversation::class)->create([
            'mailbox_id'     => $this->mailbox->id,
            'customer_id'    => $this->customer->id,
            'customer_email' => 'customer@example.org',
            'status'         => Conversation::STATUS_ACTIVE,
            'state'          => Conversation::STATE_PUBLISHED,
        ]);
    }

    public function testFirstCustomerViewDispatchesOneEvent()
    {
        $thread = factory(Thread::class)->create([
            'conversation_id'    => $this->conversation->id,
            'type'               => Thread::TYPE_MESSAGE,
            'state'              => Thread::STATE_PUBLISHED,
            'source_via'         => Thread::PERSON_USER,
            'created_by_user_id' => $this->admin->id,
            'opened_at'          => null,
        ]);

        Event::fake([RealtimeConvThreadOpened::class]);

        $hash = Thread::getOpenTrackingHash($thread, $this->conversation, $this->mailbox);
        $response = $this->get(route('open_tracking.set_read', [
            'conversation_id' => $this->conversation->id,
            'thread_id'       => $thread->id,
            'hash'            => $hash,
        ]));

        $response->assertStatus(200);
        Event::assertDispatchedTimes(RealtimeConvThreadOpened::class, 1);
        Event::assertDispatched(RealtimeConvThreadOpened::class, function ($event) use ($thread) {
            return $event->broadcastWith() === [
                'thread_id'       => $thread->id,
                'conversation_id' => $this->conversation->id,
            ];
        });
    }

    public function testRepeatedViewDoesNotDispatchAnotherEvent()
    {
        $thread = factory(Thread::class)->create([
            'conversation_id'    => $this->conversation->id,
            'type'               => Thread::TYPE_MESSAGE,
            'state'              => Thread::STATE_PUBLISHED,
            'source_via'         => Thread::PERSON_USER,
            'created_by_user_id' => $this->admin->id,
            'opened_at'          => null,
        ]);

        Event::fake([RealtimeConvThreadOpened::class]);

        $hash = Thread::getOpenTrackingHash($thread, $this->conversation, $this->mailbox);
        $url = route('open_tracking.set_read', [
            'conversation_id' => $this->conversation->id,
            'thread_id'       => $thread->id,
            'hash'            => $hash,
        ]);

        $this->get($url)->assertStatus(200);
        $this->get($url)->assertStatus(200);

        // Unrelated update on an already-opened thread must not dispatch.
        $thread->refresh();
        $thread->body = '<p>Edited body</p>';
        $thread->save();

        Event::assertDispatchedTimes(RealtimeConvThreadOpened::class, 1);
    }

    public function testDraftThreadDoesNotDispatchEvent()
    {
        $thread = factory(Thread::class)->create([
            'conversation_id'    => $this->conversation->id,
            'type'               => Thread::TYPE_MESSAGE,
            'state'              => Thread::STATE_DRAFT,
            'source_via'         => Thread::PERSON_USER,
            'created_by_user_id' => $this->admin->id,
            'opened_at'          => null,
        ]);

        Event::fake([RealtimeConvThreadOpened::class]);

        $thread->opened_at = date('Y-m-d H:i:s');
        $thread->save();

        Event::assertNotDispatched(RealtimeConvThreadOpened::class);
    }

    public function testThreadWithoutOpenedAtReturnsEmptyPayload()
    {
        $thread = factory(Thread::class)->create([
            'conversation_id'    => $this->conversation->id,
            'type'               => Thread::TYPE_MESSAGE,
            'state'              => Thread::STATE_PUBLISHED,
            'source_via'         => Thread::PERSON_USER,
            'created_by_user_id' => $this->admin->id,
            'opened_at'          => null,
        ]);

        $this->actingAs($this->admin);

        $payload = (object)[
            'thread_id'       => $thread->id,
            'conversation_id' => $this->conversation->id,
        ];

        $this->assertSame([], RealtimeConvThreadOpened::processPayload($payload));
    }

    public function testUnauthorizedUserReceivesNoRenderedPayload()
    {
        $thread = factory(Thread::class)->create([
            'conversation_id'    => $this->conversation->id,
            'type'               => Thread::TYPE_MESSAGE,
            'state'              => Thread::STATE_PUBLISHED,
            'source_via'         => Thread::PERSON_USER,
            'created_by_user_id' => $this->admin->id,
            'opened_at'          => date('Y-m-d H:i:s'),
        ]);

        $payload = (object)[
            'thread_id'       => $thread->id,
            'conversation_id' => $this->conversation->id,
        ];

        // Unauthenticated user.
        $this->assertSame([], RealtimeConvThreadOpened::processPayload(clone $payload));

        // Authenticated user without mailbox access.
        $this->actingAs($this->unprivUser);
        $this->assertSame([], RealtimeConvThreadOpened::processPayload(clone $payload));
    }

    public function testMismatchedConversationIdIsRejected()
    {
        $otherConversation = factory(Conversation::class)->create([
            'mailbox_id'     => $this->mailbox->id,
            'customer_id'    => $this->customer->id,
            'customer_email' => 'customer@example.org',
            'status'         => Conversation::STATUS_ACTIVE,
            'state'          => Conversation::STATE_PUBLISHED,
        ]);

        $thread = factory(Thread::class)->create([
            'conversation_id'    => $this->conversation->id,
            'type'               => Thread::TYPE_MESSAGE,
            'state'              => Thread::STATE_PUBLISHED,
            'source_via'         => Thread::PERSON_USER,
            'created_by_user_id' => $this->admin->id,
            'opened_at'          => date('Y-m-d H:i:s'),
        ]);

        $this->actingAs($this->admin);

        $payload = (object)[
            'thread_id'       => $thread->id,
            'conversation_id' => $otherConversation->id,
        ];

        $this->assertSame([], RealtimeConvThreadOpened::processPayload($payload));
    }

    public function testAuthorizedUserReceivesRenderedPartial()
    {
        $thread = factory(Thread::class)->create([
            'conversation_id'    => $this->conversation->id,
            'type'               => Thread::TYPE_MESSAGE,
            'state'              => Thread::STATE_PUBLISHED,
            'source_via'         => Thread::PERSON_USER,
            'created_by_user_id' => $this->admin->id,
            'opened_at'          => date('Y-m-d H:i:s'),
        ]);

        $this->actingAs($this->admin);

        $payload = (object)[
            'thread_id'       => $thread->id,
            'conversation_id' => $this->conversation->id,
        ];

        $result = RealtimeConvThreadOpened::processPayload($payload);

        $expectedHtml = \View::make('conversations/partials/thread_opened', [
            'thread' => $thread,
        ])->render();

        $this->assertIsObject($result);
        $this->assertSame($expectedHtml, $result->thread_opened_html);
        $this->assertStringContainsString('thread-meta-opened', $result->thread_opened_html);
        $this->assertStringContainsString('glyphicon-eye-open', $result->thread_opened_html);
    }
}
