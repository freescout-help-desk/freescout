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
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

class FetchDuplicateAttachmentsTest extends TestCase
{
    public function testCustomerFilesSurviveDiscardingDraftsAndDeletingNotes()
    {
        \Storage::fake(Attachment::DISK);
        \Queue::fake();
        $customer = Customer::create('incoming-'.uniqid().'@example.org');
        $conversation = factory(Conversation::class)->create([
            'mailbox_id' => factory(Mailbox::class)->create()->id,
            'created_by_user_id' => factory(User::class)->create()->id,
            'customer_id' => $customer->id,
            'customer_email' => $customer->getMainEmail(),
            'type' => Conversation::TYPE_EMAIL,
        ]);
        $params = [
            'conversation_id' => $conversation->id,
            'customer_id' => $customer->id,
            'to' => $conversation->customer_email,
        ];
        $draft = factory(Thread::class)->create($params + [
            'type' => Thread::TYPE_MESSAGE,
            'state' => Thread::STATE_DRAFT,
        ]);
        $note = factory(Thread::class)->create($params + ['type' => Thread::TYPE_NOTE]);
        $sent = factory(Thread::class)->create($params + ['type' => Thread::TYPE_MESSAGE]);

        Attachment::create('draft.pdf', 'application/pdf', Attachment::TYPE_APPLICATION, 'draft', null, false, $draft->id);
        Attachment::create('note.pdf', 'application/pdf', Attachment::TYPE_APPLICATION, 'notes', null, false, $note->id);
        Attachment::create('sent.pdf', 'application/pdf', Attachment::TYPE_APPLICATION, 'prior', null, false, $sent->id);

        // A draft can be published just before its removed images are deleted.
        $removed = Attachment::create('image.png', 'image/png', Attachment::TYPE_IMAGE, 'image', null, true, $sent->id);
        $removed->removed_from_draft = true;
        $removed->save();

        new ClientManager(config('imap'));
        $incoming = [];
        // All four files have the same size, so each is a possible duplicate.
        foreach (['draft', 'notes', 'image', 'prior'] as $content) {
            $message = Message::fromString(
                "Content-Type: application/pdf\r\nContent-Disposition: attachment; filename=copy.pdf\r\n\r\n".$content
            );
            $incoming[] = $message->getAttachments()->first();
        }
        $fetch = new FetchEmails();
        $kept = $fetch->removeDuplicateAttachments($incoming, $conversation->id, '');
        $this->assertCount(3, $kept);

        $reply = factory(Thread::class)->create($params + ['type' => Thread::TYPE_CUSTOMER]);
        $fetch->saveAttachments($kept, $reply->id);
        $draft->deleteThread();
        $note->deleteThread();
        Attachment::deleteByIds([$removed->id]);

        $this->assertEqualsCanonicalizing(['draft', 'notes', 'image'], $reply->attachments->map(function ($file) {
            return $file->getFileContents();
        })->all());
    }

    public function testModuleCanCompareFilesWithoutReadingThem()
    {
        \Storage::fake(Attachment::DISK);
        \Queue::fake();
        $customer = Customer::create('incoming-'.uniqid().'@example.org');
        $conversation = factory(Conversation::class)->create([
            'mailbox_id' => factory(Mailbox::class)->create()->id,
            'created_by_user_id' => factory(User::class)->create()->id,
            'customer_id' => $customer->id,
            'customer_email' => $customer->getMainEmail(),
            'type' => Conversation::TYPE_EMAIL,
        ]);
        $sent = factory(Thread::class)->create([
            'conversation_id' => $conversation->id,
            'customer_id' => $customer->id,
            'to' => $conversation->customer_email,
            'type' => Thread::TYPE_MESSAGE,
        ]);
        $names = [];
        foreach (['same', 'diff', 'core'] as $content) {
            $attachment = Attachment::create($content.'.pdf', 'application/pdf', Attachment::TYPE_APPLICATION, $content, null, false, $sent->id);
            $names[$attachment->id] = $content;
            if ($content != 'core') {
                // The core can not find a duplicate without the file.
                Attachment::getDisk()->delete($attachment->getStorageFilePath());
            }
        }

        new ClientManager(config('imap'));
        $incoming = [];
        foreach (['same', 'diff', 'core'] as $content) {
            $message = Message::fromString(
                "Content-Type: application/pdf\r\nContent-Disposition: attachment; filename=copy.pdf\r\n\r\n".$content
            );
            $incoming[] = $message->getAttachments()->first();
        }

        $fetch = new FetchEmails();
        $kept = $fetch->removeDuplicateAttachments($incoming, $conversation->id, '');
        $this->assertSame(['same', 'diff'], $this->contents($kept));

        // Answers for two files, and leaves the third one to the core.
        $compare = function ($is_same, $attachment, $content) use ($names) {
            if ($names[$attachment->id] == 'core') {
                return $is_same;
            }

            return $names[$attachment->id] == 'same' && $content == 'same';
        };
        \Eventy::addFilter('fetch_emails.attachment_is_same', $compare, 20, 3);
        try {
            $kept = $fetch->removeDuplicateAttachments($incoming, $conversation->id, '');
            $this->assertSame(['diff'], $this->contents($kept));
        } finally {
            \Eventy::removeFilter('fetch_emails.attachment_is_same', $compare, 20);
        }

        // The answer of the module wins over the content.
        $never = function () {
            return false;
        };
        \Eventy::addFilter('fetch_emails.attachment_is_same', $never);
        try {
            $kept = $fetch->removeDuplicateAttachments($incoming, $conversation->id, '');
            $this->assertSame(['same', 'diff', 'core'], $this->contents($kept));
        } finally {
            \Eventy::removeFilter('fetch_emails.attachment_is_same', $never);
        }
    }

    private function contents($attachments)
    {
        return array_map(function ($attachment) {
            return (string)$attachment->getContent();
        }, $attachments);
    }
}
