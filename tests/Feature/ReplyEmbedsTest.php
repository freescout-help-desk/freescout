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
        // Error messages are checked in English, whatever APP_LOCALE is.
        config(['app.locale' => 'en']);
        app()->setLocale('en');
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

    private function upload($embedded = true, $file_name = 'screen.png')
    {
        return Attachment::create($file_name, 'image/png', Attachment::TYPE_IMAGE, 'data', null, $embedded, null, $this->user->id);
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

    private function forwardsExcept(array $known_ids)
    {
        return Conversation::where('mailbox_id', $this->conversation->mailbox_id)
            ->whereNotIn('id', array_merge([$this->conversation->id], $known_ids))->get();
    }

    // Other jobs can be queued before sending fails: with
    // APP_UPDATE_FOLDER_COUNTERS_IN_BACKGROUND folder counters are updated by a job.
    private function assertNoSendingQueued()
    {
        \Queue::assertNotPushed(\App\Jobs\SendReplyToCustomer::class);
        \Queue::assertNotPushed(\App\Jobs\SendNotificationToUsers::class);
        // Delayed events which send the message. Modules queue TriggerAction jobs
        // of their own, for example when a thread is created.
        $sending = \Queue::pushed(\App\Jobs\TriggerAction::class)->pluck('action')->intersect([
            'conversation.user_replied',
            'conversation.created_by_user',
            'conversation.user_forwarded',
            'chat_conversation.send_reply',
        ]);
        $this->assertSame([], $sending->values()->all());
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

    public function testReplyKeepsCopyOfAttachmentOfAnotherUser()
    {
        $owner = factory(User::class)->create();
        $original = $this->upload(false);
        $original->user_id = $owner->id;
        $original->save();

        $this->actingAs($this->user);
        $copy = $original->duplicate();
        $this->submit('send_reply', 'Hello', [$copy]);

        $thread = $this->conversation->threads()->firstOrFail();
        $this->assertTrue((bool)$thread->has_attachments);
        $this->assertEquals([$copy->id], $thread->attachments()->pluck('id')->all());
        $this->assertEquals($owner->id, $original->fresh()->user_id);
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
        $second = $notes[1]->getForwardChildConversation();
        $second_thread = $second->threads()->firstOrFail();
        $abandoned_copies = [
            $second_thread->embeds()->firstOrFail(),
            $second_thread->attachments()->firstOrFail(),
            $notes[1]->embeds()->firstOrFail(),
        ];
        $this->get(route('conversations.undo', ['thread_id' => $notes[0]->id, 'token' => csrf_token()]))
            ->assertStatus(302);

        $draft = $notes[0]->fresh();
        $this->assertTrue($draft->isDraft());
        $this->assertNull($first->fresh());
        $this->assertRemoved($abandoned);
        // Undo cancels the forward for all recipients.
        $this->assertNull($second->fresh());
        $this->assertNull($notes[1]->fresh());
        foreach ($abandoned_copies as $copy) {
            $this->assertRemoved($copy);
        }
        $this->assertEquals(['one@example.org', 'two@example.org'], $draft->getToArray());
        $image = $this->assertAccessibleImage($draft);
        $this->assertTrue((bool)$draft->has_attachments);
        $this->assertEquals($draft->id, $file->fresh()->thread_id);
        $this->assertTrue($file->fileExists());

        $this->submit('discard_draft', '', [], ['thread_id' => $draft->id]);
        $this->assertRemoved($image);
        $this->assertRemoved($file);
    }

    public function testFetchedMessagesOwnTheirBase64Images()
    {
        $this->actingAs($this->user);
        $mailbox = $this->conversation->mailbox;
        $body = 'Hello<img src="data:image/png;base64,cGFzdGVk">';
        $inserted = [];
        Thread::created(function ($thread) use (&$inserted) {
            $inserted[$thread->id] = $thread->fresh()->body;
        });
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
            $this->assertSame($thread->fresh()->body, $inserted[$thread->id]);
            $this->assertSame('Hello<img src="'.$image->url().'">', $thread->fresh()->body);
        }
        $this->assertNull($incoming->embeds()->firstOrFail()->user_id);
        $this->assertEquals($this->user->id, $reply->embeds()->firstOrFail()->user_id);
    }

    public function testFailedThreadInsertCleansUpFetchedImages()
    {
        $upload = $this->upload();
        $mailbox = $this->conversation->mailbox;
        $message_id = uniqid().'@example.org';
        $fetch = new FetchEmails();
        $fetch->saveCustomerThread(
            $mailbox, $message_id, null, $this->conversation->customer_email,
            [$mailbox->email], [], [], 'Test', 'Original', [], '', now()
        );

        try {
            $fetch->saveCustomerThread(
                $mailbox, $message_id, null, $this->conversation->customer_email,
                [$mailbox->email], [], [], 'Test', '<img src="data:image/png;base64,cGFzdGVk">', [], '', now()
            );
            $this->fail('Expected duplicate message ID to be rejected');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('message_id', $e->getMessage());
        }

        $this->assertSame([$upload->getStorageFilePath()], Attachment::getDisk()->allFiles(Attachment::DIRECTORY));
        $this->assertSame('Original', Thread::where('message_id', $message_id)->firstOrFail()->body);
    }

    public function testFetchedMessageIsKeptWhenAnInlineImageCanNotBeSaved()
    {
        $mailbox = $this->conversation->mailbox;
        $body = '<img src="data:image/png;base64,Zmlyc3Q="><img src="data:image/png;base64,c2Vjb25k">';
        $count = 0;
        // The first image is saved, saving the second one fails.
        Attachment::creating(function () use (&$count) {
            if (++$count == 2) {
                throw new \RuntimeException('Disk is full');
            }
        });

        $thread = (new FetchEmails())->saveCustomerThread(
            $mailbox, uniqid().'@example.org', null, $this->conversation->customer_email,
            [$mailbox->email], [], [], 'Test', $body, [], '', now()
        );

        $this->assertSame($body, $thread->fresh()->body);
        $this->assertEquals(1, $thread->conversation->fresh()->threads_count);
        $this->assertSame(0, $thread->embeds()->count());
        $this->assertSame([], Attachment::getDisk()->allFiles(Attachment::DIRECTORY));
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

    public function testNewConversationsDoNotShareImages()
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

        // Separate conversations use their own inline images.
        $image = $this->upload();
        $this->submit('send_reply', 'Hello<img src="'.e($image->url()).'">', [$image], [
            'conversation_id' => null,
            'is_create' => 1,
            'multiple_conversations' => 1,
            'subject' => 'Inline image',
            'status' => Conversation::STATUS_ACTIVE,
            'priority' => Conversation::getPriorityDefault(),
            'to' => ['third@example.org', 'fourth@example.org'],
        ]);

        Attachment::deleteByIds([$image->id]);
        $copy = Conversation::where('mailbox_id', $this->conversation->mailbox_id)
            ->where('customer_email', 'fourth@example.org')->firstOrFail();
        $thread = $copy->threads()->firstOrFail();
        $embed = $thread->embeds()->firstOrFail();
        $this->assertTrue($embed->fileExists());
        $this->assertSame('Hello<img src="'.e($embed->url()).'">', $thread->body);
    }

    // Copying fails after the given number of copies have been made.
    private function failCopying($after)
    {
        Attachment::creating(function () use (&$after) {
            if ($after-- == 0) {
                throw new \RuntimeException('Disk is full');
            }
        });
    }

    private function assertNothingSent(array $files)
    {
        $this->assertCount(0, $this->forwardsExcept([]));
        $this->assertSame(0, $this->conversation->threads()->count());
        $this->assertNoSendingQueued();
        $paths = [];
        foreach ($files as $file) {
            $paths[] = $file->getStorageFilePath();
        }
        $this->assertEquals($paths, Attachment::getDisk()->allFiles(Attachment::DIRECTORY));
        $this->assertSame(count($files), Attachment::where('user_id', $this->user->id)->count());
    }

    public function testForwardIsNotSentWhenAnAttachmentCanNotBeCopied()
    {
        $file = $this->upload(false);
        // The copy for the second recipient succeeds, the one for the third fails.
        $this->failCopying(1);
        $response = $this->submit('send_reply', 'Hello', [$file], [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org', 'three@example.org'],
        ], 'error');

        $this->assertStringContainsString('Could not copy attachments', $response['msg']);
        $this->assertNothingSent([$file]);
    }

    public function testSeparateConversationsAreNotSentWhenAnAttachmentCanNotBeCopied()
    {
        $file = $this->upload(false);
        $this->failCopying(1);
        $this->submit('send_reply', 'Hello', [$file], [
            'conversation_id' => null,
            'is_create' => 1,
            'multiple_conversations' => 1,
            'subject' => 'Test',
            'status' => Conversation::STATUS_ACTIVE,
            'priority' => Conversation::getPriorityDefault(),
            'to' => ['first@example.org', 'second@example.org', 'third@example.org'],
        ], 'error');

        $this->assertNothingSent([$file]);
    }

    public function testConversationForwardNeedsEveryAttachment()
    {
        $this->submit('send_reply', 'Hello', [$this->upload(false)]);
        $file = $this->conversation->threads()->firstOrFail()->attachments()->firstOrFail();
        $data = ['created_by_user_id' => $this->user->id];
        \Queue::fake();
        $this->failCopying(0);

        $this->assertFalse($this->conversation->forward($this->user, 'Hello', 'one@example.org', $data, true));
        $this->assertCount(0, $this->forwardsExcept([]));
        $this->assertSame(1, $this->conversation->threads()->count());
        $this->assertNoSendingQueued();
        $this->assertTrue($file->fileExists());

        Attachment::flushEventListeners();
        $this->conversation->forward($this->user, 'Hello', 'one@example.org', $data, true);
        $thread = $this->forwardsExcept([])->first()->threads()->firstOrFail();
        $this->assertTrue((bool)$thread->has_attachments);
        $this->assertEquals(1, $thread->attachments()->count());
    }

    public function testConversationForwardSkipsAttachmentsWithMissingFiles()
    {
        $lost = $this->upload(false, 'lost.png');
        $kept = $this->upload(false, 'kept.png');
        $this->submit('send_reply', 'Hello', [$lost, $kept]);
        \Storage::disk(Attachment::DISK)->delete($lost->fresh()->getStorageFilePath());

        $data = ['created_by_user_id' => $this->user->id];
        $this->assertNotFalse($this->conversation->forward($this->user, 'Hello', 'one@example.org', $data, true));

        $thread = $this->forwardsExcept([])->first()->threads()->firstOrFail();
        $this->assertTrue((bool)$thread->has_attachments);
        $this->assertEquals(['kept.png'], $thread->attachments()->pluck('file_name')->all());
    }

    // Attaching fails after the given number of copies have been attached.
    private function failAttaching($after)
    {
        Attachment::updating(function ($attachment) use (&$after) {
            if ($attachment->isDirty('thread_id') && $after-- == 0) {
                return false;
            }
        });
    }

    private function assertNotQueued($send, $error = 'Could not attach file')
    {
        \Queue::fake();
        $this->withoutExceptionHandling();
        try {
            $send();
            $this->fail('Expected sending to fail');
        } catch (\Exception $e) {
            $this->assertStringContainsString($error, $e->getMessage());
        }
        $this->assertNoSendingQueued();
    }

    public function testNothingIsQueuedWhenAForwardedCopyCanNotBeAttached()
    {
        $file = $this->upload(false);
        $this->failAttaching(1);
        $this->assertNotQueued(function () use ($file) {
            $this->submit('send_reply', 'Hello', [$file], [
                'subtype' => Thread::SUBTYPE_FORWARD,
                'to_email' => ['one@example.org', 'two@example.org', 'three@example.org'],
            ]);
        });
    }

    public function testNothingIsQueuedWhenASeparateCopyCanNotBeAttached()
    {
        $file = $this->upload(false);
        $this->failAttaching(1);
        $this->assertNotQueued(function () use ($file) {
            $this->submit('send_reply', 'Hello', [$file], [
                'conversation_id' => null,
                'is_create' => 1,
                'multiple_conversations' => 1,
                'subject' => 'Test',
                'status' => Conversation::STATUS_ACTIVE,
                'priority' => Conversation::getPriorityDefault(),
                'to' => ['first@example.org', 'second@example.org', 'third@example.org'],
            ]);
        });
    }

    public function testNothingIsQueuedWhenConversationForwardCanNotAttachACopy()
    {
        $this->submit('send_reply', 'Hello', [$this->upload(false)]);
        $this->failAttaching(0);
        $this->assertNotQueued(function () {
            $this->conversation->forward($this->user, 'Hello', 'one@example.org', ['created_by_user_id' => $this->user->id], true);
        });
    }

    public function testNothingIsQueuedWhenInlineImagesOfACopyCanNotBeUpdated()
    {
        $image = $this->upload();
        Thread::updating(function ($thread) {
            if ($thread->isDirty('body')) {
                return false;
            }
        });
        $this->assertNotQueued(function () use ($image) {
            $this->submit('send_reply', 'Hello<img src="'.$image->url().'">', [$image], [
                'subtype' => Thread::SUBTYPE_FORWARD,
                'to_email' => ['one@example.org', 'two@example.org'],
            ]);
        }, 'Could not update inline images');
    }

    private function assertRetryIsRejected($body, $file, $extra)
    {
        $this->failAttaching(1);
        $this->assertNotQueued(function () use ($body, $file, $extra) {
            $this->submit('send_reply', $body, [$file], $extra);
        });
        $count = Conversation::count();

        // Attaching works again, but the file belongs to the failed attempt.
        $response = $this->submit('send_reply', $body, [$file], $extra, 'error');

        $this->assertStringContainsString('Some attachments are no longer available', $response['msg']);
        $this->assertSame($count, Conversation::count());
        $this->assertNoSendingQueued();
        $this->assertTrue($file->fileExists());
    }

    public function testRetriedForwardIsNotSentWithoutItsAttachments()
    {
        $extra = [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org', 'three@example.org'],
        ];
        $this->assertRetryIsRejected('Hello', $this->upload(false), $extra);
        $image = $this->upload();
        $this->assertRetryIsRejected('Hello<img src="'.$image->url().'">', $image, $extra);
    }

    public function testRetriedSeparateConversationsAreNotSentWithoutTheirAttachments()
    {
        $this->assertRetryIsRejected('Hello', $this->upload(false), [
            'conversation_id' => null,
            'is_create' => 1,
            'multiple_conversations' => 1,
            'subject' => 'Test',
            'status' => Conversation::STATUS_ACTIVE,
            'priority' => Conversation::getPriorityDefault(),
            'to' => ['first@example.org', 'second@example.org', 'third@example.org'],
        ]);
    }

    public function testRetryIsSentWhenOnlyARemovedImageIsMissing()
    {
        $removed = $this->upload();
        $body = 'Hello<img src="data:image/png;base64,cGFzdGVk">';
        $extra = [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org'],
        ];
        $this->failAttaching(1);
        $this->assertNotQueued(function () use ($body, $removed, $extra) {
            $this->submit('send_reply', $body, [$removed], $extra);
        });
        // The failed attempt has deleted the image, its inputs are still in the form.
        $this->assertRemoved($removed);
        $failed_ids = $this->forwardsExcept([])->pluck('id')->all();

        $this->submit('send_reply', $body, [$removed], $extra);

        $forwards = $this->forwardsExcept($failed_ids);
        $this->assertCount(2, $forwards);
        foreach ($forwards as $forward) {
            $this->assertAccessibleImage($forward->threads()->firstOrFail());
        }
    }

    public function testForwardIgnoresInvalidAndRepeatedAttachmentIds()
    {
        $file = $this->upload(false);
        $removed = $this->upload();
        $ids = [encrypt($file->id), encrypt($file->id), encrypt($removed->id), 'invalid'];
        $extra = [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org'],
        ];
        $this->submit('send_reply', 'Hello', [], $extra + [
            'attachments_all' => $ids,
            'attachments' => $ids,
        ]);
        $forwards = $this->forwardsExcept([]);
        $this->assertCount(2, $forwards);
        foreach ($forwards as $forward) {
            $this->assertSame(1, $forward->threads()->firstOrFail()->all_attachments()->count());
        }

        // Without attachments.
        $this->submit('send_reply', 'Hello', [], $extra);
        $this->assertCount(4, $this->forwardsExcept([]));
    }

    public function testCopyIsRemovedWhenCopyingThrowsAnError()
    {
        // The path must not match a record left by another test.
        $file = $this->upload(false, uniqid().'.png');
        $this->actingAs($this->user);
        // The record and the file of the copy exist at this point.
        Attachment::updating(function () {
            throw new \Error('Broken');
        });

        $this->assertNull($file->duplicate());
        $this->assertNothingSent([$file]);
    }

    public function testCopiesAreRemovedIndependentlyWhenCopyingThrows()
    {
        $file = $this->upload(false);
        $broken = new class extends Attachment {
            public function duplicate($thread_id = null)
            {
                // Removing the first copy fails too.
                $fail = true;
                Attachment::retrieved(function () use (&$fail) {
                    if ($fail) {
                        $fail = false;
                        throw new \RuntimeException('Can not remove');
                    }
                });
                throw new \Error('Can not copy');
            }
        };
        $created = [];
        Attachment::created(function ($attachment) use (&$created) {
            $created[] = $attachment;
        });
        $log = '';
        \Log::listen(function ($message) use (&$log) {
            $log .= $message->message;
        });
        $this->actingAs($this->user);

        $this->assertNull(Attachment::duplicateSets([[$file, $file], [$broken]]));
        $this->assertCount(2, $created);
        $this->assertNotNull(Attachment::find($created[0]->id));
        $this->assertRemoved($created[1]);
        $this->assertTrue($file->fileExists());
        $this->assertStringContainsString('Can not copy', $log);
        $this->assertStringContainsString('Can not remove', $log);
    }

    public function testSkippedRecipientsDoNotGetCopies()
    {
        $customer = factory(Customer::class)->create();
        $customer->syncEmails(['second@example.org', 'same@example.org']);
        $file = $this->upload(false);
        $copies = 0;
        Attachment::created(function () use (&$copies) {
            $copies++;
        });
        $this->submit('send_reply', 'Hello', [$file], [
            'conversation_id' => null,
            'is_create' => 1,
            'multiple_conversations' => 1,
            'subject' => 'Test',
            'status' => Conversation::STATUS_ACTIVE,
            'priority' => Conversation::getPriorityDefault(),
            'to' => ['first@example.org', 'second@example.org', 'same@example.org', 'new@example.org', 'new@example.org'],
        ]);

        $this->assertSame(2, $copies);
        $sent = ['first@example.org', 'second@example.org', 'new@example.org'];
        $conversations = $this->forwardsExcept([])->sortBy('id');
        $this->assertSame($sent, $conversations->pluck('customer_email')->all());
        foreach ($conversations as $conversation) {
            $this->assertSame(1, $conversation->threads()->firstOrFail()->attachments()->count());
        }
        $queued = \Queue::pushed(\App\Jobs\SendReplyToCustomer::class)->map(function ($job) {
            return $job->conversation->customer_email;
        });
        $this->assertSame($sent, $queued->values()->all());
    }

    public function testForwards()
    {
        $image = $this->upload();
        // A forwarded copy can reuse the removed image's path if both files have the same name.
        $regular = $this->upload(false, 'regular.png');
        $draft = $this->submit('save_draft', 'Hello<img src="'.$image->url().'">', [$image, $regular]);
        $this->submit('send_reply', 'Hello', [$regular], [
            'thread_id' => $draft['thread_id'],
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['one@example.org', 'two@example.org'],
        ]);

        $this->assertRemoved($image);
        $forwards = $this->forwardsExcept([]);
        $this->assertCount(2, $forwards);
        foreach ($forwards as $forward) {
            $thread = $forward->threads()->firstOrFail();
            $this->assertFalse($thread->embeds()->exists());
            $this->assertEquals(1, $thread->attachments()->count());
        }

        // Forwarded copies use their own inline images.
        $image = $this->upload();
        $this->submit('send_reply', 'Hello<img src="'.$image->url().'">', [$image], [
            'subtype' => Thread::SUBTYPE_FORWARD,
            'to_email' => ['three@example.org', 'four@example.org'],
        ]);

        $new_forwards = $this->forwardsExcept($forwards->pluck('id')->all());
        $this->assertCount(2, $new_forwards);
        foreach ($new_forwards as $forward) {
            $thread = $forward->threads()->firstOrFail();
            $embed = $thread->embeds()->firstOrFail();
            $this->assertSame('Hello<img src="'.$embed->url().'">', $thread->body);
        }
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
