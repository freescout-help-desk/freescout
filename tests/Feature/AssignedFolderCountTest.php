<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Mailbox;
use App\User;
use Tests\TestCase;

class AssignedFolderCountTest extends TestCase
{
    /**
     * Active count of the Assigned folder must exclude only the current user's conversations.
     */
    public function testActiveCountExcludesOnlyCurrentUsersConversations()
    {
        $mailbox = factory(Mailbox::class)->create();
        $users = factory(User::class, 2)->create(['role' => User::ROLE_USER]);
        $mailbox->users()->sync($users->pluck('id'));
        $mailbox->syncPersonalFolders();

        $folder = $mailbox->folders()->where('type', Folder::TYPE_ASSIGNED)->first();
        foreach ([2, 3] as $i => $count) {
            factory(Conversation::class, $count)->create([
                'mailbox_id'         => $mailbox->id,
                'folder_id'          => $folder->id,
                'user_id'            => $users[$i]->id,
                'created_by_user_id' => $users[$i]->id,
                'status'             => Conversation::STATUS_ACTIVE,
            ]);
        }
        $mailbox->updateFoldersCounters();
        $folder = $folder->fresh();

        $this->actingAs($users[0]);
        $this->assertEquals(3, $folder->getActiveCount());

        $this->actingAs($users[1]);
        $this->assertEquals(2, $folder->getActiveCount());
    }
}
