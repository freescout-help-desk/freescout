<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Email;
use App\Mailbox;
use App\User;
use Tests\TestCase;

class CustomerConversationsTest extends TestCase
{
    private $user;
    private $mailbox;
    private $customer;
    private $other_customer;
    private $uid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = factory(User::class)->create(['role' => User::ROLE_USER]);
        $this->mailbox = factory(Mailbox::class)->create();
        $this->mailbox->users()->sync([$this->user->id]);

        $this->uid = uniqid();
        $this->customer = factory(Customer::class)->create();
        $this->other_customer = factory(Customer::class)->create();
        foreach (['ann_lee', 'ann.work'] as $name) {
            Email::create($this->email($name), $this->customer->id);
        }
        $this->actingAs($this->user);
    }

    private function email($name)
    {
        return $name.$this->uid.'@example.com';
    }

    private function conv($created_at, $params = [])
    {
        $conversation = factory(Conversation::class)->create(array_merge([
            'mailbox_id'         => $this->mailbox->id,
            'customer_id'        => $this->other_customer->id,
            'status'             => Conversation::STATUS_ACTIVE,
            'created_by_user_id' => $this->user->id,
            'cc'                 => null,
            'bcc'                => null,
        ], $params));
        Conversation::where('id', $conversation->id)->update([
            'created_at'    => $created_at,
            'last_reply_at' => $created_at,
        ]);

        return $conversation->id;
    }

    private function ids($html)
    {
        preg_match_all('/data-conversation_id="(\d+)"/', $html, $m);

        return array_map('intval', $m[1]);
    }

    // First page is rendered by the customer profile.
    private function firstPage($cc = null)
    {
        return $this->ids($this->get(route('customers.conversations', ['id' => $this->customer->id, 'cc' => $cc]))->assertStatus(200)->getContent());
    }

    // Other pages, sorting and reloading of the list are done via ajax.
    private function ajaxPage($page, $cc = null, $order = 'desc')
    {
        $response = $this->post(route('conversations.ajax'), [
            '_token'  => csrf_token(),
            'action'  => 'conversations_pagination',
            'filter'  => ['customer_id' => $this->customer->id, 'cc' => $cc],
            'params'  => ['show_mailbox' => 1],
            'page'    => $page,
            'sorting' => ['sort_by' => 'date', 'order' => $order],
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        return $this->ids($response->assertStatus(200)->json()['html']);
    }

    public function testCcTabContainsConversationsWithCustomerInCcOrBcc()
    {
        $own = $this->conv('2026-01-06', ['customer_id' => $this->customer->id]);
        $cc = $this->conv('2026-01-05', ['cc' => json_encode([$this->email('bob'), $this->email('ann_lee')])]);
        $bcc = $this->conv('2026-01-04', ['bcc' => json_encode([$this->email('ann.work')])]);

        // Not related to the customer.
        $this->conv('2026-01-03', ['cc' => json_encode([$this->email('bob')])]);
        $this->conv('2026-01-03', ['cc' => json_encode([$this->email('joann_lee')])]);
        $this->conv('2026-01-03', ['cc' => json_encode([$this->email('annxlee')])]);
        // Not published.
        $this->conv('2026-01-03', ['cc' => json_encode([$this->email('ann_lee')]), 'state' => Conversation::STATE_DELETED]);
        $this->conv('2026-01-03', ['customer_id' => $this->customer->id, 'state' => Conversation::STATE_DRAFT]);
        // Mailbox is not accessible to the user.
        $this->conv('2026-01-03', ['cc' => json_encode([$this->email('ann_lee')]), 'mailbox_id' => factory(Mailbox::class)->create()->id]);

        $this->assertSame([$own], $this->firstPage());
        $this->assertSame([$own], $this->ajaxPage(1));
        $this->assertSame([$cc, $bcc], $this->firstPage(1));
        $this->assertSame([$cc, $bcc], $this->ajaxPage(1, 1));
        $this->assertSame([$bcc, $cc], $this->ajaxPage(1, 1, 'asc'));

        // Customer without emails.
        $this->customer->emails()->delete();
        $this->assertSame([], $this->firstPage(1));
    }

    public function testEachConversationIsShownOnceOnAllPages()
    {
        $ids = [];
        for ($i = 0; $i < Conversation::DEFAULT_LIST_SIZE + 2; $i++) {
            $ids[] = $this->conv(date('Y-m-d', strtotime('2026-01-01 +'.$i.' days')), ['customer_id' => $this->customer->id]);
        }

        // Newest conversations first.
        $this->assertSame(array_reverse($ids), array_merge($this->firstPage(), $this->ajaxPage(2)));
    }
}
