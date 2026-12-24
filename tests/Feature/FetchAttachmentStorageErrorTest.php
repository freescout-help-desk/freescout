<?php

namespace Tests\Feature;

use App\ActivityLog;
use App\Attachment;
use App\Console\Commands\FetchEmails;
use App\Conversation;
use App\Customer;
use App\Events\CustomerCreatedConversation;
use App\Events\CustomerReplied;
use App\Events\UserReplied;
use App\Exceptions\EmailImportException;
use App\Jobs\SendAlert;
use App\Jobs\SendEmailReplyError;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

/**
 * An email must be imported completely or not at all.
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

    private function assertNothingSaved(\Closure $save, $message = EmailImportException::ATTACHMENTS)
    {
        $before = $this->snapshot();
        $error = null;

        try {
            $save();
        } catch (\Exception $e) {
            $error = $e;
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertInstanceOf(EmailImportException::class, $error);
        $this->assertSame($message, $error->getMessage());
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

    public function testNothingIsSavedIfSavingIsCancelled()
    {
        foreach ([Conversation::class, Thread::class] as $class) {
            // save() returns false.
            $dispatcher = new Dispatcher();
            $dispatcher->listen('eloquent.creating: '.$class, function () {
                return false;
            });
            Thread::setEventDispatcher($dispatcher);

            $this->assertNothingSaved(function () {
                $this->saveCustomerThread(null, ['one.pdf']);
            }, EmailImportException::DATABASE);
        }
    }

    /**
     * @param bool $commit    Has the server committed the transaction.
     * @param bool $connected Is the connection alive after the error.
     */
    private function breakCommit($commit, $connected)
    {
        \DB::connection()->setPdo(new class(\DB::connection()->getPdo(), $commit, $connected) {
            private $pdo;
            private $commit;
            private $connected;
            private $lost = false;

            public function __construct($pdo, $commit, $connected)
            {
                $this->pdo = $pdo;
                $this->commit = $commit;
                $this->connected = $connected;
            }

            public function __call($name, $args)
            {
                if ($this->lost) {
                    throw new \PDOException('Connection lost');
                }
                if ($name == 'commit') {
                    $this->commit ? $this->pdo->commit() : $this->pdo->rollBack();
                    $this->lost = !$this->connected;
                    throw new \PDOException('Commit error');
                }
                return $this->pdo->$name(...$args);
            }
        });
    }

    public function testCommitIsRejected()
    {
        $this->breakCommit(false, true);

        $this->assertNothingSaved(function () {
            $this->saveCustomerThread(null, ['one.pdf']);
        }, EmailImportException::DATABASE);
        $this->assertSame(0, \DB::transactionLevel());
    }

    public function testAttachmentsAreKeptIfCommitResultIsUnknown()
    {
        $message_id = uniqid().'@example.org';
        $last_id = Attachment::max('id');
        $this->breakCommit(false, false);

        try {
            $this->saveCustomerThread(null, ['one.pdf'], 'Hello', $message_id);
            $this->fail();
        } catch (EmailImportException $e) {
            $this->assertSame(EmailImportException::UNKNOWN, $e->getMessage());
        }

        $attachment = Attachment::where('id', '>', $last_id)->first();
        $this->assertSame('one.pdf', $attachment->getFileContents());
        $this->assertSame(0, \DB::transactionLevel());

        // The same email can be imported later.
        $this->assertCount(1, $this->saveCustomerThread(null, ['one.pdf'], 'Hello', $message_id)->fresh()->attachments);
    }

    public function testCommittedEmailIsKept()
    {
        // The email has been saved, but the connection was lost before the answer.
        $this->breakCommit(true, false);
        $thread = $this->saveCustomerThread(null, ['one.pdf'])->fresh();
        $this->assertSame('one.pdf', $thread->attachments->first()->getFileContents());
        \Event::assertDispatched(CustomerCreatedConversation::class);

        // A listener fails after the commit.
        \Event::listen(TransactionCommitted::class, function () {
            throw new \Exception('Listener error');
        });
        $reply = $this->saveCustomerThread($thread, ['two.pdf'])->fresh();
        $this->assertSame('two.pdf', $reply->attachments->first()->getFileContents());
        \Event::assertDispatched(CustomerReplied::class);
    }

    public function testEachAttachmentIsCleanedUp()
    {
        $create = function ($name) {
            return Attachment::create($name, 'application/pdf', null, $name, '');
        };
        $attachments = collect(['false.pdf', 'exception.pdf', 'used.pdf', 'last.pdf'])->map($create);
        $linked = $create('linked.pdf');
        $linked->thread_id = $this->saveCustomerThread(null, [])->id;
        $linked->save();
        // Another attachment uses the same file.
        $used = $attachments[2]->replicate();
        $used->save();

        $driver = \Storage::disk(Attachment::DISK)->getDriver();
        \Storage::set(Attachment::DISK, new class($driver) extends FilesystemAdapter {
            public function delete($paths)
            {
                if (basename($paths) == 'exception.pdf') {
                    throw new \Error('Storage error');
                }
                return basename($paths) == 'false.pdf' ? false : parent::delete($paths);
            }
        });

        $ids = $attachments->pluck('id')->push($linked->id)->all();
        Attachment::deleteUnused($ids);

        $this->assertSame([$linked->id], Attachment::whereIn('id', $ids)->pluck('id')->all());
        $this->assertSame('linked.pdf', $linked->getFileContents());
        $this->assertSame('used.pdf', $used->getFileContents());
        $files = array_map('basename', \Storage::disk(Attachment::DISK)->allFiles(''));
        $this->assertNotContains('last.pdf', $files);
    }

    /**
     * Process an email with broken.pdf and return the record from the Fetch Errors log.
     */
    private function processMessage($message_id, $from, $headers = '', $uidvalidity = 777)
    {
        $fetch = new class extends FetchEmails {
            public function setSeen($message, $mailbox)
            {
            }

            public function prepare($mailbox, $uidvalidities)
            {
                $this->mailbox = $mailbox;
                $this->uidvalidities = $uidvalidities;
                $this->output = new OutputStyle(new ArrayInput([]), new NullOutput());
            }
        };
        $fetch->prepare($this->mailbox, $uidvalidity ? ["Sara's &BCQ-" => $uidvalidity] : []);

        $message = Message::fromString(
            "Message-ID: <".$message_id.">\r\nFrom: ".$from."\r\nTo: ".$this->mailbox->email."\r\n".$headers
            ."Subject: Test\r\nDate: ".date('r')."\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=B\r\n\r\n"
            ."--B\r\nContent-Type: text/plain\r\n\r\nHello\r\n"
            ."--B\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=broken.pdf\r\n\r\nPDF\r\n--B--\r\n"
        );
        $message->setFolderPath("Sara's &BCQ-");
        $message->setUid(5);
        $fetch->processMessage($message, $message_id, $this->mailbox, [$this->mailbox]);

        $this->assertSame(0, Thread::where('message_id', $message_id)->count());

        return ActivityLog::where('log_name', ActivityLog::NAME_EMAILS_FETCHING)->orderBy('id', 'desc')->first()->properties;
    }

    public function testRecoveryDataIsLogged()
    {
        $this->mailbox->in_protocol = Mailbox::IN_PROTOCOL_IMAP;
        $this->mailbox->save();
        $id = $this->mailbox->id;
        $from = $this->customer->getMainEmail();
        $command = 'php artisan freescout:retry-email --mailbox='.$id." --folder='Sara'\\''s Ф' --uidvalidity=777 --uid=5 --destination=".$id;

        $this->breakStorage();
        $log = $this->processMessage(uniqid().'@example.org', $from);
        $this->assertSame(EmailImportException::ATTACHMENTS, $log['error']);
        $this->assertSame($command, $log['retry_command']);

        // No command if UIDVALIDITY is not known.
        $log = $this->processMessage(uniqid().'@example.org', $from, '', null);
        $this->assertSame([$id, $id, "Sara's Ф", 5], [$log['source_mailbox_id'], $log['destination_mailbox_id'], $log['imap_folder'], $log['imap_uid']]);
        $this->assertArrayNotHasKey('retry_command', $log);

        // Emails fetched via POP3 have no IDs.
        $this->mailbox->in_protocol = Mailbox::IN_PROTOCOL_POP3;
        $log = $this->processMessage(uniqid().'@example.org', $from);
        $this->assertSame($id, $log['source_mailbox_id']);
        $this->assertArrayNotHasKey('imap_uid', $log);
        $this->mailbox->in_protocol = Mailbox::IN_PROTOCOL_IMAP;

        // Database errors.
        \Storage::fake(Attachment::DISK);
        $this->breakCommit(false, true);
        $log = $this->processMessage(uniqid().'@example.org', $from);
        $this->assertSame(EmailImportException::DATABASE, $log['error']);
        $this->assertSame($command, $log['retry_command']);

        \DB::reconnect();
        $this->breakCommit(false, false);
        $log = $this->processMessage(uniqid().'@example.org', $from);
        $this->assertSame(EmailImportException::UNKNOWN, $log['error']);
        $this->assertSame(5, $log['imap_uid']);
        $this->assertArrayNotHasKey('retry_command', $log);
    }

    public function testAlertIsSentOnce()
    {
        \Option::set('alert_fetch', true);
        \Option::set('alert_attachment_storage_sent', false);
        \Option::$cache = [];
        $this->breakStorage();
        $from = $this->customer->getMainEmail();

        // The alert could not be queued.
        \Queue::swap(new class($this->app) extends QueueFake {
            public function push($job, $data = '', $queue = null)
            {
                throw new \Exception('Queue error');
            }
        });
        $this->processMessage(uniqid().'@example.org', $from);

        \Queue::fake();
        $this->processMessage(uniqid().'@example.org', $from);
        $this->processMessage(uniqid().'@example.org', $from);
        \Queue::assertPushed(SendAlert::class, 1);

        \Option::set('alert_fetch', false);
    }

    public function testUserIsNotifiedOnce()
    {
        $thread = $this->saveCustomerThread(null, []);
        $notification_id = \MailHelper::MESSAGE_ID_PREFIX_NOTIFICATION.'-'.$thread->id.'-'.$this->user->id
            .'-'.\MailHelper::getNotificationMessageIdHash($thread->id, $this->user->id).'@example.org';
        $headers = 'In-Reply-To: <'.$notification_id.">\r\n";
        $message_id = uniqid().'@example.org';

        // Nobody is notified if the email may have been saved.
        $this->breakCommit(false, false);
        $this->processMessage($message_id, $this->user->email, $headers);
        \Queue::assertNotPushed(SendEmailReplyError::class);

        $this->breakStorage();
        $this->processMessage($message_id, $this->user->email, $headers);
        $this->processMessage($message_id, $this->user->email, $headers);
        \Queue::assertPushed(SendEmailReplyError::class, 1);
        \Queue::assertPushed(SendEmailReplyError::class, function ($job) {
            return $job->from == $this->user->email && $job->text;
        });

        $this->processMessage(uniqid().'@example.org', $this->customer->getMainEmail());
        \Queue::assertPushed(SendEmailReplyError::class, 1);
    }

    public function testRetryAndFetchDoNotRunTogether()
    {
        $retry = ['--mailbox' => $this->mailbox->id, '--uid' => 1, '--uidvalidity' => 1];
        $this->mailbox->in_protocol = Mailbox::IN_PROTOCOL_IMAP;
        $this->mailbox->save();
        $lock = fopen(storage_path('framework/fetch-emails.lock'), 'c');

        // Fetching is running.
        flock($lock, LOCK_SH);
        $this->assertSame(1, \Artisan::call('freescout:retry-email', $retry));
        $this->assertStringContainsString('being fetched', \Artisan::output());
        \Artisan::call('freescout:fetch-emails', ['--mailboxes' => PHP_INT_MAX]);
        $this->assertStringContainsString('Fetching finished', \Artisan::output());

        // Retrying is running.
        flock($lock, LOCK_EX);
        \Artisan::call('freescout:fetch-emails');
        $this->assertStringContainsString('Skipping fetching', \Artisan::output());

        // The lock is released by each command.
        flock($lock, LOCK_UN);
        \Artisan::call('freescout:fetch-emails', ['--mailboxes' => PHP_INT_MAX]);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        fclose($lock);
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
