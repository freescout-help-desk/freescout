<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Mailbox;
use App\User;
use Tests\TestCase;

class ConversationNearbyTest extends TestCase
{
    protected $mailbox;
    protected $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mailbox = factory(Mailbox::class)->create();
        $this->user = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        $this->mailbox->users()->sync([$this->user->id]);
        $this->mailbox->syncPersonalFolders();
        $this->actingAs($this->user);
    }

    /**
     * Equal and empty dates, for example after closing in bulk.
     */
    public function testArrowsFollowListWithEqualAndEmptyDates()
    {
        $folder = $this->getFolder(Folder::TYPE_CLOSED);
        foreach ([null, '2026-01-02 10:00:00', '2026-01-02 10:00:00', null, '2026-01-01 10:00:00'] as $date) {
            $this->createConversation($folder, ['status' => Conversation::STATUS_CLOSED, 'closed_at' => $date]);
        }

        $this->assertArrowsFollowList($folder, 5);
        request()->merge(['sorting' => ['sort_by' => 'date', 'order' => 'asc']]);
        $this->assertArrowsFollowList($folder, 5);
    }

    /**
     * Sorting by several fields.
     */
    public function testArrowsFollowListWithSeveralSortingFields()
    {
        $folder = $this->getFolder(Folder::TYPE_UNASSIGNED);
        foreach ([Conversation::STATUS_PENDING, Conversation::STATUS_ACTIVE] as $status) {
            foreach ([null, '2026-01-01 10:00:00', '2026-01-03 10:00:00'] as $date) {
                $this->createConversation($folder, ['status' => $status, 'last_reply_at' => $date]);
            }
        }

        $this->assertArrowsFollowList($folder, 6);
    }

    /**
     * Drafts folder is joined via conversation_folder table.
     */
    public function testArrowsFollowListInIndirectFolder()
    {
        $folder = $this->getFolder(Folder::TYPE_DRAFTS);
        foreach (range(1, 3) as $i) {
            $conversation = $this->createConversation($folder, ['updated_at' => '2026-01-01 10:00:00']);
            \DB::table('conversation_folder')->insert(['folder_id' => $folder->id, 'conversation_id' => $conversation->id]);
        }

        $this->assertArrowsFollowList($folder, 3);
    }

    /**
     * queryAddOrderBy() must not prevent modules from adding their own ordering after it.
     */
    public function testQueryAddOrderByDoesNotOrderById()
    {
        $folder = $this->getFolder(Folder::TYPE_CLOSED);
        $query = $folder->queryAddOrderBy(Conversation::query());

        $this->assertNotContains('conversations.id', array_column($query->getQuery()->orders, 'column'));
    }

    /**
     * Modules may change the query via folder.conversations_query filter.
     */
    public function testModifiedQueryIsNotOrderedById()
    {
        $folder = $this->getFolder(Folder::TYPE_CLOSED);

        $this->assertTrue(Folder::canOrderById($folder->conversations()));
        $this->assertFalse(Folder::canOrderById(Conversation::query()->groupBy('status')));
        $this->assertFalse(Folder::canOrderById(Conversation::query()->union(Conversation::query())));
        $this->assertFalse(Folder::canOrderById(Conversation::query()->from('conversations as c')));
        $this->assertFalse(Folder::canOrderById(Conversation::query()->select('status')->distinct()));

        \Eventy::addFilter('folder.conversations_query', function ($query) {
            return $query->select('conversations.status')->groupBy('conversations.status', 'conversations.closed_at');
        }, 20, 3);

        $this->createConversation($folder, ['status' => Conversation::STATUS_CLOSED]);
        $query = Conversation::getQueryByFolder($folder, $this->user->id);

        $this->assertCount(1, $folder->queryAddOrderBy($query, true)->get());
    }

    protected function getFolder($type)
    {
        return $this->mailbox->folders()->where('type', $type)->first();
    }

    protected function createConversation($folder, $attributes)
    {
        return factory(Conversation::class)->create($attributes + [
            'mailbox_id'         => $this->mailbox->id,
            'folder_id'          => $folder->id,
            'user_id'            => null,
            'created_by_user_id' => $this->user->id,
            'state'              => Conversation::STATE_PUBLISHED,
        ]);
    }

    /**
     * Going through the arrows must visit conversations in the same order as in the list.
     */
    protected function assertArrowsFollowList($folder, $count)
    {
        $query = Conversation::getQueryByFolder($folder, $this->user->id);
        $ids = $folder->queryAddOrderBy($query, true)->pluck('id')->all();
        $this->assertCount($count, $ids);

        foreach (['next' => $ids, 'prev' => array_reverse($ids)] as $mode => $expected) {
            $conversation = Conversation::find($expected[0]);
            $visited = [$conversation->id];
            // Limited number of steps to not loop forever.
            for ($i = 1; $i < $count && $conversation; $i++) {
                $conversation = $conversation->getNearby($mode, $folder->id);
                $visited[] = $conversation->id ?? null;
            }
            $this->assertSame($expected, $visited, $mode);
            $this->assertNull($conversation->getNearby($mode, $folder->id), $mode);
        }
    }
}
