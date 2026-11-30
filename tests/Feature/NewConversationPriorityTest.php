<?php

namespace Tests\Feature;

use App\Conversation;
use App\Mailbox;
use App\User;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class NewConversationPriorityTest extends TestCase
{
    private $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.priorities'       => '2:Normal,3:High,7:Needs Review',
            'app.priority_default' => 7,
        ]);

        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]));
        $this->mailbox = factory(Mailbox::class)->create();
        \Session::start();
        Queue::fake();
    }

    public function testNewConversationSelectsTheConfiguredDefaultOrPrefilledPriority()
    {
        $url = route('conversations.create', ['mailbox_id' => $this->mailbox->id]);

        foreach (['' => 7, '?priority=hIGh' => 3, '?priority=2' => 2, '?priority=unknown' => 7, '?priority[]=3' => 7] as $query => $priority) {
            $this->assertSelectedPriority($url.$query, $priority);
        }
    }

    public function testSendingANewConversationSavesItsPriority()
    {
        $this->submitConversation('send_reply', 3);

        $conversation = $this->mailbox->conversations()->firstOrFail();
        $this->assertTrue($conversation->isPublished());
        $this->assertSame(3, $conversation->getPriority());
    }

    public function testDraftKeepsItsPriorityAndCanChangeItWhenSent()
    {
        $draft = $this->submitConversation('save_draft', 3);
        $conversation = Conversation::findOrFail($draft['conversation_id']);

        $this->assertTrue($conversation->isDraft());
        $this->assertSame(3, $conversation->getPriority());
        $this->assertSelectedPriority($conversation->url(), 3);

        $draft_fields = [
            'conversation_id' => $conversation->id,
            'thread_id'       => $draft['thread_id'],
        ];
        $this->submitConversation('save_draft', 2, $draft_fields);
        $this->assertSame(2, $conversation->fresh()->getPriority());

        $this->submitConversation('send_reply', 7, $draft_fields);

        $conversation->refresh();
        $this->assertTrue($conversation->isPublished());
        $this->assertSame(7, (int)$conversation->priority);
    }

    private function assertSelectedPriority($url, $priority)
    {
        $response = $this->get($url)->assertStatus(200);
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);

        $this->assertSame((string)$priority, $xpath->evaluate('string(//select[@name="priority"]/option[@selected]/@value)'));
    }

    private function submitConversation($action, $priority, array $extra = [])
    {
        $response = $this->post('/conversation/ajax', $extra + [
            'action'     => $action,
            'mailbox_id' => $this->mailbox->id,
            'is_create'  => 1,
            'to'         => ['customer@example.org'],
            'subject'    => 'New conversation with priority',
            'body'       => 'New conversation message',
            'status'     => Conversation::STATUS_ACTIVE,
            'user_id'    => -1,
            'priority'   => $priority,
            '_token'     => csrf_token(),
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertStatus(200);
        $result = $response->json();
        $this->assertSame('success', $result['status'], $result['msg'] ?? '');

        return $result;
    }
}
