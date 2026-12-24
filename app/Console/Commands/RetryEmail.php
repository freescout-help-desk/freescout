<?php

namespace App\Console\Commands;

use App\Mailbox;
use App\Subscription;

/**
 * Imports one email which could not be imported by freescout:fetch-emails.
 * The command with all the options can be found in the Fetch Errors log.
 */
class RetryEmail extends FetchEmails
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'freescout:retry-email {--mailbox= : ID of the mailbox the email is fetched from} {--folder=INBOX : IMAP folder} {--uidvalidity= : UIDVALIDITY of the folder} {--uid= : UID of the email in the folder} {--destination= : ID of the mailbox to save the email to (default: same as when fetching)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import again an email which could not be imported when fetching (IMAP only)';

    /**
     * Has any error been logged.
     */
    protected $failed = false;

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $uid = (int)$this->option('uid');
        $uidvalidity = (int)$this->option('uidvalidity');
        if ($uid <= 0 || $uidvalidity <= 0) {
            $this->error('--uid and --uidvalidity options are required');
            return 1;
        }

        $mailbox = Mailbox::find((int)$this->option('mailbox'));
        if (!$mailbox) {
            $this->error('Mailbox not found: '.$this->option('mailbox'));
            return 1;
        }
        if ($mailbox->in_protocol != Mailbox::IN_PROTOCOL_IMAP) {
            $this->error('Only emails fetched via IMAP can be retried');
            return 1;
        }

        // Mutex of the scheduled freescout:fetch-emails command.
        $mutex_name = \Cache::get('fetch_mutex_name');
        if ($mutex_name && \Cache::has($mutex_name)) {
            $this->error('Emails are being fetched at the moment. Please try again when fetching finishes');
            return 1;
        }

        $this->mailbox = $mailbox;

        try {
            $this->retry($mailbox, $uidvalidity, $uid);
        } catch (\Throwable $e) {
            $this->logError(\Helper::formatException($e));
        }

        // Same as in freescout:fetch-emails.
        Subscription::processEvents();

        return $this->failed ? 1 : 0;
    }

    protected function retry($mailbox, $uidvalidity, $uid)
    {
        $client = \MailHelper::getMailboxClient($mailbox);
        $client->connect();

        $folder = \MailHelper::getImapFolder($client, $this->option('folder'));
        if (!$folder) {
            $this->fail('IMAP folder not found on the mail server: '.$this->option('folder'));
            return;
        }

        // If UIDVALIDITY has changed, the UID may belong to another email.
        $status = $client->openFolder($folder->path, true);
        if (empty($status['uidvalidity']) || $status['uidvalidity'] != $uidvalidity) {
            $this->fail('UIDVALIDITY of the folder has changed, the email can not be found by its UID');
            return;
        }

        // The mailbox to which freescout:fetch-emails saves emails from this folder.
        $default_destination = \Eventy::filter('fetch_emails.mailbox_to_save_message', $mailbox, $folder);
        $destination = $default_destination;
        if ($this->option('destination')) {
            $destination = Mailbox::find((int)$this->option('destination'));
        }
        if (!$destination) {
            $this->fail('Destination mailbox not found: '.$this->option('destination'));
            return;
        }

        $messages = $folder->query()->whereUidIn([$uid])->leaveUnread()->get();
        if (!count($messages)) {
            $this->fail('Email not found on the mail server');
            return;
        }

        foreach ($messages as $message_id => $message) {
            // An email sent to several mailboxes has been already imported into the others,
            // or there is a separate record in the log for each of them.
            $this->processMessage($message, $message_id, $destination, [], $destination->id != $default_destination->id);
        }

        $client->disconnect();
    }

    protected function fail($message)
    {
        $this->failed = true;
        $this->error($message);
    }

    public function logError($message, $properties = [])
    {
        $this->failed = true;
        parent::logError($message, $properties);
    }
}
