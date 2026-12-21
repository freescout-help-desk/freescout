<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Mailbox;
use App\User;
use Tests\TestCase;

class ConvListCurrentConversationTest extends TestCase
{
    private $admin;
    private $mailbox;
    private $folder;
    private $conversations;

    protected function setUp(): void
    {
        parent::setUp();
        // Without it csrf_token() returns empty string.
        \Session::start();

        $this->admin = factory(User::class)->create(['role' => User::ROLE_ADMIN]);

        $this->mailbox = factory(Mailbox::class)->create();
        $this->mailbox->users()->sync([$this->admin->id]);

        $this->folder = $this->mailbox->folders()->where('type', Folder::TYPE_UNASSIGNED)->first();

        // Newest first: $this->conversations[0] is at the top of the list.
        $this->conversations = [];
        for ($i = 0; $i < Conversation::CONV_LIST_SIZE + 5; $i++) {
            $this->conversations[] = factory(Conversation::class)->create([
                'mailbox_id'    => $this->mailbox->id,
                'folder_id'     => $this->folder->id,
                'user_id'       => null,
                'status'        => Conversation::STATUS_ACTIVE,
                'state'         => Conversation::STATE_PUBLISHED,
                'last_reply_at' => now()->subMinutes($i),
            ]);
        }
    }

    private function convList($conversation_id, $offset = 0, $user = null)
    {
        $response = $this->actingAs($user ?: $this->admin)
            ->post('/conversation/ajax', [
                'action'          => 'conv_list',
                'mailbox_id'      => $this->mailbox->id,
                'folder_id'       => $this->folder->id,
                'conversation_id' => $conversation_id,
                'offset'          => $offset,
                '_token'          => csrf_token(),
            ]);
        $response->assertStatus(200);
        $this->assertSame('success', $response->json()['status'], $response->getContent());

        return $response->json()['html'];
    }

    private function itemIds($html)
    {
        preg_match_all('#data-conv_id="(\d+)"#', $html, $matches);

        return array_map('intval', $matches[1]);
    }

    private function itemClasses($html, $conversation_id)
    {
        $this->assertEquals(1, preg_match('#<li class="([^"]*)" data-conv_id="'.$conversation_id.'"#', $html, $m));

        return preg_split('#\s+#', trim($m[1]));
    }

    public function testCurrentConversationBeyondFirstPageIsAddedAfterIt()
    {
        $current = end($this->conversations);
        $html = $this->convList($current->id);

        $first_page = array_map(function ($c) {
            return $c->id;
        }, array_slice($this->conversations, 0, Conversation::CONV_LIST_SIZE));
        $this->assertEquals(array_merge($first_page, [$current->id]), $this->itemIds($html));

        $classes = $this->itemClasses($html, $current->id);
        $this->assertContains('active', $classes);
        $this->assertContains('conv-list-pinned', $classes);
        $this->assertStringContainsString('chats-load-more', $html);
    }

    public function testCurrentConversationOnFirstPageIsNotAddedAgain()
    {
        $current = $this->conversations[3];
        $html = $this->convList($current->id);

        $this->assertCount(Conversation::CONV_LIST_SIZE, $this->itemIds($html));
        $this->assertContains('active', $this->itemClasses($html, $current->id));
        $this->assertStringNotContainsString('conv-list-pinned', $html);
    }

    public function testLoadMoreDoesNotAddTheCurrentConversation()
    {
        $current = end($this->conversations);
        $html = $this->convList($current->id, Conversation::CONV_LIST_SIZE);

        $this->assertCount(5, $this->itemIds($html));
        $this->assertContains('active', $this->itemClasses($html, $current->id));
        $this->assertStringNotContainsString('conv-list-pinned', $html);
    }

    public function testConversationOutsideTheFolderIsNotAdded()
    {
        $other_mailbox = factory(Mailbox::class)->create();
        $other_folder = $other_mailbox->folders()->where('type', Folder::TYPE_UNASSIGNED)->first();
        $other = factory(Conversation::class)->create([
            'mailbox_id' => $other_mailbox->id,
            'folder_id'  => $other_folder->id,
            'user_id'    => null,
            'status'     => Conversation::STATUS_ACTIVE,
            'state'      => Conversation::STATE_PUBLISHED,
        ]);

        $html = $this->convList($other->id);

        $this->assertNotContains($other->id, $this->itemIds($html));
        $this->assertCount(Conversation::CONV_LIST_SIZE, $this->itemIds($html));
    }

    public function testConversationTheUserCannotSeeIsNotAdded()
    {
        $limited_user = factory(User::class)->create([
            'role'        => User::ROLE_USER,
            'permissions' => [User::PERM_ONLY_ASSIGNED_TICKETS => true],
        ]);
        $this->mailbox->users()->sync([$this->admin->id, $limited_user->id]);
        foreach ($this->conversations as $conversation) {
            $conversation->user_id = $limited_user->id;
            $conversation->save();
        }
        // The oldest conversation of the folder, assigned to someone else.
        $other = factory(Conversation::class)->create([
            'mailbox_id'    => $this->mailbox->id,
            'folder_id'     => $this->folder->id,
            'user_id'       => $this->admin->id,
            'status'        => Conversation::STATUS_ACTIVE,
            'state'         => Conversation::STATE_PUBLISHED,
            'last_reply_at' => now()->subDays(1),
        ]);

        $html = $this->convList($other->id, 0, $limited_user);
        $this->assertNotContains($other->id, $this->itemIds($html));
        $this->assertCount(Conversation::CONV_LIST_SIZE, $this->itemIds($html));

        // The admin sees it, so it is added for them.
        $this->assertContains($other->id, $this->itemIds($this->convList($other->id)));
    }
}
