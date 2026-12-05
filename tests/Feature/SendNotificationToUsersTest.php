<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Jobs\SendNotificationToUsers;
use App\Mail\UserNotification;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SendNotificationToUsersTest extends TestCase
{
    private $user;
    private $conversation;
    private $thread;

    protected function setUp(): void
    {
        parent::setUp();

        // User with a language other than the language of the installation.
        $this->user = factory(User::class)->create([
            'role'   => User::ROLE_ADMIN,
            'locale' => 'de',
        ]);

        $mailbox = factory(Mailbox::class)->create();

        $customer = factory(Customer::class)->create();
        $customer->syncEmails(['customer@example.org']);

        $this->conversation = factory(Conversation::class)->create([
            'mailbox_id'         => $mailbox->id,
            'customer_id'        => $customer->id,
            'customer_email'     => 'customer@example.org',
            'created_by_user_id' => $this->user->id,
        ]);

        $this->thread = factory(Thread::class)->create([
            'conversation_id' => $this->conversation->id,
            'customer_id'     => $customer->id,
            'to'              => $mailbox->email,
        ]);

        // Apply the mail config of the mailbox before faking the mailer,
        // so that the job finds the same config and keeps the fake.
        \App\Misc\Mail::setMailDriver($this->conversation->mailbox, null, $this->conversation);
    }

    /**
     * The queue worker keeps running after the job,
     * so the next jobs must not inherit the language of the last notified user.
     */
    public function testLocaleIsRestoredAfterSendingNotifications()
    {
        Mail::fake();

        $locale = app()->getLocale();
        $this->assertNotEquals('de', $locale);

        $this->runJob();

        Mail::assertSent(UserNotification::class);
        $this->assertEquals($locale, app()->getLocale());
        $this->assertEquals($locale, config('app.locale'));
    }

    /**
     * When sending fails the job throws an exception to be retried later.
     */
    public function testLocaleIsRestoredWhenSendingFails()
    {
        Mail::shouldReceive('to')->andThrow(new \Exception('Connection could not be established'));

        $locale = app()->getLocale();

        $exception = null;
        try {
            $this->runJob();
        } catch (\Exception $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertEquals('Connection could not be established', $exception->getMessage());
        $this->assertEquals($locale, app()->getLocale());
        $this->assertEquals($locale, config('app.locale'));
    }

    private function runJob()
    {
        $job = new SendNotificationToUsers(collect([$this->user]), $this->conversation, collect([$this->thread]));
        $job->handle();
    }
}
