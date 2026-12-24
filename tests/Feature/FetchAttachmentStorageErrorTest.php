<?php

namespace Tests\Feature;

use App\Attachment;
use App\Console\Commands\FetchEmails;
use App\Conversation;
use App\Customer;
use App\Events\CustomerCreatedConversation;
use App\Events\CustomerReplied;
use App\Events\UserReplied;
use App\Exceptions\AttachmentStorageException;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Tests\TestCase;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

/**
 * If an attachment can not be stored, nothing of the email must be saved.
 * https://github.com/freescout-help-desk/freescout/issues/5982
 */
class FetchAttachmentStorageErrorTest extends TestCase
{
    private $mailbox;
    private $user;
    private $customer;

    protected function setUp(): void
    {
        parent::setUp();

        \Storage::fake(Attachment::DISK);
        \Queue::fake();
        \Event::fake([CustomerCreatedConversation::class, CustomerReplied::class, UserReplied::class]);
        new ClientManager(config('imap'));

        $this->mailbox = factory(Mailbox::class)->create();
        $this->user = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
        $this->customer = Customer::create('customer-'.uniqid().'@example.org');
    }

    /**
     * The storage refuses files named broken.pdf.
     */
    private function breakStorage()
    {
        $driver = \Storage::disk(Attachment::DISK)->getDriver();
        \Storage::set(Attachment::DISK, new class($driver) extends FilesystemAdapter {
            public function put($path, $contents, $options = [])
            {
                return basename($path) == 'broken.pdf' ? false : parent::put($path, $contents, $options);
            }
        });
    }

    private function files(array $names)
    {
        return collect($names)->map(function ($name) {
            return Message::fromString(
                "Content-Type: application/pdf\r\nContent-Disposition: attachment; filename=".$name."\r\n\r\n".$name
            )->getAttachments()->first();
        });
    }

    private function saveCustomerThread($prev_thread, array $files, $body = 'Hello', $message_id = null)
    {
        $from = $this->customer->getMainEmail();

        return (new FetchEmails())->saveCustomerThread(
            $this->mailbox, $message_id ?: uniqid().'@example.org', $prev_thread, $from, [$this->mailbox->email], [], [], 'Subject', $body, $this->files($files), 'From: '.$from, null
        );
    }

    private function saveUserThread($prev_thread, array $files)
    {
        return (new FetchEmails())->saveUserThread(
            $this->mailbox, uniqid().'@example.org', $prev_thread, $this->user, $this->user->email, [$this->mailbox->email], [], [], 'Hello', $this->files($files), 'From: '.$this->user->email, null
        );
    }

    private function snapshot()
    {
        return [
            'conversations' => Conversation::where('mailbox_id', $this->mailbox->id)->get()->toArray(),
            'threads'       => Thread::where('customer_id', $this->customer->id)->pluck('id')->all(),
            'attachments'   => Attachment::pluck('id')->all(),
            'files'         => \Storage::disk(Attachment::DISK)->allFiles(''),
        ];
    }

    private function assertNothingSaved(\Closure $save)
    {
        $before = $this->snapshot();
        $error = null;

        try {
            $save();
        } catch (\Exception $e) {
            $error = $e;
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertInstanceOf(AttachmentStorageException::class, $error);
    }

    public function testNewConversationIsNotCreated()
    {
        $this->breakStorage();

        $this->assertNothingSaved(function () {
            // The first file is stored before the error occurs.
            $this->saveCustomerThread(null, ['good.pdf', 'broken.pdf']);
        });
        \Event::assertNotDispatched(CustomerCreatedConversation::class);
    }

    public function testRepliesAreNotAdded()
    {
        $thread = $this->saveCustomerThread(null, []);
        $conversation = $thread->conversation;
        $conversation->status = Conversation::STATUS_CLOSED;
        $conversation->save();
        $this->breakStorage();

        $this->assertNothingSaved(function () use ($thread) {
            $this->saveCustomerThread($thread->fresh(), ['good.pdf', 'broken.pdf']);
        });
        \Event::assertNotDispatched(CustomerReplied::class);

        $this->assertNothingSaved(function () use ($thread) {
            $this->saveUserThread($thread->fresh(), ['good.pdf', 'broken.pdf']);
        });
        \Event::assertNotDispatched(UserReplied::class);
    }

    public function testAttachmentsAreRemovedIfThreadIsNotSaved()
    {
        $body = '<img src="data:image/png;base64,'.base64_encode('image').'">';
        $message_id = uniqid().'@example.org';
        $this->saveCustomerThread(null, [], 'Hello', $message_id);
        $before = $this->snapshot();
        $error = null;

        try {
            // Message-ID is unique in the DB.
            $this->saveCustomerThread(null, ['good.pdf'], $body, $message_id);
        } catch (\Exception $e) {
            $error = $e;
        }

        $this->assertInstanceOf(QueryException::class, $error);
        $this->assertEquals($before, $this->snapshot());
    }

    public function testEmailWithAttachmentsIsSaved()
    {
        $body = 'Hello <img src="data:image/png;base64,'.base64_encode('image').'">';

        // A fetched image belongs to nobody, even if a user is signed in.
        $this->actingAs($this->user);
        $thread = $this->saveCustomerThread(null, ['one.pdf', 'two.pdf'], $body)->fresh();

        $this->assertTrue((bool)$thread->has_attachments);
        $this->assertTrue((bool)$thread->conversation->has_attachments);
        $this->assertCount(2, $thread->attachments);
        $this->assertStringNotContainsString('base64', $thread->body);
        $image = Attachment::where('thread_id', $thread->id)->where('embedded', true)->first();
        $this->assertNull($image->user_id);
        \Event::assertDispatched(CustomerCreatedConversation::class);

        $reply = $this->saveUserThread($thread, ['three.pdf'])->fresh();
        $this->assertSame($thread->conversation_id, $reply->conversation_id);
        $this->assertSame('three.pdf', $reply->attachments->first()->getFileContents());
        \Event::assertDispatched(UserReplied::class);
    }

    public function testRetryCommandChecksOptions()
    {
        $this->assertSame(1, \Artisan::call('freescout:retry-email', ['--mailbox' => $this->mailbox->id]));
        $this->assertStringContainsString('--uid', \Artisan::output());

        $params = ['--uid' => 1, '--uidvalidity' => 1];
        $this->assertSame(1, \Artisan::call('freescout:retry-email', $params + ['--mailbox' => 0]));
        $this->assertStringContainsString('Mailbox not found', \Artisan::output());

        $this->mailbox->in_protocol = Mailbox::IN_PROTOCOL_POP3;
        $this->mailbox->save();
        $this->assertSame(1, \Artisan::call('freescout:retry-email', $params + ['--mailbox' => $this->mailbox->id]));
        $this->assertStringContainsString('IMAP', \Artisan::output());
    }
}
