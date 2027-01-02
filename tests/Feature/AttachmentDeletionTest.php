<?php

namespace Tests\Feature;

use App\Attachment;
use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\TestCase;

class AttachmentDeletionTest extends TestCase
{
    public function testDeletingAttachmentsAcrossThreadsUpdatesFlags()
    {
        \Storage::fake(Attachment::DISK);
        $conversation = factory(Conversation::class)->create([
            'mailbox_id' => factory(Mailbox::class)->create()->id,
            'created_by_user_id' => factory(User::class)->create()->id,
            'has_attachments' => true,
        ]);
        $threads = factory(Thread::class, 2)->create([
            'conversation_id' => $conversation->id,
            'has_attachments' => true,
        ]);
        $files = [];
        foreach ($threads as $thread) {
            $files[] = Attachment::create('one.txt', 'text/plain', Attachment::TYPE_TEXT, 'one', null, false, $thread->id);
            $files[] = Attachment::create('two.txt', 'text/plain', Attachment::TYPE_TEXT, 'two', null, false, $thread->id);
        }

        Attachment::deleteAttachments([$files[0]]);

        $this->assertEquals(1, $threads[0]->fresh()->has_attachments);
        $this->assertEquals(1, $conversation->fresh()->has_attachments);

        Attachment::deleteAttachments(collect([$files[1], $files[2], $files[3]]));

        foreach ($threads as $thread) {
            $this->assertEquals(0, $thread->fresh()->has_attachments);
        }
        $this->assertEquals(0, $conversation->fresh()->has_attachments);
    }
}
