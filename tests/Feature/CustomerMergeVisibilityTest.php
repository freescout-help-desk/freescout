<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\TestCase;

class CustomerMergeVisibilityTest extends TestCase
{
    private $agent;
    private $mailbox;
    private $hiddenMailbox;
    private $target;
    private $source;

    protected function setUp(): void
    {
        parent::setUp();
        // Without it csrf_token() returns empty string.
        \Session::start();
        config(['app.limit_user_customer_visibility' => true]);

        $this->agent = factory(User::class)->create(['role' => User::ROLE_USER]);
        $this->mailbox = factory(Mailbox::class)->create();
        $this->mailbox->users()->sync([$this->agent->id]);
        $this->hiddenMailbox = factory(Mailbox::class)->create();

        $this->target = factory(Customer::class)->create();
        $this->source = factory(Customer::class)->create();
        // Both customers are visible to the agent.
        $this->conv($this->mailbox, $this->target);
        $this->conv($this->mailbox, $this->source);
    }

    private function conv($mailbox, $customer)
    {
        return factory(Conversation::class)->create([
            'mailbox_id'         => $mailbox->id,
            'customer_id'        => $customer->id,
            'created_by_user_id' => $this->agent->id,
        ]);
    }

    private function merge()
    {
        return $this->actingAs($this->agent)->post('/customers/'.$this->target->id.'/merge', [
            'customer2_id' => $this->source->id,
            '_token'       => csrf_token(),
        ]);
    }

    public function testMergeWithinAccessibleMailboxes()
    {
        $this->merge()->assertStatus(302);

        $this->assertNull(Customer::find($this->source->id));
    }

    public function testOnlyAssignedUserCannotMergeNotAssignedConversations()
    {
        $this->agent->addPermission(User::PERM_ONLY_ASSIGNED_TICKETS);
        // The conversation is in the agent's mailbox, but belongs to somebody else.
        Conversation::where('customer_id', $this->source->id)->update([
            'user_id'            => null,
            'created_by_user_id' => null,
        ]);

        $this->merge()->assertSessionHas('flash_error');

        $this->assertNotNull(Customer::find($this->source->id));
    }

    public function testOnlyAssignedUserCanMergeAssignedAndCreatedConversations()
    {
        $this->agent->addPermission(User::PERM_ONLY_ASSIGNED_TICKETS);
        // One conversation is created by the agent, the other one is assigned to the agent.
        $assigned = $this->conv($this->mailbox, $this->source);
        $assigned->user_id = $this->agent->id;
        $assigned->created_by_user_id = null;
        $assigned->save();

        $this->merge()->assertSessionMissing('flash_error');

        $this->assertNull(Customer::find($this->source->id));
    }

    public function testArchivedMailboxDoesNotBlockMerge()
    {
        $hidden = $this->conv($this->hiddenMailbox, $this->source);
        $this->hiddenMailbox->state = Mailbox::STATE_ARCHIVED;
        $this->hiddenMailbox->save();

        $this->merge()->assertSessionMissing('flash_error');

        $this->assertNull(Customer::find($this->source->id));
        $this->assertEquals($this->target->id, $hidden->fresh()->customer_id);
    }

    public function testCannotMergeCustomerWithHiddenConversation()
    {
        $hidden = $this->conv($this->hiddenMailbox, $this->source);

        $this->merge()
            ->assertStatus(302)
            ->assertSessionHas('flash_error');

        $this->assertNotNull(Customer::find($this->source->id));
        $this->assertEquals($this->source->id, $hidden->fresh()->customer_id);
    }

    public function testCannotMergeCustomerWithHiddenMessage()
    {
        // The customer only replied in a hidden conversation of somebody else.
        $hidden = $this->conv($this->hiddenMailbox, $this->target);
        $thread = factory(Thread::class)->create([
            'conversation_id' => $hidden->id,
            'customer_id'     => $this->source->id,
            'to'              => 'support@example.org',
        ]);

        $this->merge()
            ->assertStatus(302)
            ->assertSessionHas('flash_error');

        $this->assertNotNull(Customer::find($this->source->id));
        $this->assertEquals($this->source->id, $thread->fresh()->created_by_customer_id);
    }
}
