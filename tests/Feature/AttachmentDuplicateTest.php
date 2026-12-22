<?php

namespace Tests\Feature;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Events\UserReplied;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AttachmentDuplicateTest extends TestCase
{
    private $user;
    private $conversation;
    private $thread;

    protected function setUp(): void
    {
        parent::setUp();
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
            'type' => Conversation::TYPE_EMAIL,
            'status' => Conversation::STATUS_ACTIVE,
            'state' => Conversation::STATE_PUBLISHED,
        ]);
        $this->thread = factory(Thread::class)->create([
            'conversation_id' => $this->conversation->id,
            'customer_id' => $customer->id,
            'to' => 'customer@example.org',
            'type' => Thread::TYPE_CUSTOMER,
            'state' => Thread::STATE_PUBLISHED,
            'has_attachments' => true,
        ]);
    }

    /**
     * Storage in which the listed operations fail.
     * Operations on the original file keep working, except for reading.
     */
    private function useStorage($is_remote = true)
    {
        $name = $is_remote ? 'remote' : Attachment::DISK;
        \Storage::fake($name);
        if ($is_remote) {
            config(['filesystems.default' => $name]);
        }

        $disk = new class(\Storage::disk($name)->getDriver()) extends FilesystemAdapter {
            public $failures = [];
            public $original_path = '';

            private function fails($operation, $path = '')
            {
                if (!array_key_exists($operation, $this->failures) || $path === $this->original_path) {
                    return false;
                }
                if ($this->failures[$operation] instanceof \Closure) {
                    return $this->failures[$operation]();
                }
                if ($this->failures[$operation] instanceof \Throwable) {
                    throw $this->failures[$operation];
                }
                return true;
            }

            public function exists($path)
            {
                return $this->fails('exists', $path) ? false : parent::exists($path);
            }

            public function readStream($path)
            {
                return $this->fails('readStream') ? false : $this->driver->readStream($path);
            }

            public function put($path, $contents, $options = [])
            {
                if (array_key_exists('put', $this->failures) && !parent::exists($path)) {
                    // Interrupted upload.
                    parent::put($path, 'da');
                }
                return $this->fails('put', $path) ? false : parent::put($path, $contents, $options);
            }

            public function mimeType($path)
            {
                return $this->fails('mimeType', $path) ? false : parent::mimeType($path);
            }

            public function delete($paths)
            {
                return $this->fails('delete', $paths) ? false : parent::delete($paths);
            }
        };
        \Storage::set($name, $disk);

        return $disk;
    }

    private function createAttachment()
    {
        return Attachment::create('report.txt', 'text/plain', Attachment::TYPE_TEXT, 'data', null, false, $this->thread->id);
    }

    public static function storageFailures()
    {
        $exception = new \Exception('Storage is unavailable');

        return [
            'source can not be opened'          => [['readStream' => false]],
            'opening the source throws'         => [['readStream' => $exception]],
            'file is not written'               => [['put' => false]],
            'writing throws'                    => [['put' => $exception]],
            'checking the destination throws'   => [['exists' => $exception]],
            'detecting the mime type throws'    => [['mimeType' => $exception]],
            'writing and cleaning up throw'     => [['put' => $exception, 'delete' => $exception], true, false],
            'local file is not written'         => [['put' => false], false],
        ];
    }

    /**
     * @dataProvider storageFailures
     */
    public function testFailedCopyLeavesOnlyTheOriginal($failures, $is_remote = true, $removes_file = true)
    {
        $disk = $this->useStorage($is_remote);
        $original = $this->createAttachment();
        $attributes = $original->fresh()->getAttributes();
        $files = $disk->allFiles('');
        $last_id = Attachment::max('id');

        $disk->original_path = $original->getStorageFilePath();
        $disk->failures = $failures;
        $copy = $original->duplicate();
        $disk->failures = [];

        $this->assertNull($copy);
        $this->assertSame(0, Attachment::where('id', '>', $last_id)->count());
        $this->assertSame($attributes, $original->fresh()->getAttributes());
        $this->assertSame('data', $original->getFileContents());
        if ($removes_file) {
            $this->assertSame($files, $disk->allFiles(''));
        }
    }

    /**
     * Move the file to the path which is tried first for the next attachment
     * and make the storage report once that this path is free.
     */
    private function occupyNextPath($disk, $attachment, $failures)
    {
        $attachment->file_dir = Attachment::generatePath(Attachment::max('id') + 1).'1'.DIRECTORY_SEPARATOR;
        $attachment->save();
        $disk->put($attachment->getStorageFilePath(), 'data');

        // The first check is whether the original file exists, the second one is the path of the copy.
        $checks = 0;
        $disk->failures = $failures + ['exists' => function () use (&$checks) {
            return ++$checks == 2;
        }];
    }

    public static function failuresAfterWrongCheck()
    {
        $exception = new \Exception('Storage is unavailable');

        return [
            'file is not written'            => [['put' => false]],
            'writing throws'                 => [['put' => $exception]],
            'detecting the mime type throws' => [['mimeType' => $exception]],
        ];
    }

    /**
     * @dataProvider failuresAfterWrongCheck
     */
    public function testFailedCopyNeverTakesThePathOfTheOriginal($failures)
    {
        $disk = $this->useStorage();
        $original = $this->createAttachment();
        $this->occupyNextPath($disk, $original, $failures);

        $this->assertNull($original->duplicate());
        $disk->failures = [];

        $this->assertSame('data', $original->getFileContents());
    }

    public function testSuccessfulCopyNeverTakesThePathOfTheOriginal()
    {
        $disk = $this->useStorage();
        $original = $this->createAttachment();
        $this->occupyNextPath($disk, $original, []);

        $copy = $original->duplicate();
        $disk->failures = [];

        $this->assertSame('data', $copy->getFileContents());
        Attachment::deleteByIds([$copy->id]);
        $this->assertSame('data', $original->getFileContents());
    }

    /**
     * @dataProvider failuresAfterWrongCheck
     */
    public function testFailedCopyKeepsFilesOfOtherAttachments($failures)
    {
        $disk = $this->useStorage();
        $original = $this->createAttachment();
        $other = $this->createAttachment();
        $this->occupyNextPath($disk, $other, $failures);

        $this->assertNull($original->duplicate());
        $disk->failures = [];

        $this->assertTrue($other->fileExists());
        $this->assertSame('data', $original->getFileContents());
    }

    public function testInterruptedCopyNeverPointsToTheOriginalFile()
    {
        $disk = $this->useStorage();
        $original = $this->createAttachment();
        $disk->failures = ['put' => new \Error('Process is interrupted')];

        try {
            $original->duplicate();
            $this->fail('Copying has not been interrupted');
        } catch (\Error $e) {
            $this->assertSame('Process is interrupted', $e->getMessage());
        }

        $copy = Attachment::where('id', '>', $original->id)->orderBy('id', 'desc')->firstOrFail();
        $this->assertEmpty($copy->file_dir);
    }

    public static function storages()
    {
        return ['local' => [false], 'remote' => [true]];
    }

    /**
     * @dataProvider storages
     */
    public function testCopyIsIndependentOfTheOriginal($is_remote)
    {
        $this->useStorage($is_remote);
        $original = $this->createAttachment();
        $copy = $original->duplicate($this->thread->id);

        $this->assertSame($this->thread->id, $copy->fresh()->thread_id);
        $this->assertNotSame($original->getStorageFilePath(), $copy->getStorageFilePath());
        $this->assertSame('data', $copy->getFileContents());

        Attachment::deleteByIds([$copy->id]);
        $this->assertSame('data', $original->getFileContents());
    }

    public function testDeletingFailedForwardKeepsTheOriginalFile()
    {
        $disk = $this->useStorage();
        $original = $this->createAttachment();
        $disk->original_path = $original->getStorageFilePath();
        $disk->failures = ['exists' => new \Exception('Storage is unavailable')];

        $this->conversation->forward($this->user, 'Forwarded', 'forward@example.org', [], true);
        $disk->failures = [];

        $forwarded = Conversation::where('mailbox_id', $this->conversation->mailbox_id)
            ->where('customer_email', 'forward@example.org')->firstOrFail();
        $thread = $forwarded->threads()->firstOrFail();
        $this->assertFalse((bool)$thread->has_attachments);
        $this->assertSame(0, $thread->all_attachments()->count());

        $forwarded->deleteForever();
        $this->assertSame('data', $original->getFileContents());
    }

    public function testForwardIsCompletedIfTheOriginalFileCanNotBeChecked()
    {
        $disk = $this->useStorage();
        $this->createAttachment();
        Event::fake([UserReplied::class]);
        $disk->failures = ['exists' => new \Exception('Storage is unavailable')];

        $this->conversation->forward($this->user, 'Forwarded', 'forward@example.org', [], true);

        Event::assertDispatched(UserReplied::class);
    }

    public function testForwardCopiesAttachments()
    {
        $this->useStorage();
        $original = $this->createAttachment();

        $this->conversation->forward($this->user, 'Forwarded', 'forward@example.org', [], true);

        $forwarded = Conversation::where('mailbox_id', $this->conversation->mailbox_id)
            ->where('customer_email', 'forward@example.org')->firstOrFail();
        $thread = $forwarded->threads()->firstOrFail();
        $this->assertTrue((bool)$forwarded->has_attachments);
        $this->assertTrue((bool)$thread->has_attachments);
        $copy = $thread->attachments()->firstOrFail();
        $this->assertNotSame($original->getStorageFilePath(), $copy->getStorageFilePath());
        $this->assertSame('data', $copy->getFileContents());
    }

    public function testNewConversationFromThreadSkipsAttachmentsWhichCanNotBeCopied()
    {
        \Storage::fake(Attachment::DISK);
        $missing = $this->createAttachment();
        \Storage::disk(Attachment::DISK)->delete($missing->getStorageFilePath());

        $response = $this->actingAs($this->user)->get(route('conversations.create', [
            'mailbox_id'     => $this->conversation->mailbox_id,
            'from_thread_id' => $this->thread->id,
        ]));

        $response->assertStatus(200);
        $this->assertStringNotContainsString('report.txt', $response->getContent());
    }
}
