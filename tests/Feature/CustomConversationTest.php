<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Jobs\SendReplyToCustomer;
use App\Mailbox;
use App\MailboxUser;
use App\User;
use Tests\TestCase;

/**
 * Custom conversations are created by modules and may have no customer.
 */
class CustomConversationTest extends TestCase
{
    private $user;
    private $mailbox;

    protected function setUp(): void
    {
        parent::setUp();
        \Session::start();
        \Queue::fake();
        $this->user = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        $this->mailbox = factory(Mailbox::class)->create();
        $this->mailbox->users()->sync([$this->user->id]);

        \Eventy::addFilter('conversation.custom.identifier', function () {
            return 'Task';
        });
    }

    private function submit($params)
    {
        $response = $this->actingAs($this->user)->post('/conversation/ajax', array_merge([
            'action' => 'send_reply',
            'mailbox_id' => $this->mailbox->id,
            'subject' => 'Test',
            'body' => 'Test',
            'after_send' => MailboxUser::AFTER_SEND_STAY,
            '_token' => csrf_token(),
        ], $params), ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertStatus(200);
        $this->assertSame('success', $response->json()['status'], $response->getContent());
    }

    public function testCreateAndReplyWithoutCustomer(): void
    {
        $this->submit(['type' => Conversation::TYPE_CUSTOM, 'is_create' => 1]);
        $this->assertSame('<strong>Task added</strong>', session('flash_warning_floating'));

        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->firstOrFail();
        $this->assertTrue($conversation->isCustom());
        $this->assertNull($conversation->customer_id);

        $this->submit(['conversation_id' => $conversation->id]);
        $this->assertEquals(2, $conversation->threads()->count());

        \Queue::assertNotPushed(SendReplyToCustomer::class);
    }

    public function testFlashIsTranslated(): void
    {
        session(['user_locale' => 'de']);

        $this->submit(['type' => Conversation::TYPE_CUSTOM, 'is_create' => 1]);
        $this->assertSame('<strong>Task hinzugefügt</strong>', session('flash_warning_floating'));
    }

    public function testReplyToCustomerIsStillSent(): void
    {
        $customer = factory(Customer::class)->create();
        $customer->syncEmails(['customer@example.org']);
        $conversation = factory(Conversation::class)->create([
            'mailbox_id' => $this->mailbox->id,
            'customer_id' => $customer->id,
            'customer_email' => 'customer@example.org',
            'status' => Conversation::STATUS_ACTIVE,
            'type' => Conversation::TYPE_EMAIL,
        ]);

        $this->submit(['conversation_id' => $conversation->id, 'to' => ['customer@example.org']]);

        \Queue::assertPushed(SendReplyToCustomer::class, function ($job) use ($customer) {
            return $job->customer->id == $customer->id;
        });
    }
}
