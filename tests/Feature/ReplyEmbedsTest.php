<?php

namespace Tests\Feature;

use App\Attachment;
use App\Console\Commands\FetchEmails;
use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\TestCase;

class ReplyEmbedsTest extends TestCase
{
    private $user;
    private $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        \Session::start();
        \Storage::fake(Attachment::DISK);
        \Queue::fake();
        $this->user = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        $mailbox = factory(Mailbox::class)->create();
        $mailbox->users()->sync([$this->user->id]);
        $customer = factory(Customer::class)->create();
        $customer->syncEmails(['customer@example.org']);
        $this->conversation = factory(Conversation::class)->create([
            'mailbox_id' => $mailbox->id,
            'customer_id' => $customer->id,
            'customer_email' => 'customer@example.org',
            'status' => Conversation::STATUS_ACTIVE,
            'type' => Conversation::TYPE_EMAIL,
        ]);
    }

    private function upload($embedded = true)
    {
        return Attachment::create('screen.png', 'image/png', Attachment::TYPE_IMAGE, 'data', null, $embedded, null, $this->user->id);
    }

    private function submit($action, $body, $files = [], $extra = [], $expected_status = 'success')
    {
        $data = [
            'action' => $action,
            'mailbox_id' => $this->conversation->mailbox_id,
            'conversation_id' => $this->conversation->id,
            'to' => [$this->conversation->customer_email],
            'body' => $body,
            '_token' => csrf_token(),
        ];
        foreach ($files as $file) {
            $id = encrypt($file->id);
            $data['attachments_all'][] = $id;
            $data['attachments'][] = $id;
            if ($file->embedded) {
                $data['embeds'][] = $id;
            }
        }
        $response = $this->actingAs($this->user)->post('/conversation/ajax', array_merge($data, $extra), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
        $response->assertStatus(200);
        $this->assertSame($expected_status, $response->json()['status'], $response->getContent());

        return $response->json();
    }

    private function assertRemoved($file)
    {
        $this->assertNull(Attachment::find($file->id));
        $this->assertFalse($file->fileExists());
    }

    public function testReplyKeepsOnlyReferencedImagesAndRegularAttachments()
    {
        $removed = $this->upload();
        $kept = $this->upload();
        $regular = $this->upload(false);
        $invalid = str_replace($removed->getToken(), 'wrong', $removed->url());
        $body = '<a href="'.$removed->url().'">Link</a><img src="'.$invalid.'">'
            .'<img data-src="'.$removed->url().'" src="'.e($kept->url()).'">';
        $this->submit('send_reply', $body, [$removed, $kept, $regular]);

        $this->assertRemoved($removed);
        $thread = $this->conversation->threads()->firstOrFail();
        $this->assertEquals([$kept->id], $thread->embeds()->pluck('id')->all());
        $this->assertEquals([$regular->id], $thread->attachments()->pluck('id')->all());
        $this->assertTrue($kept->fileExists());
    }

    public function testReopenedDraftWithoutAttachmentInputs()
    {
        $image = $this->upload();
        $draft = $this->submit('save_draft', 'Hello<img src="'.$image->url().'">', [$image]);
        $this->submit('send_reply', 'Hello', [], ['thread_id' => $draft['thread_id']]);
        $this->assertRemoved($image);
    }

    public function testPastedImageIsDeletedWithItsReply()
    {
        $this->submit('send_reply', 'Hello<img src="data:image/png;base64,cGFzdGVk">');

        $thread = $this->conversation->threads()->firstOrFail();
        $image = $thread->embeds()->firstOrFail();
        $this->assertSame('Hello<img src="'.$image->url().'">', $thread->body);
        $this->assertFalse((bool)$thread->has_attachments);
        $thread->deleteThread();
        $this->assertRemoved($image);
    }

    public function testRejectedReplyDoesNotLeavePastedImagesBehind()
    {
        config(['app.max_message_size' => 1]);
        $count_embeds = function () {
            return true;
        };
        \Eventy::addFilter('attachments.embedded.check_size', $count_embeds);
        $upload = $this->upload();
        try {
            $body = '<img src="data:image/png;base64,'.base64_encode(str_repeat('a', 1024*1024)).'">';
            $response = $this->submit('send_reply', $body, [], [], 'error');
        } finally {
            \Eventy::removeFilter('attachments.embedded.check_size', $count_embeds);
        }

        $this->assertStringContainsString('Message is too large', $response['msg']);
        $this->assertEquals([$upload->id], Attachment::where('user_id', $this->user->id)->pluck('id')->all());
        $this->assertSame([$upload->getStorageFilePath()], Attachment::getDisk()->allFiles(Attachment::DIRECTORY));
    }

    public function testForwardWithoutRecipientsDoesNotSavePastedImages()
    {
        $upload = $this->upload();
        $response = $this->submit('send_reply', '<img src="data:image/png;base64,cGFzdGVk">', [], [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => [],
        ], 'error');

        $this->assertSame('Please specify a recipient.', $response['msg']);
        $this->assertEquals([$upload->id], Attachment::where('user_id', $this->user->id)->pluck('id')->all());
        $this->assertSame([$upload->getStorageFilePath()], Attachment::getDisk()->allFiles(Attachment::DIRECTORY));
    }

    private function assertAccessibleImage($thread)
    {
        $image = $thread->embeds()->firstOrFail();
        $this->assertSame('Hello<img src="'.$image->url().'">', $thread->body);
        $this->assertTrue($image->fileExists());
        $this->get($image->url())->assertStatus(200);

        return $image;
    }

    public function testForwardCopiesPastedImagesAlongsideUploadedFiles()
    {
        $file = $this->upload(false);
        $this->submit('send_reply', 'Hello<img src="data:image/png;base64,cGFzdGVk">', [$file], [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org'],
        ]);

        $notes = $this->conversation->threads()->where('type', Thread::TYPE_NOTE)->orderBy('id')->get();
        $this->assertCount(2, $notes);
        $first = $notes[0]->getForwardChildConversation();
        $deleted = $this->assertAccessibleImage($first->threads()->firstOrFail());
        $this->submit('delete_conversation_forever', '', [], ['conversation_id' => $first->id]);
        $this->assertRemoved($deleted);
        $this->assertRemoved($file);

        foreach ($notes as $note) {
            $this->assertAccessibleImage($note->fresh());
            $this->assertFalse($note->attachments()->exists());
        }
        $remaining = $notes[1]->getForwardChildConversation()->threads()->firstOrFail();
        $this->assertAccessibleImage($remaining);
        $this->assertEquals(1, $remaining->attachments()->count());
    }

    public function testUndoForwardRestoresAttachmentsUntilDraftIsDiscarded()
    {
        $file = $this->upload(false);
        $this->submit('send_reply', 'Hello<img src="data:image/png;base64,cGFzdGVk">', [$file], [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org'],
        ]);
        $notes = $this->conversation->threads()->where('type', Thread::TYPE_NOTE)->orderBy('id')->get();
        $first = $notes[0]->getForwardChildConversation();
        $abandoned = $first->threads()->firstOrFail()->embeds()->firstOrFail();
        $this->get(route('conversations.undo', ['thread_id' => $notes[0]->id, 'token' => csrf_token()]))
            ->assertStatus(302);

        $draft = $notes[0]->fresh();
        $this->assertTrue($draft->isDraft());
        $this->assertNull($first->fresh());
        $this->assertRemoved($abandoned);
        $image = $this->assertAccessibleImage($draft);
        $this->assertTrue((bool)$draft->has_attachments);
        $this->assertEquals($draft->id, $file->fresh()->thread_id);
        $this->assertTrue($file->fileExists());

        $this->submit('discard_draft', '', [], ['thread_id' => $draft->id]);
        $this->assertRemoved($image);
        $this->assertRemoved($file);
        $remaining = $notes[1]->getForwardChildConversation()->threads()->firstOrFail();
        $this->assertAccessibleImage($remaining);
        $this->assertTrue($remaining->attachments()->firstOrFail()->fileExists());
    }

    public function testFetchedMessagesOwnTheirBase64Images()
    {
        $this->actingAs($this->user);
        $mailbox = $this->conversation->mailbox;
        $body = 'Hello<img src="data:image/png;base64,cGFzdGVk">';
        $fetch = new FetchEmails();
        $incoming = $fetch->saveCustomerThread(
            $mailbox, uniqid().'@example.org', null, $this->conversation->customer_email,
            [$mailbox->email], [], [], 'Test', $body, [], '', now()
        );
        $reply = $fetch->saveUserThread(
            $mailbox, uniqid().'@example.org', $incoming, $this->user, $this->user->email,
            [$mailbox->email], [], [], $body, [], '', now()
        );

        foreach ([$incoming, $reply] as $thread) {
            $image = $thread->embeds()->firstOrFail();
            $this->assertSame('Hello<img src="'.$image->url().'">', $thread->fresh()->body);
        }
        $this->assertNull($incoming->embeds()->firstOrFail()->user_id);
        $this->assertEquals($this->user->id, $reply->embeds()->firstOrFail()->user_id);
    }

    public function testReopenedDraftReplacesAnImageWithoutTouchingOtherUploads()
    {
        $old = $this->upload();
        $draft = $this->submit('save_draft', 'Hello<img src="'.$old->url().'">', [$old]);
        $new = $this->upload();
        $unsubmitted = $this->upload();
        $other = $this->upload();
        $other->user_id = factory(User::class)->create()->id;
        $other->save();

        $this->submit('send_reply', 'Hello<img src="'.$new->url().'">', [$new, $other], [
            'thread_id' => $draft['thread_id'],
        ]);

        $this->assertRemoved($old);
        $thread = Thread::findOrFail($draft['thread_id']);
        $this->assertEquals([$new->id], $thread->embeds()->pluck('id')->all());
        $this->assertNull($unsubmitted->fresh()->thread_id);
        $this->assertNull($other->fresh()->thread_id);
    }

    public function testAutosaveAllowsUndoAndDiscardCleansUpHiddenImages()
    {
        $image = $this->upload();
        $body = 'Hello<img src="'.$image->url().'">';
        $draft = $this->submit('save_draft', $body.$body, [$image]);
        $extra = ['thread_id' => $draft['thread_id']];
        $thread = Thread::findOrFail($draft['thread_id']);

        $this->submit('save_draft', $body, [], $extra);
        $this->assertTrue($thread->embeds()->exists());
        $this->submit('save_draft', 'Hello', [], $extra);
        $this->assertFalse($thread->embeds()->exists());
        $this->assertFalse($thread->all_attachments()->exists());
        $this->assertTrue($image->fileExists());

        $this->submit('save_draft', $body, [], $extra);
        $this->assertEquals([$image->id], $thread->embeds()->pluck('id')->all());
        $this->assertTrue($image->fileExists());
        $this->submit('save_draft', 'Hello', [], $extra);
        $this->submit('discard_draft', '', [], $extra);
        $this->assertRemoved($image);
    }

    public function testNewConversationDoesNotCopyRemovedImagesToOtherRecipients()
    {
        $image = $this->upload();
        $this->submit('send_reply', 'Hello', [$image], [
            'conversation_id' => null,
            'is_create' => 1,
            'multiple_conversations' => 1,
            'subject' => 'Test',
            'status' => Conversation::STATUS_ACTIVE,
            'priority' => Conversation::getPriorityDefault(),
            'to' => ['first@example.org', 'second@example.org'],
        ]);

        $this->assertRemoved($image);
        $copies = Conversation::where('mailbox_id', $this->conversation->mailbox_id)->where('subject', 'Test')->get();
        $this->assertCount(2, $copies);
        foreach ($copies as $copy) {
            $this->assertFalse($copy->threads()->firstOrFail()->all_attachments()->exists());
        }
    }

    public function testSeparateConversationsUseTheirOwnInlineImages()
    {
        $image = $this->upload();
        $this->submit('send_reply', 'Hello<img src="'.e($image->url()).'">', [$image], [
            'conversation_id' => null,
            'is_create' => 1,
            'multiple_conversations' => 1,
            'subject' => 'Inline image',
            'status' => Conversation::STATUS_ACTIVE,
            'priority' => Conversation::getPriorityDefault(),
            'to' => ['first@example.org', 'second@example.org'],
        ]);

        Attachment::deleteByIds([$image->id]);
        $copy = Conversation::where('mailbox_id', $this->conversation->mailbox_id)
            ->where('customer_email', 'second@example.org')->firstOrFail();
        $thread = $copy->threads()->firstOrFail();
        $embed = $thread->embeds()->firstOrFail();
        $this->assertTrue($embed->fileExists());
        $this->assertSame('Hello<img src="'.e($embed->url()).'">', $thread->body);
    }

    public function testForwardedCopiesUseTheirOwnInlineImages()
    {
        $image = $this->upload();
        $this->submit('send_reply', 'Hello<img src="'.$image->url().'">', [$image], [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org'],
        ]);

        $forwards = Conversation::where('mailbox_id', $this->conversation->mailbox_id)
            ->where('id', '!=', $this->conversation->id)->get();
        $this->assertCount(2, $forwards);
        foreach ($forwards as $forward) {
            $thread = $forward->threads()->firstOrFail();
            $embed = $thread->embeds()->firstOrFail();
            $this->assertSame('Hello<img src="'.$embed->url().'">', $thread->body);
        }
    }

    public function testForwardFromReopenedDraftKeepsOnlyTheRegularAttachment()
    {
        $image = $this->upload();
        $regular = $this->upload(false);
        $draft = $this->submit('save_draft', 'Hello<img src="'.$image->url().'">', [$image, $regular]);
        $this->submit('send_reply', 'Hello', [$regular], [
            'thread_id' => $draft['thread_id'],
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org'],
        ]);

        $this->assertRemoved($image);
        $forwards = Conversation::where('mailbox_id', $this->conversation->mailbox_id)
            ->where('id', '!=', $this->conversation->id)->get();
        $this->assertCount(2, $forwards);
        foreach ($forwards as $forward) {
            $thread = $forward->threads()->firstOrFail();
            $this->assertFalse($thread->embeds()->exists());
            $this->assertEquals(1, $thread->attachments()->count());
        }
    }

    public function testUnrelatedUploadsAreLeftAlone()
    {
        $other = $this->upload();
        $other->user_id = factory(User::class)->create()->id;
        $other->save();
        $existing = $this->upload();
        $draft = $this->submit('save_draft', 'Draft<img src="'.$existing->url().'">', [$existing]);
        $this->submit('send_reply', 'Hello', [$other, $existing]);

        $this->assertNull($other->fresh()->thread_id);
        $this->assertEquals($draft['thread_id'], $existing->fresh()->thread_id);
        $this->assertTrue($other->fileExists());
        $this->assertTrue($existing->fileExists());
    }

    public function testUndoBeforeSendingRestoresAnImageRemovedBeforeFirstAutosave()
    {
        $image = $this->upload();
        $draft = $this->submit('save_draft', 'Hello', [$image]);
        $thread = Thread::findOrFail($draft['thread_id']);
        $this->assertFalse($thread->all_attachments()->exists());
        $this->assertTrue($image->fileExists());
        $this->submit('send_reply', 'Hello<img src="'.$image->url().'">', [], ['thread_id' => $thread->id]);
        $this->assertEquals([$image->id], $thread->embeds()->pluck('id')->all());
        $this->assertTrue($image->fileExists());
    }

    public function testSendingAfterAutosaveDeletesHiddenImagesAndRemovedRegularFiles()
    {
        $image = $this->upload();
        $regular = $this->upload(false);
        $draft = $this->submit('save_draft', 'Hello', [$image, $regular]);
        $this->assertTrue($image->fileExists());
        $this->submit('send_reply', 'Hello', [], [
            'thread_id' => $draft['thread_id'],
            'attachments_all' => [encrypt($regular->id)],
        ]);
        $this->assertRemoved($image);
        $this->assertRemoved($regular);
    }
}
