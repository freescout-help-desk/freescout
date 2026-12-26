<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\User;
use Tests\TestCase;

class CustomerMoveEmailTest extends TestCase
{
    private $admin;
    private $mailbox;
    private $bob;
    private $alice;

    protected function setUp(): void
    {
        parent::setUp();
        // Without it csrf_token() returns empty string.
        \Session::start();

        $this->admin = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        $this->mailbox = factory(Mailbox::class)->create();

        $this->bob = factory(Customer::class)->create(['first_name' => 'Bob']);
        $this->alice = factory(Customer::class)->create(['first_name' => 'Alice']);
    }

    private function email($name)
    {
        return $name.'-'.$this->bob->id.'@example.org';
    }

    private function createConversation($email, $type = Conversation::TYPE_EMAIL)
    {
        $conversation = factory(Conversation::class)->create([
            'type'               => $type,
            'mailbox_id'         => $this->mailbox->id,
            'created_by_user_id' => $this->admin->id,
            'customer_id'        => $this->bob->id,
            'status'             => Conversation::STATUS_ACTIVE,
        ]);
        // The factory replaces an empty email with a random one.
        $conversation->customer_email = $email;
        $conversation->save();

        return $conversation;
    }

    private function saveAlice($emails)
    {
        $this->actingAs($this->admin)
            ->post('/customers/'.$this->alice->id.'/edit', [
                'first_name' => 'Alice',
                'emails'     => $emails,
                '_token'     => csrf_token(),
            ])
            ->assertSessionHas('customer.updated');
    }

    private function assertConversation($conversation, $customer, $email)
    {
        $conversation->refresh();
        $this->assertEquals($customer->id, $conversation->customer_id);
        $this->assertEquals($email, $conversation->customer_email);
    }

    public function testOnlyConversationsOfMovedEmailAreMoved()
    {
        $this->bob->syncEmails([$this->email('home'), $this->email('work')]);
        $home = $this->createConversation($this->email('home'));
        $work = $this->createConversation($this->email('work'));
        $phone = $this->createConversation(null, Conversation::TYPE_PHONE);

        $this->saveAlice([$this->email('work')]);

        $this->assertConversation($work, $this->alice, $this->email('work'));
        $this->assertConversation($home, $this->bob, $this->email('home'));
        // Bob still has an email, so his phone conversation stays with him.
        $this->assertConversation($phone, $this->bob, null);
    }

    public function testConversationsKeepTheirEmailWhenSeveralEmailsAreMoved()
    {
        $this->bob->syncEmails([$this->email('home'), $this->email('work')]);
        $home = $this->createConversation($this->email('home'));
        $work = $this->createConversation($this->email('work'));

        $this->saveAlice([$this->email('home'), $this->email('work')]);

        $this->assertConversation($home, $this->alice, $this->email('home'));
        $this->assertConversation($work, $this->alice, $this->email('work'));
    }

    /**
     * https://github.com/freescout-help-desk/freescout/issues/2722
     */
    public function testPhoneConversationsAreMovedWithTheLastEmail()
    {
        $this->bob->syncEmails([$this->email('home')]);
        $phone = $this->createConversation(null, Conversation::TYPE_PHONE);

        $this->saveAlice([$this->email('home')]);

        $this->assertConversation($phone, $this->alice, $this->email('home'));
    }
}
