<?php

namespace Tests\Feature;

use App\Conversation;
use App\Folder;
use App\Mailbox;
use App\User;
use Tests\TestCase;

class ConversationMergeTest extends TestCase
{
    private $admin;
    private $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        $this->mailbox = factory(Mailbox::class)->create();
        $this->mailbox->users()->sync([$this->admin->id]);
    }

    private function conv($status, $last_reply_at)
    {
        $conv = factory(Conversation::class)->create([
            'mailbox_id'         => $this->mailbox->id,
            'status'             => $status,
            'state'              => Conversation::STATE_PUBLISHED,
            'user_id'            => null,
            'created_by_user_id' => $this->admin->id,
            'last_reply_at'      => $last_reply_at,
        ]);
        $conv->updateFolder();
        $conv->save();

        return $conv;
    }

    private function folderId($type)
    {
        return Folder::where('mailbox_id', $this->mailbox->id)->where('type', $type)->value('id');
    }

    public function testMergeConversations()
    {
        // An active conversation merged into a closed one reactivates it.
        $target = $this->conv(Conversation::STATUS_CLOSED, '2026-01-01 10:00:00');
        $second = $this->conv(Conversation::STATUS_ACTIVE, '2026-02-01 10:00:00');
        $this->assertEquals($this->folderId(Folder::TYPE_CLOSED), $target->folder_id);

        $this->assertTrue($target->mergeConversations($second, $this->admin));

        $target = Conversation::find($target->id);
        $this->assertEquals(Conversation::STATUS_ACTIVE, $target->status);
        $this->assertEquals($this->folderId(Folder::TYPE_UNASSIGNED), $target->folder_id);
        $this->assertEquals('2026-02-01 10:00:00', $target->last_reply_at->format('Y-m-d H:i:s'));

        // Null last_reply_at falls back to created_at.
        $target = $this->conv(Conversation::STATUS_PENDING, null);
        $second = $this->conv(Conversation::STATUS_ACTIVE, null);
        Conversation::where('id', $target->id)->update(['created_at' => '2026-01-01 10:00:00']);
        Conversation::where('id', $second->id)->update(['created_at' => '2026-02-01 10:00:00']);

        $this->assertTrue(Conversation::find($target->id)->mergeConversations(Conversation::find($second->id), $this->admin));

        $target = Conversation::find($target->id);
        $this->assertEquals(Conversation::STATUS_ACTIVE, $target->status);
        $this->assertEquals('2026-02-01 10:00:00', $target->last_reply_at->format('Y-m-d H:i:s'));

        // An older closed or spam conversation changes nothing.
        foreach ([Conversation::STATUS_CLOSED, Conversation::STATUS_SPAM] as $status) {
            $target = $this->conv(Conversation::STATUS_CLOSED, '2026-02-01 10:00:00');
            $second = $this->conv($status, '2026-01-01 10:00:00');
            $folder_id = $target->folder_id;

            $this->assertTrue($target->mergeConversations($second, $this->admin));

            $target = Conversation::find($target->id);
            $this->assertEquals(Conversation::STATUS_CLOSED, $target->status);
            $this->assertEquals($folder_id, $target->folder_id);
            $this->assertEquals('2026-02-01 10:00:00', $target->last_reply_at->format('Y-m-d H:i:s'));
        }
    }
}
