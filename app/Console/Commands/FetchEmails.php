<?php

namespace App\Console\Commands;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Email;
use App\Events\ConversationCustomerChanged;
use App\Events\CustomerCreatedConversation;
use App\Events\CustomerReplied;
use App\Events\UserReplied;
use App\Exceptions\EmailImportException;
use App\Jobs\SendEmailReplyError;
use App\Mailbox;
use App\Misc\Mail;
use App\Option;
use App\SendLog;
use App\Subscription;
use App\Thread;
use App\User;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
//use Webklex\IMAP\Client;

class FetchEmails extends Command
{
    const FWD_AS_CUSTOMER_COMMAND = '@fwd';

    const MAX_SLEEP = 500000;

    /*
     * Sender trust levels (see getSenderTrust()).
     *
     * Two addresses are used here:
     * - $from: the Reply-To address if it is set, otherwise the From address.
     *   FreeScout uses it as the customer and as the address for auto replies.
     *   We use Reply-To on purpose: contact forms, Jira and Google Groups send
     *   "From: noreply@...", and the real customer is in Reply-To.
     * - $from_header_value: the address from the From header only.
     *
     * The problem: anyone can set any Reply-To (for example victim@example.com),
     * and the email still passes SPF, DKIM and DMARC, because they check only From.
     * A Message-ID is not secret either: every recipient of the email knows it.
     * So an email that replies to an unhashed Message-ID must come from a person
     * who is already in the conversation. If we checked only $from (Reply-To),
     * an outsider who knows the Message-ID could pretend to be the customer
     * and change the CC list.
     *
     * What we do with an email that replies to an unhashed Message-ID:
     * - SENDER_PARTICIPANT: From is in the conversation (or there is no
     *   different Reply-To and that address is in the conversation).
     *   We trust the email fully.
     * - SENDER_REPLY_TO: From is not in the conversation, but Reply-To is.
     *   This can be a normal relay (form, helpdesk, mailing list) or an attack.
     *   We add the email to the conversation, but we do not change the customer,
     *   CC or BCC. The thread gets the "rtu" meta (Reply-To Unverified),
     *   and agents see a warning above the message (in the web interface
     *   and in email notifications).
     * - SENDER_COLLEAGUE: the sender is not in the conversation, but has an
     *   address on a trusted domain (APP_TRUSTED_REPLY_DOMAINS) that is also used
     *   by the customer side. Same limits as above, but no warning.
     * - SENDER_NEW: the sender has nothing to do with the conversation.
     *   We do not add the email to it. It becomes a new conversation.
     *
     * When the warning is shown: only for replies saved as SENDER_REPLY_TO.
     * We do not show it for new conversations, because From and Reply-To are
     * often different in normal emails (contact forms), and a warning that
     * appears all the time would be ignored. In the thread, the "From" line is
     * highlighted whenever From differs from Reply-To
     * (see Thread::getFromIfDifferentFromReplyTo()).
     *
     * Auto replies: if From differs from Reply-To in the first message,
     * the auto reply does not use the subject of the sender
     * (see App\Mail\AutoReply and APP_AUTO_REPLY_KEEP_SUBJECT).
     * The sender chooses both the recipient and the subject, so without this
     * the mailbox could send "Re: <any text>" to a third person.
     *
     * Replies from agents and the "@fwd" command are checked
     * by the From header only ($from_header_value).
     */
    const SENDER_NEW = 0;
    // The From header is a participant of the conversation.
    const SENDER_PARTICIPANT = 1;
    // Only the Reply-To header (not authenticated) is a participant.
    const SENDER_REPLY_TO = 2;
    // Not a participant, but on a trusted domain of the customer side.
    const SENDER_COLLEAGUE = 3;
    
    /**
     * The name and signature of the console command.
     *
     * --identifier parameter is used to kill fetch-emails command running for too long.
     *
     * @var string
     */
    protected $signature = 'freescout:fetch-emails {--days=3} {--unseen=1} {--debug=0} {--identifier=dummy} {--mailboxes=0}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch emails from mailboxes addresses';

    /**
     * Current mailbox.
     *
     * Used to process emails sent to multiple mailboxes.
     */
    public $mailbox;

    /**
     * Used to process emails sent to multiple mailboxes.
     */
    public $mailboxes;

    public $extra_import = [];

    /**
     * UIDVALIDITY of the fetched IMAP folders of the current mailbox: path => value.
     */
    protected $uidvalidities = [];

    /**
     * Lock file, see lock().
     */
    protected $lock;

    /**
     * Page size when requesting emails from mail server.
     */
    const PAGE_SIZE = 300;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Write a string to the console. info(), error(), etc. also go through here.
     *
     * The output of this command contains data controlled by email senders
     * (Subject, From, Message-ID, etc). It must not be parsed as console
     * formatting tags: a tag like <fg=x> throws an exception.
     */
    public function line($string, $style = null, $verbosity = null)
    {
        parent::line(OutputFormatter::escape((string)$string), $style, $verbosity);
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        if (!$this->lock(LOCK_SH)) {
            $this->line('['.date('Y-m-d H:i:s').'] freescout:retry-email command is running at the moment. Skipping fetching.');
            return;
        }

        try {
            $this->fetchMailboxes();
        } finally {
            $this->unlock();
        }
    }

    /**
     * Several fetchings may work at the same time (see --mailboxes), so they take a shared lock.
     * freescout:retry-email takes an exclusive one.
     *
     * Cache locks are not available for the default "file" cache driver. The file lock
     * is also released by the OS if the process is killed.
     */
    protected function lock($type)
    {
        $path = storage_path('framework/fetch-emails.lock');
        // The file may belong to another system user, reading is enough to lock it.
        $this->lock = @fopen($path, 'ce') ?: @fopen($path, 're');
        if (!$this->lock) {
            // Fetching must work even if the lock is not available.
            \Log::error('[FetchEmails::lock()] Could not open the file: '.$path);
            return true;
        }

        if (!flock($this->lock, $type | LOCK_NB, $busy) && $busy) {
            $this->unlock();
            return false;
        }
        return true;
    }

    protected function unlock()
    {
        if ($this->lock) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    protected function fetchMailboxes()
    {
        $now = time();
        $successfully = true;
        $debug = $this->option('debug');
        Option::set('fetch_emails_last_run', $now);

        if ($debug) {
            \Config::set('imap.options.debug', true);
        }

        $this->line('['.date('Y-m-d H:i:s').'] Fetching '.($this->option('unseen') ? 'UNREAD' : 'ALL').' emails for the last '.$this->option('days').' days.');

        if (Mailbox::getInProtocols() === Mailbox::$in_protocols) {
            $this->mailboxes = Mailbox::get();
        } else {
            // Get active mailboxes with the default in_protocols
            $this->mailboxes = Mailbox::whereIn('in_protocol', array_keys(Mailbox::$in_protocols))->get();
        }

        // https://github.com/freescout-helpdesk/freescout/issues/2563
        // Add small delay between connections to avoid blocking by mail servers,
        // especially when there many mailboxes.
        // Microseconds: 1 second = 1 000 000 microseconds.
        $sleep = 20000;

        // Fetches specific mailboxes only, in case the corresponding id is greater than zero.
        $mailboxIds = array_filter(
            array_map(
                'intval',
                explode(',', $this->option('mailboxes'))
            ),
            function ($mailboxId) {
                return $mailboxId > 0;
            }
        );

        foreach ($this->mailboxes as $mailbox) {
            if (!$mailbox->isInActive() || !$mailbox->isActive()) {
                continue;
            }
            if ($mailboxIds !== [] && !in_array($mailbox->id, $mailboxIds, true)) {
                continue;
            }

            $sleep += 20000;
            if ($sleep > self::MAX_SLEEP) {
                $sleep = self::MAX_SLEEP;
            }

            $this->info('['.date('Y-m-d H:i:s').'] Mailbox: '.$mailbox->name);

            $this->mailbox = $mailbox;
            $this->extra_import = [];

            $debug_log = '';
            
            try {
                $debug_log = $this->executeFetch($mailbox, $debug);
            } catch (\Exception $e) {
                // If mail server starts to block the connection
                // (when there are many mailboxes for example),
                // we increase connection sleep time and retry after sleep.
                // https://github.com/freescout-help-desk/freescout/issues/4227
                if (\Str::startsWith($e->getMessage(), 'connection setup failed')) {
                    $sleep += 500000;

                    usleep(self::MAX_SLEEP);
                    
                    try {
                        $debug_log = $this->executeFetch($mailbox, $debug);
                    } catch (\Exception $e) {
                        $successfully = false;
                        $this->logError('Error: '.$e->getMessage().'; File: '.$e->getFile().' ('.$e->getLine().')').')';
                    }
                } else {
                    $successfully = false;

                    // When emails are fetched via POP3 we have to come through all the 
                    // emails and check dates in their headers - it may take some time.
                    // So there can be situations when more than one fetching imports same email.
                    if (!\Str::startsWith($e->getMessage(), 'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry')
                    ) {
                        $this->logError('Error: '.$e->getMessage().'; File: '.$e->getFile().' ('.$e->getLine().')').')';
                    }
                }
            }

            if ($debug && $debug_log) {
                $this->line($debug_log);
            }

            // Import emails sent to several mailboxes at once.
            if (count($this->extra_import)) {
                $this->line('['.date('Y-m-d H:i:s').'] Importing emails sent to several mailboxes at once: '.count($this->extra_import));
                foreach ($this->extra_import as $i => $extra_import) {
                    // One broken message must not stop importing the others.
                    try {
                        $this->line('['.date('Y-m-d H:i:s').'] '.($i+1).') '.$extra_import['message']->getSubject());
                        $this->processMessage($extra_import['message'], $extra_import['message_id'], $extra_import['mailbox'], [], true);
                    } catch (\Throwable $e) {
                        $this->logError(\Helper::formatException($e));
                    }
                }
            }

            usleep($sleep);
        }

        if ($successfully && count($this->mailboxes)) {
            // Save the finish time, not the start time, as fetching may take long.
            // https://github.com/freescout-help-desk/freescout/issues/5770
            Option::set('fetch_emails_last_successful_run', time());
        }

        // Middleware Terminate handler is not launched for commands,
        // so we need to run processing subscription events manually
        Subscription::processEvents();

        $this->info('['.date('Y-m-d H:i:s').'] Fetching finished');

        $this->extra_import = [];
        $this->mailbox = null;
        $this->mailboxes = [];
    }

    public function executeFetch($mailbox, $debug)
    {
        $debug_log = '';

        if ($debug) {
            ob_start();
        }
        
        $this->fetch($mailbox);

        if ($debug) {
            $debug_log = ob_get_contents();
            ob_end_clean();
        }

        return $debug_log;
    }

    public function fetch($mailbox)
    {
        $no_charset = false;
        $this->uidvalidities = [];

        $client = \MailHelper::getMailboxClient($mailbox);

        // Connect to the Server.
        try {
            $client->connect();
        } catch (\Exception $e) {
            $error = $e->getMessage();

            // For POP3. Before it used LegacyProtocol.php.
            // Keeping it in case PopProtocol.php also throws such error.
            // https://github.com/freescout-helpdesk/freescout/issues/4060
            if ($error && \Str::startsWith($error, 'Mailbox is empty')) {
                $this->line('['.date('Y-m-d H:i:s').'] Fetched: 0');
                return;
            }

            // Retry one transient TLS handshake failure.
            // https://github.com/freescout-help-desk/freescout/pull/5626
            if ($error
                && \Str::startsWith($error, 'connection failed - stream_socket_client(): SSL operation failed')
                && stripos($error, 'SSL routines::wrong version number') !== false
            ) {
                usleep(self::MAX_SLEEP);
                $client->connect();
            } else {
                throw $e;
            }
        }

        $folders = [];

        // Fetch emails from custom IMAP folders.
        //if ($mailbox->in_protocol == Mailbox::IN_PROTOCOL_IMAP) {
        $imap_folders = $mailbox->getInImapFolders();

        foreach ($imap_folders as $folder_name) {
            $folder = null;
            try {
                $folder = \MailHelper::getImapFolder($client, $folder_name);
            } catch (\Exception $e) {
                // If the stream has timed out there is no point in asking about other folders.
                // https://github.com/freescout-help-desk/freescout/issues/5724
                if ($this->isStreamTimeout($e->getMessage())) {
                    $this->logError('Folder: '.$folder_name.'; Error: '.$e->getMessage());
                    $folders = [];
                    break;
                }
                // Just log error and continue.
                $this->error('['.date('Y-m-d H:i:s').'] IMAP folder ('.$folder_name.') not found on the mail server: '.$e->getMessage());
            }

            if ($folder && !empty($folder->no_select)) {
                // Container folders like "[Gmail]" can not be selected, so there is nothing to fetch.
                // https://github.com/freescout-help-desk/freescout/issues/5786
                $this->line('['.date('Y-m-d H:i:s').'] IMAP folder can not be selected on the mail server (\\Noselect), skipping: '.$folder_name);
            } elseif ($folder) {
                $folders[] = $folder;
            } else {
                $this->line('['.date('Y-m-d H:i:s').'] IMAP folder not found on the mail server: '.$folder_name);
            }
        }
        // try {
        //     //$folders = $client->getFolders();
        // } catch (\Exception $e) {
        //     // Do nothing
        // }

        $unseen = \Eventy::filter('fetch_emails.unseen', $this->option('unseen'), $mailbox);
        if ($unseen != $this->option('unseen')) {
            $this->line('['.date('Y-m-d H:i:s').'] Fetching: '.($unseen ? 'UNREAD' : 'ALL'));
        }

        $page_size = (int)config('app.fetching_bunch_size');
        foreach ($folders as $folder) {
            $this->line('['.date('Y-m-d H:i:s').'] Folder: '.($folder->full_name ?? $folder->name));

            // Requesting emails by bunches allows to fetch large amounts of emails
            // without problems with memory.
            //
            // Compute how many bunches to fetch from a plain IMAP SEARCH count up
            // front, instead of driving the loop off the per-bunch materialized count.
            // That avoids two bugs:
            //  (1) Silent loss of the NEWEST emails (#4624): a single message that fails
            //      to materialize in a batch fetch makes a bunch come back short; the old
            //      `while (count($messages) == $page_size)` then stopped before fetching
            //      the later bunches. With fetch_order='asc' those later bunches hold the
            //      newest emails, so they were dropped silently.
            //  (2) Looping "until an empty page" instead would fetch one page past the
            //      end, and the IMAP layer throws "Array to string conversion" when asked
            //      to fetch an empty UID list.
            // Webklex Query::limit()/forPage() are 1-indexed, so pages start at 1.
            //
            // NOTE: this assumes a stable search set across pages (fetch_unseen=0). With
            // fetch_unseen=1, processMessage() marks messages \Seen mid-loop, shrinking
            // the unseen set between pages and shifting forPage() — a separate,
            // pre-existing drift (#4047), not addressed here.
            try {
                if ($mailbox->in_protocol == Mailbox::IN_PROTOCOL_IMAP) {
                    // The folder has to be selected before searching anyway, so this is not an extra request.
                    $this->setUidvalidity($folder, $client->openFolder($folder->path, true));
                }
                $count_query = $folder->query()->since(now()->subDays($this->option('days')))->leaveUnread();
                if ($unseen) {
                    $count_query->unseen();
                }
                if ($no_charset) {
                    $count_query->setCharset(null);
                }
                $total_messages = $count_query->count();
            } catch (\Exception $e) {
                // If the SEARCH count fails (e.g. charset issues on some servers), fall
                // back to a single bunch so we never silently fetch nothing. The
                // per-bunch charset retry below still recovers the rest on such servers.
                $this->logError('Folder: '.$folder->name.'; Count error: '.$e->getMessage());

                // The stream has timed out: do not reuse the dead socket for fetching messages,
                // it would just wait for another full timeout. Give up on this mailbox,
                // the next fetch run will retry.
                // https://github.com/freescout-help-desk/freescout/issues/5724
                if ($this->isStreamTimeout($e->getMessage())) {
                    break;
                }

                $total_messages = $page_size;
            }
            $total_pages = ($page_size > 0) ? (int) ceil($total_messages / $page_size) : 1;

            for ($page = 1; $page <= $total_pages; $page++) {
                // Get messages.
                $last_error = '';
                $messages = collect([]);

                try {    
                    $messages_query = $folder->query()->since(now()->subDays($this->option('days')))->leaveUnread();
                    if ($unseen) {
                        $messages_query->unseen();
                    }
                    if ($no_charset) {
                        $messages_query->setCharset(null);
                    }
                    $messages_query->limit($page_size, $page);

                    $messages = $this->getMessages($messages_query, $folder, $mailbox, $unseen, $no_charset);

                    $last_error = $client->getLastError();
                } catch (\Exception $e) {
                    $last_error = $e->getMessage().'; File: '.$e->getFile().' ('.$e->getLine().')'.')';
                }

                // The stream has timed out: stop working with this mailbox.
                // https://github.com/freescout-help-desk/freescout/issues/5724
                if ($last_error && $this->isStreamTimeout($last_error)) {
                    $this->logError('Folder: '.$folder->name.'; Error: '.$last_error);
                    break 2;
                }

                if ($last_error && stristr($last_error, 'The specified charset is not supported')) {
                    $errors_count = count($client->getErrors());
                    // Solution for MS mailboxes.
                    // https://github.com/freescout-helpdesk/freescout/issues/176
                    $messages_query = $folder->query()->since(now()->subDays($this->option('days')))->leaveUnread()->setCharset(null);
                    if ($unseen) {
                        $messages_query->unseen();
                    }
                    $no_charset = true;

                    $messages = $this->getMessages($messages_query, $folder, $mailbox, $unseen, $no_charset);

                    $last_error = $client->getLastError();
                }

                if ($last_error && !\Str::startsWith($last_error, 'Mailbox is empty')) {
                    // Throw exception for INBOX only
                    if ($folder->name == 'INBOX' && $messages->isEmpty()) {
                        throw new \Exception($last_error, 1);
                    } else {
                        $this->error('['.date('Y-m-d H:i:s').'] '.$last_error);
                        $this->logError('Folder: '.$folder->name.'; Error: '.$last_error);
                    }
                }

                $this->line('['.date('Y-m-d H:i:s').'] Fetched: '.count($messages));

                $message_index = 1;

                // We have to sort messages manually, as they can be in non-chronological order
                $messages = $this->sortMessage($messages);
                foreach ($messages as $message_id => $message) {
                    // One broken message must not stop fetching the others.
                    try {
                        $this->line('['.date('Y-m-d H:i:s').'] '.$message_index.') '.$message->getSubject());
                        $message_index++;

                        $dest_mailbox = \Eventy::filter('fetch_emails.mailbox_to_save_message', $mailbox, $folder);
                        $this->processMessage($message, $message_id, $dest_mailbox, $this->mailboxes);
                    } catch (\Throwable $e) {
                        $this->logError(\Helper::formatException($e));
                    }
                }
            }
        }

        $client->disconnect();
    }

    /**
     * When fetching all messages (not only unseen) fetch headers first
     * and download bodies only for messages which have not been fetched before.
     * Otherwise each fetch downloads all the bodies and attachments for the fetching period
     * which may exceed mail server bandwidth limits (Gmail: "BYE [OVERQUOTA]").
     * POP3 always fetches whole messages, so headers are prefetched for IMAP only.
     */
    public function getMessages($messages_query, $folder, $mailbox, $unseen, $no_charset)
    {
        if ($unseen || $mailbox->in_protocol != Mailbox::IN_PROTOCOL_IMAP) {
            return $messages_query->get();
        }

        $headers = $messages_query->setFetchBody(false)->get();

        $dest_mailbox = \Eventy::filter('fetch_emails.mailbox_to_save_message', $mailbox, $folder);

        $uids = [];
        foreach ($headers as $header) {
            if ($this->isFetchedBefore($header, $dest_mailbox)) {
                // Same as processMessage() does for messages fetched before.
                $this->setSeen($header, $dest_mailbox);
            } else {
                $uids[] = $header->getUid();
            }
        }

        $skipped = count($headers) - count($uids);
        if ($skipped) {
            $this->line('['.date('Y-m-d H:i:s').'] Skipped messages fetched before: '.$skipped);
        }

        if (!$uids) {
            return collect([]);
        }

        // Fetch bodies the same way as above, so that messages
        // are keyed by Message-ID exactly as without headers prefetching.
        $bodies_query = $folder->query()->whereUidIn($uids)->leaveUnread();
        if ($no_charset) {
            $bodies_query->setCharset(null);
        }

        return $bodies_query->get();
    }

    /**
     * Check by headers only if processMessage() would skip the message as fetched before.
     * When in doubt return false, so that the message is fully fetched and processed.
     */
    public function isFetchedBefore($message, $mailbox)
    {
        // Artificial Message-ID is generated from the message body.
        $message_id = (string)$message->getMessageId();
        if (!$message_id) {
            return false;
        }

        // Message-ID of Jira messages may be changed in processMessage().
        if (preg_replace('/^(JIRA\.\d+\.\d+)\..*(@Atlassian.JIRA)/', '\1\2', $message_id) != $message_id) {
            return false;
        }

        // processMessage() skips replies sent from the mailbox.
        if ($this->isOwnReply($message_id, $mailbox)) {
            return true;
        }

        $thread = Thread::where('message_id', $message_id)->first();
        if (!$thread) {
            return false;
        }

        if (self::isNewEmailWithSameMessageId($thread->headers, $this->headerToStr($message->getHeader()))) {
            return false;
        }

        if (!$thread->conversation || $thread->conversation->mailbox_id == $mailbox->id) {
            return true;
        }

        // The message has been fetched into another mailbox.
        $recipients = array_merge(
            $this->formatEmailList($message->getTo()),
            $this->formatEmailList($message->getCc())
        );
        if (in_array(Email::sanitizeEmail($mailbox->email), $recipients)
            && !\MailHelper::isFsMessageId($thread->message_id)
        ) {
            return true;
        }

        // processMessage() imports a copy of the message having an artificial Message-ID.
        if (!strstr($message_id, '@')) {
            return false;
        }

        return Thread::where('message_id', \MailHelper::generateMessageId($message_id, $mailbox->id.$message_id))->exists();
    }

    public function processMessage($message, $message_id, $mailbox, $mailboxes, $extra = false)
    {
        $user = null;
        $message_from_customer = true;
        $from_header_value = '';

        try {

            // From - $from is the plain text email.
            $from = $message->getReplyTo();

            if (!$from 
                // https://github.com/freescout-helpdesk/freescout/issues/3101
                || !($reply_to = $this->formatEmailList($from))
                || empty($reply_to[0])
                || preg_match('/^.+@unknown$/', $reply_to[0])
            ) {
                $from = $message->getFrom();
            }
            // https://github.com/freescout-helpdesk/freescout/issues/2833
            /*else {
                // If this is an auto-responder do not use Reply-To as sender email.
                // https://github.com/freescout-helpdesk/freescout/issues/2826
                $headers = $this->headerToStr($message->getHeader());
                if (\MailHelper::isAutoResponder($headers)) {
                    $from = $message->getFrom();
                }
            }*/

            if ($from) {
                // Also sanitizes email address.
                $from = $this->formatEmailList($from);
            }

            if (!$from) {
                $this->logError('From is empty');
                $this->setSeen($message, $mailbox);
                return;
            } else {
                $from = $from[0];
            }

            // Sender of an agent's reply must be verified by the From header.
            $from_header_value = '';
            $from_header = $message->getFrom();
            if ($from_header) {
                $from_header = $this->formatEmailList($from_header);
                if (!empty($from_header[0])) {
                    $from_header_value = $from_header[0];
                }
            }

            // Message-ID can be empty.
            // https://stackoverflow.com/questions/8513165/php-imap-do-emails-have-to-have-a-messageid
            if (!$message_id) {
                // Generate artificial Message-ID.
                $message_id = \MailHelper::generateMessageId($from, $message->getRawBody());
                $this->line('['.date('Y-m-d H:i:s').'] Message-ID is empty, generated artificial Message-ID: '.$message_id);
            }

            $duplicate_message_id = false;

            // Special hack to allow threading into conversations Jira messages.
            // https://github.com/freescout-helpdesk/freescout/issues/2927
            // 
            // Jira does not properly populate Reference / In-Reply-To headers.
            // When Jira sends a reply the In-Reply-To header is set to:
            // JIRA.$\{issue-id}.$\{issue-created-date-millis}@$\{host}
            // 
            // If we see the first message of a ticket we change the Message-ID,
            // so all follow-ups in the ticket are nicely threaded.
            $jira_message_id = preg_replace('/^(JIRA\.\d+\.\d+)\..*(@Atlassian.JIRA)/', '\1\2', $message_id);
            if ($jira_message_id != $message_id) {
                if (!Thread::where('message_id', $jira_message_id)->exists()) {
                    $message_id = $jira_message_id;
                }
            }

            if (!$extra) {
                $duplicate_message_id = Thread::where('message_id', $message_id)->first();
            }

            // Mailbox has been mentioned in Bcc or email originates from within FreeScout.
            if (!$extra && $duplicate_message_id) {

                $recipients = array_merge(
                    $this->formatEmailList($message->getTo()),
                    $this->formatEmailList($message->getCc())
                );

                // $is_outbound_from_fs is needed to fetch messages sent from one FreeScout mailbox to another.
                // https://github.com/freescout-help-desk/freescout/issues/5368#issuecomment-4309140388
                $is_outbound_from_fs = \MailHelper::isFsMessageId($duplicate_message_id->message_id);

                if ((!in_array(Email::sanitizeEmail($mailbox->email), $recipients) || $is_outbound_from_fs)
                    // Make sure that previous email has been imported into other mailbox.
                    && $duplicate_message_id->conversation
                    && $duplicate_message_id->conversation->mailbox_id != $mailbox->id
                ) {
                    $extra = true;
                    $duplicate_message_id = null;
                }
            }

            // Is this a new email having the same Message-ID.
            // https://github.com/freescout-help-desk/freescout/issues/5591
            $new_email_with_same_message_id = false;
            if (!$extra && $duplicate_message_id) {
                if (self::isNewEmailWithSameMessageId(
                    $duplicate_message_id->headers,
                    $this->headerToStr($message->getHeader())
                )) {
                    $new_email_with_same_message_id = true;
                }
            }

            // Gnerate artificial Message-ID if importing same email into several mailboxes
            // or this is a new email having the same Message-ID.
            if ($extra || $new_email_with_same_message_id) {
                // Generate artificial Message-ID.
                $message_id = \MailHelper::generateMessageId(strstr($message_id, '@') ? $message_id : $from, $mailbox->id.$message_id);

                $this->line('['.date('Y-m-d H:i:s').'] Generated artificial Message-ID: '.$message_id);

                // https://github.com/freescout-help-desk/freescout/issues/5434
                $duplicate_message_id = Thread::where('message_id', $message_id)->first();
            }

            // Check if message already fetched.
            if ($duplicate_message_id) {
                $this->line('['.date('Y-m-d H:i:s').'] Message with such Message-ID has been fetched before: '.$message_id);
                $this->setSeen($message, $mailbox);
                return;
            }

            // A reply sent from this mailbox came back, for example via an address in CC
            // which is delivered to the mailbox but is not its alias. The reply is already
            // in the conversation, and saving it as a customer reply would change the customer
            // of the conversation to the mailbox address.
            // https://github.com/freescout-help-desk/freescout/issues/5967
            if ($this->isOwnReply($message_id, $mailbox)) {
                $this->line('['.date('Y-m-d H:i:s').'] Skipping a reply sent from this mailbox: '.$message_id);
                $this->setSeen($message, $mailbox);
                return;
            }

            // Detect prev thread
            $is_reply = false;
            $prev_thread = null;
            // The previous thread was found by an unhashed Message-ID and the sender is not listed
            // in the conversation, but has an address on the same domain as the customer side
            // (a member of a group the customer wrote to): the customer and CC must not be changed.
            // https://github.com/freescout-help-desk/freescout/issues/5898
            $prev_thread_restricted = false;
            // The sender is listed in the conversation only by the Reply-To header,
            // while the From header is not listed.
            $reply_to_unverified = false;
            $user_id = null;
            $user = null; // for user reply only
            $message_from_customer = true;
            $in_reply_to = trim($message->getInReplyTo() ?? '', '<>');
            $references = $message->getReferences();
            $attachments = $message->getAttachments();
            $html_body = '';

            // Is it a bounce message
            $is_bounce = false;

            // Determine previous Message-ID
            $prev_message_ids = array();

            if ($references && !is_array($references)) {
                $references = array_filter(preg_split('/[, <>]/', $references));
            }

            if ($in_reply_to) {
                $prev_message_ids[] = $in_reply_to;
            }
            if ($references) {
                // Find non-empty references
                if (is_array($references)) {
                    foreach ($references as $reference) {
                        if (!empty(trim($reference))) {
                            $prev_message_ids[] = trim($reference);
                        }
                    }
                }
            }

            // Some mail service providers change Message-ID of the outgoing email,
            // so we are passing Message-ID in marker in body.
            // $reply_prefixes = [
            //     \MailHelper::MESSAGE_ID_PREFIX_NOTIFICATION,
            //     \MailHelper::MESSAGE_ID_PREFIX_REPLY_TO_CUSTOMER,
            //     \MailHelper::MESSAGE_ID_PREFIX_AUTO_REPLY,
            // ];

            // Try to get previous message ID from marker in body.
            $html_body = $message->getHTMLBody(false);
            $marker_message_id = \MailHelper::fetchMessageMarkerValue($html_body);
            if ($marker_message_id) {
                $prev_message_ids[] = $marker_message_id;
            }

            // Bounce detection.
            $bounced_message_id = null;
            if ($message->hasAttachments()) {
                // Detect bounce by attachment.
                // Check all attachments.
                foreach ($attachments as $attachment) {
                    if (!empty(Attachment::$types[$attachment->getType()]) && Attachment::$types[$attachment->getType()] == Attachment::TYPE_MESSAGE
                    ) {
                        if (
                            // Checking the name will lead to mistakes if someone attaches a file with such name.
                            // Dashes are converted to space.
                            //in_array(strtoupper($attachment->getName()), ['RFC822', 'DELIVERY STATUS', 'DELIVERY STATUS NOTIFICATION', 'UNDELIVERED MESSAGE'])
                            preg_match('/delivery-status/', strtolower($attachment->content_type))
                            // 7.3.1 The Message/rfc822 (primary) subtype. A Content-Type of "message/rfc822" indicates that the body contains an encapsulated message, with the syntax of an RFC 822 message
                            //|| $attachment->content_type == 'message/rfc822'
                        ) {
                            $is_bounce = true;

                            $this->line('['.date('Y-m-d H:i:s').'] Bounce detected by attachment content-type: '.$attachment->content_type);

                            // Try to get Message-ID of the original email.
                            if (!$bounced_message_id) {
                                //print_r(\MailHelper::parseHeaders($attachment->getContent()));
                                $bounced_message_id = \MailHelper::getHeader($attachment->getContent(), 'message_id');
                            }
                        }
                    }
                }
            }
            $message_header = $this->headerToStr($message->getHeader());

            // Check Content-Type header.
            if (!$is_bounce && $message_header) {
                if (\MailHelper::detectBounceByHeaders($message_header)) {
                    $is_bounce = true;
                }
            }
            // Check message's From field.
            if (!$is_bounce) {
                if ($message->getFrom()) {
                    $original_from = $this->formatEmailList($message->getFrom());
                    $original_from = $original_from[0];
                    $is_bounce = preg_match('/^mailer\-daemon@/i', $original_from);
                    if ($is_bounce) {
                        $this->line('['.date('Y-m-d H:i:s').'] Bounce detected by From header: '.$original_from);
                    }
                }
            }
            // Check Return-Path header
            if (!$is_bounce && preg_match("/^Return\-Path: <>/i", $message_header)) {
                $this->line('['.date('Y-m-d H:i:s').'] Bounce detected by Return-Path header.');
                $is_bounce = true;
            }

            if ($is_bounce && !$bounced_message_id) {
                foreach ($attachments as $attachment_msg) {
                    // message/rfc822: 7.3.1 The Message/rfc822 (primary) subtype.
                    // A Content-Type of "message/rfc822" indicates that the body contains an encapsulated message,
                    // with the syntax of an RFC 822 message.
                    // 
                    // text/rfc822-headers: https://github.com/freescout-help-desk/freescout/issues/5583
                    if (in_array($attachment_msg->content_type, ['message/rfc822', 'text/rfc822-headers'])) {
                        $bounced_message_id = \MailHelper::getHeader($attachment_msg->getContent(), 'message_id');
                        if ($bounced_message_id) {
                            break;
                        }
                    }
                }
            }

            // Webklex/php-imap returns object instead of a string.
            $subject = $message->getSubject()."";

            // Convert subject encoding
            if (preg_match('/=\?[a-z\d-]+\?[BQ]\?.*\?=/i', $subject)) {
                $subject = \Helper::iconvMimeDecode($subject);
            }

            // Add to prev messaged IDs auto-generated Message-IDs.
            foreach ($prev_message_ids as $prev_message_id) {
                $new_prev_message_id = \MailHelper::generateMessageId($prev_message_id, $mailbox->id.$prev_message_id);
                if (!in_array($new_prev_message_id, $prev_message_ids)) {
                    $prev_message_ids[] = $new_prev_message_id;
                }
            }

            $prev_message_ids = array_values(array_unique($prev_message_ids));

            # Try to get the thread traversing the possible prev_message_ids
            foreach ($prev_message_ids as $i => $prev_message_id) {

                $is_reply = false;
                // Becomes true only if previous thread has been found by a Message-ID
                // hashed by FreeScout (hash is verified).
                $prev_thread_verified = false;
                $prev_thread_restricted = false;
                $reply_to_unverified = false;
                if (!$prev_message_id) {
                    continue;
                }
                // Is it a message from Customer or User replied to the notification
                preg_match('/^'.$this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_NOTIFICATION)."\-(\d+)\-(\d+)\-([a-z0-9]+)/", $prev_message_id, $m);

                if (!$is_bounce && !empty($m[1]) && !empty($m[2])) {
                    // Reply from User to the notification.
                    $prev_thread_id = '';
                    // Check hash.
                    // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-6r38-6mcf-2ww3
                    // The hash authenticates both thread ID and user ID.
                    if (!empty($m[1]) && !empty($m[2]) && !empty($m[3])) {
                        $message_id_hash = $m[3];
                        if (strlen($message_id_hash) == 16) {
                            if (\MailHelper::checkMessageIdHash($message_id_hash, \MailHelper::getNotificationMessageIdHash($m[1], $m[2]))) {
                                $prev_thread_id = $m[1];
                            }
                        } else {
                            // No backward compatibility for security reasons.
                            //$prev_thread_id = $m[1];
                        }
                    }

                    if (!$prev_thread_id) {
                        $this->logError('Invalid hash in the Message-ID: '.$prev_message_id);
                        $this->setSeen($message, $mailbox);
                        return;
                    }
                    $prev_thread = Thread::find($m[1]);

                    $user_id = $m[2];
                    $user = User::find($user_id);
                    $message_from_customer = false;
                    $is_reply = true;

                    if (!$user) {
                        $this->logError('User not found: '.$user_id);
                        $this->setSeen($message, $mailbox);
                        return;
                    }
                    // Disabled and deleted users can not reply by email.
                    if (!$user->isActive()) {
                        $this->logError('User is not active and can not reply by email (ID: '.$user_id.')');
                        $this->setSeen($message, $mailbox);
                        return;
                    }
                    // Skip auto-replies sent to the email notification on behalf of a user.
                    // https://github.com/freescout-helpdesk/freescout/issues/4035
                    if (\MailHelper::isAutoResponder($message_header)) {
                        $this->logError('Skipping an auto-reply to the email notification');
                        $this->setSeen($message, $mailbox);
                        return;
                    }
                    $this->line('['.date('Y-m-d H:i:s').'] Message from: User');

                    // The notified thread no longer exists. Stop here: going on to the next
                    // Message-ID would keep $user and post the message as this user into
                    // whatever conversation a later reference points to. The "previous thread
                    // could not be determined" handling below informs the user.
                    if (!$prev_thread) {
                        break;
                    }
                } else {
                    // Message from Customer or User replied to his reply to notification
                    $this->line('['.date('Y-m-d H:i:s').'] Message from: Customer');

                    if (!$is_bounce) {
                        
                        $prev_thread_id = '';

                        // Customer replied to the email from user
                        preg_match('/^'.$this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_REPLY_TO_CUSTOMER)."\-(\d+)\-([a-z0-9]+)@/", $prev_message_id, $m);
                        // Simply checking thread_id from message_id was causing an issue when 
                        // customer was sending a message from FreeScout - the message was 
                        // connected to the wrong conversation.
                        if (!empty($m[1]) && !empty($m[2])) {
                            $message_id_hash = $m[2];
                            if (strlen($message_id_hash) == 16) {
                                if (\MailHelper::checkMessageIdHash($message_id_hash, \MailHelper::getMessageIdHash($m[1]))) {
                                    $prev_thread_id = $m[1];
                                }
                            } else {
                                // Backward compatibility (deprecated).
                                //$prev_thread_id = $m[1];
                            }
                        }

                        // Customer replied to the auto reply
                        if (!$prev_thread_id) {
                            preg_match('/^'.$this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_AUTO_REPLY)."\-(\d+)\-([a-z0-9]+)@/", $prev_message_id, $m);
                            if (!empty($m[1]) && !empty($m[2])) {
                                $message_id_hash = $m[2];
                                if (strlen($message_id_hash) == 16) {
                                    if (\MailHelper::checkMessageIdHash($message_id_hash, \MailHelper::getMessageIdHash($m[1]))) {
                                        $prev_thread_id = $m[1];
                                    }
                                } else {
                                    // Backward compatibility (deprecated).
                                    //$prev_thread_id = $m[1];
                                }
                            }
                        }

                        if ($prev_thread_id) {
                            $prev_thread = Thread::find($prev_thread_id);
                            $prev_thread_verified = (bool)$prev_thread;
                        } else {
                            // Customer replied to his own message.
                            // Message-ID is not hashed and is not a secret (it is delivered to all
                            // recipients of the email), so the sender must be a participant
                            // of the conversation. Otherwise anyone knowing a Message-ID
                            // could hijack the conversation and replace its customer.
                            $prev_thread = Thread::where('message_id', $prev_message_id)->first();

                            if ($prev_thread
                                && $this->getSenderTrust($prev_thread->conversation, $from, $from_header_value, $mailbox->getEmails()) == self::SENDER_NEW
                            ) {
                                $this->line('['.date('Y-m-d H:i:s').'] Sender '.$from.' is not a participant of the conversation found by unhashed Message-ID: '.$prev_message_id);
                                $prev_thread = null;
                            }
                        }

                        // Reply from user to his reply to the notification
                        if (!$prev_thread
                            && ($prev_thread_user = Thread::where('message_id', $prev_message_id)->first())
                            && $prev_thread_user->created_by_user_id
                            && $from_header_value
                            && $prev_thread_user->created_by_user
                            && $prev_thread_user->created_by_user->hasEmail($from_header_value)
                        ) {
                            $prev_thread = $prev_thread_user;
                            $user = $prev_thread->created_by_user;
                            $user_id = $user->id;
                            $message_from_customer = false;
                            $is_reply = true;

                            // Disabled and deleted users can not reply by email.
                            if (!$user->isActive()) {
                                $this->logError('User is not active and can not reply by email (ID: '.$user_id.')');
                                $this->setSeen($message, $mailbox);
                                return;
                            }
                        }
                    }
                }

                # If a thread is found, we keep it and check
                if (!empty($prev_thread)) {
                    $is_reply = true;

                    // Reply from customer.
                    //
                    // Make sure that prev_thread belongs to the current mailbox.
                    // Problems may arise when forwarding conversation for example.
                    if ($prev_thread && $message_from_customer) {

                        if ($prev_thread->conversation->mailbox_id != $mailbox->id) {

                            // Try to get thread by artificial message ID.
                            if ($in_reply_to) {

                                // If customer sends an email to multiple mailboxes:
                                // - A conversation is created for each mailbox.
                                // - An agent responds from each mailbox and includes other mailboxes in CC.
                                // - The customer replies to each email.
                                // https://github.com/freescout-help-desk/freescout/issues/5308

                                // Is this a reply to the message with artificial Message-ID.
                                $message_ids = [\MailHelper::generateMessageId($in_reply_to, $mailbox->id.$in_reply_to), $in_reply_to];
                                $prev_thread_tmp = Thread::whereIn('message_id', $message_ids)->whereHas('conversation', function ($q) use ($mailbox) {
                                        $q->where('mailbox_id', $mailbox->id);
                                })->first();

                                if ($prev_thread_tmp) {
                                    $prev_thread = $prev_thread_tmp;
                                    $prev_thread_verified = false;
                                } elseif (\MailHelper::isGeneratedMessageId($prev_thread->message_id)) {
                                    // Try to extract the original Message-ID from the mismatched thread's raw headers
                                    // https://github.com/freescout-help-desk/freescout/issues/5308#issuecomment-4218652527
                                    $original_id = trim(\MailHelper::getHeader($prev_thread->headers, 'Message-ID'));
                                    $correct_thread = null;

                                    // Search the current mailbox for BOTH the original ID and this mailbox's generated hash of the original ID
                                    if ($original_id) {
                                        $search_ids = [
                                            $original_id,
                                            \MailHelper::generateMessageId($original_id, $mailbox->id.$original_id),
                                        ];

                                        $correct_thread = Thread::whereIn('message_id', $search_ids)
                                            ->whereHas('conversation', function ($q) use ($mailbox) {
                                                $q->where('mailbox_id', $mailbox->id);
                                            })->first();
                                    }
                                    if ($correct_thread) {
                                        $prev_thread = $correct_thread;
                                        $prev_thread_verified = false;
                                    }
                                    if (!$correct_thread) {
                                        $prev_thread = null;
                                    }
                                } else {
                                    // Prev Thread SHOULD BE PRESERVED in the following case:
                                    // - Existing conversation is moved from Mailbox A to Mailbox B.
                                    // - Customer replies to some earlier received reply from an agent.
                                    // - The email is fetched into Mailbox A (as To in in the email points to Mailbox A).
                                    // - The reply creates a new conversation in Mailbox A instead of 
                                    //   being linked to the existing conversation in Mailbox B.
                                    // https://github.com/freescout-help-desk/freescout/issues/5590
                                    //
                                    // Search for LINE_ITEM threads and check if this conversations
                                    // was in Mailbox A at some point (action_data contains prev mailbox IDs).
                                    $prev_mailbox_ids = Thread::where('conversation_id', $prev_thread->conversation_id)
                                        //->where('state', Thread::STATE_PUBLISHED)
                                        ->where('action_type', Thread::ACTION_TYPE_MOVED_FROM_MAILBOX)
                                        ->pluck('action_data')
                                        ->toArray();

                                    if (!in_array($mailbox->id, $prev_mailbox_ids)) {
                                        // Prev Thread has to be reset in the following case:
                                        // - Customer sends an email to Mailbox A and B.
                                        // - Support agent replies in Mailbox A and CCs Mailbox B.
                                        // - Customer replies to this email keeping Mailbox B in copy.
                                        // - Mailbox B fetches customer reply and sees that In-Reply-To is linked to a thread from Mailbox A
                                        //   (as Message-ID of agent email contains -thread_id- in it and thread_id belongs to Mailbox A).
                                        // - FreeScout links this agent's reply to the conversation in Mailbox A instead of creating a new
                                        //   conversation in Mailbox B.
                                        // https://github.com/freescout-help-desk/freescout/issues/5350
                                        $prev_thread = null;
                                    }
                                }

                                if (!$prev_thread) {
                                    $prev_thread = null;
                                    $is_reply = false;
                                }
                            } else {
                                $prev_thread = null;
                                $is_reply = false;
                            }
                        }

                        // A prev thread found by an UNHASHED Message-ID must belong to a conversation
                        // in which the sender participates (see above). If the sender is a stranger,
                        // the prev thread is dropped and the message creates a new conversation.
                        //
                        // A prev thread found by a HASHED Message-ID is kept even if the sender
                        // is a stranger: the hashed Message-ID lets its holder join the conversation
                        // (it is delivered to every recipient of the agent's reply and is easily forwarded).
                        // But a sender who is not in the conversation can only add a message,
                        // but cannot change the customer, CC or BCC (keep_customer).
                        if ($prev_thread) {
                            $sender_trust = $this->getSenderTrust($prev_thread->conversation, $from, $from_header_value, $mailbox->getEmails());

                            if ($sender_trust == self::SENDER_NEW && !$prev_thread_verified) {
                                $this->line('['.date('Y-m-d H:i:s').'] Sender '.$from.' is not a participant of the conversation found by Message-ID. Ignoring the thread.');
                                $prev_thread = null;
                                $is_reply = false;
                            } elseif ($sender_trust != self::SENDER_PARTICIPANT) {
                                // Member of a group the customer wrote to, or a sender listed
                                // only by the unauthenticated Reply-To header: keep the thread,
                                // but do not let the sender replace the customer or change CC.
                                $prev_thread_restricted = true;
                                if ($sender_trust == self::SENDER_REPLY_TO) {
                                    $reply_to_unverified = true;
                                    $this->line('['.date('Y-m-d H:i:s').'] From '.$from_header_value.' is not a participant of the conversation, only Reply-To '.$from.' is. The thread is saved as unverified.');
                                }
                            }
                        }
                    }

                    // Agent's reply to the email notification.
                    // 
                    // If agent forwards email notification to another mailbox, create
                    // a new conversation instead of adding agent's reply to the existing conversation.
                    // https://github.com/freescout-help-desk/freescout/pull/5517
                    // https://github.com/freescout-help-desk/freescout/issues/4515
                    // 
                    // For user replies to email notifications it's allowed to have prev_thread in
                    // another mailbox as conversation can be moved.
                    // https://github.com/freescout-helpdesk/freescout/issues/3455
                    if ($prev_thread && !$message_from_customer) {
                        if (// Subject looks like FWD:
                            preg_match("/^[[:alpha:]]{1,3}\s*:(.*)/i", trim($subject ?? ''))
                            // And reply sent to another mailbox.
                            && $prev_thread->conversation->mailbox_id != $mailbox->id
                        ) {
                            $prev_thread = null;
                            $is_reply = false;
                            $message_from_customer = true;

                            $this->line('['.date('Y-m-d H:i:s').'] Forwarded email notification detected. Creating a new conversation.');
                            break;
                        }
                    }

                    if (!$prev_thread && $i < (count($prev_message_ids)-1)) {
                        // Try another prev_message_id.
                        continue;
                    } else {
                        break;
                    }
                }
            }

            // Get body
            if (!$html_body) {
                // Get body and do not replace :cid with images base64
                $html_body = $message->getHTMLBody(false);
            }
            
            $is_html = true;

            if ($html_body) {
                $body = $html_body;
            } else {
                $is_html = false;
                $body = $message->getTextBody() ?? '';
                $body = htmlspecialchars($body);
            }
            $body = \Helper::utf8Encode($body);

            // We have to fetch absolutely all emails, even with empty body.
            // if (!$body) {
            //     $this->logError('Message body is empty');
            //     $this->setSeen($message, $mailbox);
            //     continue;
            // }

            $to = $this->formatEmailList($message->getTo());

            $cc = $this->formatEmailList($message->getCc());

            // It will always return an empty value as it's Bcc.
            $bcc = $this->formatEmailList($message->getBcc());

            // If existing user forwarded customer's email to the mailbox
            // we are creating a new conversation as if it was sent by the customer.
            if (// Some mail clients to not add "In-Reply-To" header when forwarding emails.
                // https://github.com/freescout-help-desk/freescout/issues/4348
                //$in_reply_to
                // We should use body here, as entire HTML may contain
                // email looking things.
                //&& ($fwd_body = $html_body ?: $message->getTextBody())
                $body
                //&& preg_match("/^(".implode('|', \MailHelper::$fwd_prefixes)."):(.*)/i", $subject, $m) 
                // F:, FW:, FWD:, WG:, De:
                && preg_match("/^[[:alpha:]]{1,3}\s*:(.*)/i", $subject, $m)
                // It can be just "Fwd:"
                //&& !empty($m[1])
                && !$user_id && !$is_reply && !$prev_thread
                // Only if the email has been sent to one mailbox.
                && count($to) == 1 && count($cc) == 0
                // We need to replace also any potential <style></style> tags.
                && preg_match("/^[\s]*".self::FWD_AS_CUSTOMER_COMMAND."/su", strtolower(trim(\Helper::stripTags($body))))
            ) {
                // Try to get "From:" from body.
                $original_sender = $this->getOriginalSenderFromFwd($body);
                
                if ($original_sender) {
                    // Check if sender is the existing active user.
                    // The From header is used, not Reply-To, which anyone can set to a user's address.
                    $sender_is_user = $from_header_value && User::where('status', User::STATUS_ACTIVE)->where('email', $from_header_value)->exists();
                    // Check Alternate emails.
                    // https://github.com/freescout-help-desk/freescout/issues/5047
                    if (!$sender_is_user && $from_header_value) {
                        $alternate_user = User::findByAlternateEmail($from_header_value);
                        $sender_is_user = $alternate_user && $alternate_user->isActive();
                    }
                    
                    if ($sender_is_user) {
                        // Substitute sender.
                        $from = $original_sender;
                        $subject = trim($m[1] ?? $subject);
                        $message_from_customer = true;

                        // Remove @fwd from body.
                        $body = trim(preg_replace("/".self::FWD_AS_CUSTOMER_COMMAND."([\s<]+)/su", '$1', $body));
                    }
                }
            }

            // separateReply() function may distort original HTML if email 
            // is mentioned as <test@example.org> and it will interpret it as a tag.
            // https://github.com/freescout-helpdesk/freescout/issues/4036

            $full_body = $body;

            $body = $this->separateReply($body, $is_html, $is_reply, !$message_from_customer, (($message_from_customer && $prev_thread) ? $prev_thread->getMessageId($mailbox) : ''));

            // Inline images which were referenced only in the quoted part of the email
            // (removed by separateReply()) must not be saved as attachments.
            if ($is_html) {
                $attachments = $this->removeQuotedInlineAttachments($attachments, $full_body, $body);
            }
            $full_body = null;

            // Files which the sender's mail client attached again
            // (already received in this conversation) are not saved again.
            // https://github.com/freescout-help-desk/freescout/issues/5311
            if (config('app.fetch_skip_duplicate_attachments') && $prev_thread && count($attachments)) {
                $attachments = $this->removeDuplicateAttachments($attachments, $prev_thread->conversation_id, $body);
            }

            // Create customers
            $emails = array_merge(
                $this->attrToArray($message->getFrom()), 
                $this->attrToArray($message->getReplyTo()),
                $this->attrToArray($message->getTo()),
                $this->attrToArray($message->getCc()),
                // It will always return an empty value as it's Bcc.
                $this->attrToArray($message->getBcc())
            );
            $this->createCustomers($emails, $mailbox->getEmails());

            $date = $this->attrToDate($message->getDate());

            if ($date) {
                $app_timezone = config('app.timezone');
                if ($app_timezone) {
                    $date->setTimezone($app_timezone);
                }
            }
            $now = now();
            if (!$date || $date->greaterThan($now)) {
                $date = $now;
            }

            $data = \Eventy::filter('fetch_emails.data_to_save', [
                'mailbox'     => $mailbox,
                'message_id'  => $message_id,
                'prev_thread' => $prev_thread,
                'from'        => $from,
                'to'          => $to,
                'cc'          => $cc,
                'bcc'         => $bcc,
                'subject'     => $subject,
                'body'        => $body,
                'attachments' => $attachments,
                'message'     => $message,
                'is_bounce'   => $is_bounce,
                'keep_customer' => $prev_thread_restricted,
                'reply_to_unverified' => $reply_to_unverified,
                'message_from_customer' => $message_from_customer,
                'user'        => $user,
                'date'        => $date,
            ]);

            $new_thread = null;
            if ($message_from_customer) {
                // SAVE CUSTOMER MESSAGE.

                // We should import the message into other mailboxes even if previous thread is set.
                // https://github.com/freescout-helpdesk/freescout/issues/3473
                //if (!$data['prev_thread']) {
                
                // Maybe this email need to be imported also into other mailbox.

                $recipient_emails = array_unique($this->formatEmailList(array_merge(
                    $this->attrToArray($message->getTo()), 
                    $this->attrToArray($message->getCc()), 
                    // It will always return an empty value as it's Bcc.
                    $this->attrToArray($message->getBcc())
                )));
                
                if (count($mailboxes) && count($recipient_emails) > 1) {
                    foreach ($mailboxes as $check_mailbox) {
                        if ($check_mailbox->id == $mailbox->id) {
                            continue;
                        }
                        if (!$check_mailbox->isInActive()) {
                            continue;
                        }
                        foreach ($recipient_emails as $recipient_email) {
                            // No need to check mailbox aliases.
                            if (\App\Email::sanitizeEmail($check_mailbox->email) == $recipient_email) {
                                $this->extra_import[] = [
                                    'mailbox'    => $check_mailbox,
                                    'message'    => $message,
                                    'message_id' => $message_id,
                                ];
                                break;
                            }
                        }
                    }
                }
                //}

                if (\Eventy::filter('fetch_emails.should_save_thread', true, $data) !== false) {
                    // SendAutoReply listener will check bounce flag and will not send an auto reply if this is an auto responder.
                    // The bounce flag has to be set before the thread events are fired,
                    // so it is passed to saveCustomerThread().
                    $new_thread = $this->saveCustomerThread($mailbox, $data['message_id'], $data['prev_thread'], $data['from'], $data['to'], $data['cc'], $data['bcc'], $data['subject'], $data['body'], $data['attachments'], $data['message']->getHeader(), $data['date'], !empty($data['is_bounce']), !empty($data['keep_customer']), !empty($data['reply_to_unverified']));
                } else {
                    $this->line('['.date('Y-m-d H:i:s').'] Hook fetch_emails.should_save_thread returned false. Skipping message.');
                    $this->setSeen($message, $mailbox);
                    return;
                }
            } else {
                // SAVE SUPPORT AGENT MESSAGE.

                // Check if From is the same as user's email.
                // If not we send an email with information to the sender.
                if (!$from_header_value || !$user->hasEmail($from_header_value)) {
                    $this->logError("Sender address {$from_header_value} does not match ".$user->getFullName()." user email: ".$user->email.". Add {$from_header_value} to user's Alternate Emails in the users's profile to allow the user reply from this address.");
                    $this->setSeen($message, $mailbox);

                    // Send "Unable to process your update email" to user
                    SendEmailReplyError::dispatch($from_header_value ?: $from, $user, $mailbox)->onQueue('emails');

                    return;
                }

                // Save user thread only if there is prev_thread set.
                // https://github.com/freescout-helpdesk/freescout/issues/3455
                if (!$prev_thread) {
                    $this->logError("Support agent's reply to the email notification could not be processed as previous thread could not be determined.");
                    $this->setSeen($message, $mailbox);
                    SendEmailReplyError::dispatch($from, $user, $mailbox, __("The conversation you replied to could not be found."))->onQueue('emails');
                    return;
                }

                // Check user access to the mailbox and conversation.
                if (!$user->can('view', $prev_thread->conversation)) {
                    $this->logError("Support agent (ID: ".$user->id.") has no accesss to the conversation #".$prev_thread->conversation->number." anymore and can not reply to the conversation.");
                    $this->setSeen($message, $mailbox);
                    SendEmailReplyError::dispatch($from, $user, $mailbox, __("You no longer have access to the conversation you replied to. Please contact your administrator."))->onQueue('emails');
                    return;
                }

                if (\Eventy::filter('fetch_emails.should_save_thread', true, $data) !== false) {
                    $new_thread = $this->saveUserThread($data['mailbox'], $data['message_id'], $data['prev_thread'], $data['user'], $data['from'], $data['to'], $data['cc'], $data['bcc'], $data['body'], $data['attachments'], $data['message']->getHeader(), $data['date']);
                } else {
                    $this->line('['.date('Y-m-d H:i:s').'] Hook fetch_emails.should_save_thread returned false. Skipping message.');
                    $this->setSeen($message, $mailbox);
                    return;
                }
            }

            if ($new_thread) {
                $this->setSeen($message, $mailbox);
                $this->line('['.date('Y-m-d H:i:s').'] Thread successfully created: '.$new_thread->id);

                // If it was a bounce message, save bounce data.
                if ($message_from_customer && $is_bounce) {
                    $this->saveBounceData($new_thread, $bounced_message_id, $from);
                }
            } else {
                $this->logError('Error occurred processing message');
            }
        } catch (\Exception $e) {
            // The connection may be already closed or timed out (for example when
            // the message is processed in the extra_import loop after disconnect),
            // setSeen() must not break the whole fetching run.
            // https://github.com/freescout-help-desk/freescout/issues/5724
            try {
                $this->setSeen($message, $mailbox);
            } catch (\Exception $e_seen) {
                $this->logError('Could not mark message as seen: '.$e_seen->getMessage());
            }
            if ($e instanceof EmailImportException) {
                $this->logImportError($e, $message, $mailbox);
                if (!$message_from_customer && $user && $e->getMessage() != EmailImportException::UNKNOWN) {
                    $this->sendImportErrorToUser($from_header_value, $user, $message_id, $mailbox);
                }
            } else {
                $this->logError(\Helper::formatException($e));
            }
        }
    }

    // Get prefix as regex (for backward compatibility).
    public function formatMessageIdPrefix($prefix)
    {
        return str_replace('FS_', '(?:FS_)?', $prefix);
    }

    /**
     * Check if the Message-ID is the one FreeScout generated for a reply
     * or an auto reply sent from the mailbox.
     * The Message-ID must be hashed, so it can not be forged.
     */
    public function isOwnReply($message_id, $mailbox)
    {
        $prefixes = [
            $this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_REPLY_TO_CUSTOMER),
            $this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_AUTO_REPLY),
        ];
        preg_match('/^('.implode('|', $prefixes).')\-(\d+)\-([a-z0-9]{16})@/', $message_id ?? '', $m);

        $thread_id = $m[2] ?? null;
        $message_id_hash = $m[3] ?? null;

        if (empty($thread_id) || !\MailHelper::checkMessageIdHash($message_id_hash, \MailHelper::getMessageIdHash($thread_id))) {
            return false;
        }

        // A reply sent from the current mailbox must be skipped.
        // https://github.com/freescout-help-desk/freescout/issues/5368
        $thread = Thread::find($thread_id);

        return $thread && $thread->conversation && $thread->conversation->mailbox_id == $mailbox->id;
    }

    // Try to get "From:" from body.
    public function getOriginalSenderFromFwd($body)
    {
        // https://github.com/freescout-helpdesk/freescout/issues/2672
        $body = preg_replace("/[\"']cid:/", '!', $body);
        // Cut out the command, otherwise it will be recognized as an email.
        $body = preg_replace("/".self::FWD_AS_CUSTOMER_COMMAND."([\s<]+)/isu", '$1', $body);

        // https://github.com/freescout-help-desk/freescout/issues/5480
        // Strip mailto: prefix to avoid false positive match
        $body = preg_replace("/mailto:/i", "", $body);
        // Decode HTML entities so &lt;email&gt; becomes <email>
        $body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, "UTF-8");
        // Strip \@ prefix used in CSS CJK font names (e.g. \@DengXian) to avoid false positive match
        $body = preg_replace("/\\\@/", "", $body);

        // Looks like email texts may appear in attributes:
        // https://github.com/freescout-helpdesk/freescout/issues/276
        // - :test@example.org
        // - <test@example.org>
        // - &lt;test@example.org&gt;
        preg_match("/[\"'<:;]([^\"'<:;!@\s]+@[^\"'>:&@\s]+)[\"'>:&]/", $body, $b);

        $email = $b[1] ?? '';
        // https://github.com/freescout-helpdesk/freescout/issues/2517
        $email = preg_replace("#.*&lt(.*)&gt.*#", "$1", $email);

        return Email::sanitizeEmail($email);
    }

    public function saveBounceData($new_thread, $bounced_message_id, $from)
    {
        // Try to find bounced thread by Message-ID.
        // Message-ID of the bounced email is taken from the incoming (unauthenticated) email,
        // so it must be hashed by FreeScout: the hash is verified the same way as for replies.
        // The bounced thread must also belong to the mailbox the bounce has been fetched from.
        $bounced_thread = null;
        if ($bounced_message_id) {
            $prefixes = [
                $this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_REPLY_TO_CUSTOMER),
                $this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_AUTO_REPLY),
            ];
            preg_match('/^('.implode('|', $prefixes).')\-(\d+)\-([a-z0-9]+)(?:@|$)/', $bounced_message_id, $matches);
            if (!empty($matches[2]) && !empty($matches[3])) {
                // No backward compatibility for unhashed Message-IDs for security reasons.
                if (strlen($matches[3]) == 16
                    && \MailHelper::checkMessageIdHash($matches[3], \MailHelper::getMessageIdHash($matches[2]))
                ) {
                    $candidate_thread = Thread::find($matches[2]);

                    if ($candidate_thread
                        && $candidate_thread->conversation
                        && $new_thread->conversation
                        && (int)$candidate_thread->conversation->mailbox_id === (int)$new_thread->conversation->mailbox_id
                    ) {
                        $bounced_thread = $candidate_thread;
                    } else {
                        $this->line('['.date('Y-m-d H:i:s').'] Bounced thread does not belong to the mailbox the bounce was fetched from: '.$bounced_message_id);
                    }
                } else {
                    $this->line('['.date('Y-m-d H:i:s').'] Invalid hash in the bounced Message-ID: '.$bounced_message_id);
                }
            }
        }

        $status_data = [
            'is_bounce' => true,
        ];
        if ($bounced_thread) {
            $status_data['bounce_for_thread'] = $bounced_thread->id;
            $status_data['bounce_for_conversation'] = $bounced_thread->conversation_id;
        }

        $new_thread->updateSendStatusData($status_data);
        $new_thread->save();

        // Update status of the original message and create log record.
        if ($bounced_thread) {
            $bounced_thread->send_status = SendLog::STATUS_DELIVERY_ERROR;

            $status_data = [
                'bounced_by_thread'       => $new_thread->id,
                'bounced_by_conversation' => $new_thread->conversation_id,
                // todo.
                // 'bounce_info' => [
                // ]
            ];

            $bounced_thread->updateSendStatusData($status_data);
            $bounced_thread->save();

            // Bounces can be soft and hard, for now log both as STATUS_DELIVERY_ERROR.
            SendLog::log($bounced_thread->id, null, $from, SendLog::MAIL_TYPE_EMAIL_TO_CUSTOMER, SendLog::STATUS_DELIVERY_ERROR, $bounced_thread->created_by_customer_id, null, 'Message bounced');
        }
    }

    public function logError($message, $properties = [])
    {
        $this->error('['.date('Y-m-d H:i:s').'] '.$message);

        $mailbox_name = '';
        if ($this->mailbox) {
            $mailbox_name = $this->mailbox->name;
        }

        try {
            activity()
                ->withProperties([
                    'error'   => $message,
                    'mailbox' => $mailbox_name,
                ] + $properties)
                ->useLog(\App\ActivityLog::NAME_EMAILS_FETCHING)
                ->log(\App\ActivityLog::DESCRIPTION_EMAILS_FETCHING_ERROR);
        } catch (\Exception $e) {
            // Do nothing
        }
    }

    /**
     * Log an email which could not be imported along with the data needed to import it again.
     * https://github.com/freescout-help-desk/freescout/issues/5982
     */
    public function logImportError($e, $message, $mailbox)
    {
        $properties = $this->getRetryProperties($message, $mailbox, $e->getMessage() != EmailImportException::UNKNOWN);

        // The message is always the same, the reason is in the App Logs.
        $this->logError($e->getMessage(), $properties);

        if ($e->getMessage() != EmailImportException::ATTACHMENTS) {
            return;
        }

        try {
            // Send an alert only once, until attachments are stored again.
            if (!\Option::get('alert_fetch') || \Option::get('alert_attachment_storage_sent', false, true, false)) {
                return;
            }

            $text = 'An email has not been imported because its attachments could not be stored. Please check the attachments storage and <a href="'.route('logs', ['name' => 'fetch_errors']).'">fetching logs</a>: they contain a command to import each such email again.';
            if (!empty($properties['retry_command'])) {
                $text .= '<br/><br/>Command for this email:<br/>'.htmlspecialchars($properties['retry_command']);
            }
            \MailHelper::sendAlertMail($text, 'Attachment Storage Problems');

            // Only after the alert has been queued, otherwise nobody would be alerted.
            \Option::set('alert_attachment_storage_sent', true);
        } catch (\Throwable $e_alert) {
            \Helper::logException($e_alert, '[FetchEmails::logImportError()] Alert has not been sent.');
        }
    }

    /**
     * Tell the user that the reply sent by email has not been imported.
     */
    protected function sendImportErrorToUser($email, $user, $message_id, $mailbox)
    {
        // The same email is processed by each fetching if all emails are fetched, not only unread ones.
        $cache_key = 'import_error_sent_'.md5($mailbox->id.'_'.$message_id);

        try {
            if (\Cache::has($cache_key)) {
                return;
            }
            SendEmailReplyError::dispatch($email, $user, $mailbox, __("Your reply could not be saved and has not been sent. Your administrator can import it again."))->onQueue('emails');
            \Cache::put($cache_key, true, now()->addDays(30));
        } catch (\Throwable $e) {
            \Helper::logException($e, '[FetchEmails::sendImportErrorToUser()]');
        }
    }

    /**
     * Remember UIDVALIDITY returned by the mail server when the folder was selected.
     */
    protected function setUidvalidity($folder, $status)
    {
        if (is_array($status) && !empty($status['uidvalidity'])) {
            $this->uidvalidities[$folder->path] = (int)$status['uidvalidity'];
        }
    }

    /**
     * Data allowing to find the email on the mail server and to import it again.
     * The command is added only if everything it needs is known.
     */
    public function getRetryProperties($message, $mailbox, $add_command = true)
    {
        $properties = [
            'source_mailbox_id'      => $this->mailbox->id ?? $mailbox->id,
            'destination_mailbox_id' => $mailbox->id,
        ];

        // Emails fetched via POP3 have no permanent IDs.
        // They are imported by the next fetching, as they are not marked as seen on the server.
        if (($this->mailbox ?: $mailbox)->in_protocol != Mailbox::IN_PROTOCOL_IMAP) {
            return $properties;
        }

        $properties['imap_uid'] = (int)$message->getUid();
        try {
            $folder_path = $message->getFolderPath();
        } catch (\TypeError $e) {
            // The path is empty if the connection to the mail server has been lost.
            return $properties;
        }
        $properties['imap_folder'] = \Helper::mbConvertEncoding($folder_path, 'UTF-8', 'UTF7-IMAP');
        // The server is not asked again, as the connection may be the reason of the error.
        if (!empty($this->uidvalidities[$folder_path])) {
            $properties['imap_uidvalidity'] = $this->uidvalidities[$folder_path];
        }

        if ($add_command && $properties['imap_uid'] && !empty($properties['imap_uidvalidity'])) {
            // escapeshellarg() removes non-ASCII characters if the locale is not UTF-8.
            $properties['retry_command'] = 'php artisan freescout:retry-email'
                .' --mailbox='.$properties['source_mailbox_id']
                ." --folder='".str_replace("'", "'\\''", $properties['imap_folder'])."'"
                .' --uidvalidity='.$properties['imap_uidvalidity']
                .' --uid='.$properties['imap_uid']
                .' --destination='.$properties['destination_mailbox_id'];
        }

        return $properties;
    }

    /**
     * Check if the email address participates in the conversation: it is
     * the customer, one of the customer's emails or is mentioned in From, To,
     * Cc or Bcc of any of the conversation's threads.
     *
     * @param Conversation $conversation
     * @param string       $email
     *
     * @return bool
     */
    public function isConversationParticipant($conversation, $email)
    {
        $email = Email::sanitizeEmail($email);

        if (!$conversation || !$email) {
            return false;
        }

        $same = function ($value) use ($email) {
            return $value && Email::sanitizeEmail($value) === $email;
        };
        $any = function ($values) use ($same) {
            foreach ((array)$values as $value) {
                if ($same($value)) {
                    return true;
                }
            }
            return false;
        };

        if ($same($conversation->customer_email)
            || $any($conversation->getCcArray())
            || $any($conversation->getBccArray())
        ) {
            return true;
        }

        if ($conversation->customer_id
            && Email::where('customer_id', $conversation->customer_id)->where('email', $email)->exists()
        ) {
            return true;
        }

        $threads = Thread::select(['id', 'from', 'to', 'cc', 'bcc'])
            ->where('conversation_id', $conversation->id)
            ->whereIn('type', [Thread::TYPE_MESSAGE, Thread::TYPE_CUSTOMER])
            ->where('state', Thread::STATE_PUBLISHED)
            ->get();

        foreach ($threads as $thread) {
            if ($same($thread->from)
                || $any($thread->getTo())
                || $any($thread->getCc())
                || $any($thread->getBcc())
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decide how much a sender of an email found by an unhashed Message-ID is trusted.
     * Reply-To can be set by anyone, so only the From header gives full trust.
     *
     * @param Conversation $conversation
     * @param string       $from       Sender used by FreeScout (Reply-To first, then From).
     * @param string       $from_header_value  Address from the From header.
     * @param array        $own_emails Mailbox email and aliases.
     *
     * @return int
     */
    public function getSenderTrust($conversation, $from, $from_header_value, $own_emails = [])
    {
        $from_header_value = Email::sanitizeEmail($from_header_value);
        $from_email = Email::sanitizeEmail($from);

        // The From header is absent or the same: nothing to distinguish.
        if (!$from_header_value || $from_header_value === $from_email) {
            if ($this->isConversationParticipant($conversation, $from)) {
                return self::SENDER_PARTICIPANT;
            }
            return $this->isConversationColleague($conversation, $from, $own_emails) ? self::SENDER_COLLEAGUE : self::SENDER_NEW;
        }

        if ($this->isConversationParticipant($conversation, $from_header_value)) {
            return self::SENDER_PARTICIPANT;
        }
        if ($this->isConversationParticipant($conversation, $from)) {
            return self::SENDER_REPLY_TO;
        }
        if ($this->isConversationColleague($conversation, $from_header_value, $own_emails)) {
            return self::SENDER_COLLEAGUE;
        }

        return self::SENDER_NEW;
    }

    /**
     * Check if the email address is on a trusted internal domain (APP_TRUSTED_REPLY_DOMAINS)
     * and someone on the customer side of the conversation has an address on the same domain:
     * the customer, the customer's emails or addresses mentioned in customer's emails
     * (From, To, Cc, Bcc), except for the mailbox's own addresses.
     *
     * It is used for replies from members of a group (Google Group, distribution list)
     * the customer wrote to: such members are not listed in the conversation directly
     * and the group membership can not be checked. A conversation found this way must
     * not change its customer or CC.
     * https://github.com/freescout-help-desk/freescout/issues/5898
     *
     * @param Conversation $conversation
     * @param string       $email
     * @param array        $own_emails  Mailbox email and aliases
     *
     * @return bool
     */
    public function isConversationColleague($conversation, $email, $own_emails = [])
    {
        $email = Email::sanitizeEmail($email);

        if (!$conversation || !$email || !strstr($email, '@')) {
            return false;
        }

        $domain = strtolower(substr(strrchr($email, '@'), 1));
        $trusted_domains = array_map('strtolower', (array)config('app.trusted_reply_domains'));
        if (!$domain || !in_array($domain, $trusted_domains)) {
            return false;
        }

        $own_emails = array_map('strtolower', array_filter(array_map([Email::class, 'sanitizeEmail'], (array)$own_emails)));

        $emails = array_merge(
            [$conversation->customer_email],
            $conversation->getCcArray(),
            $conversation->getBccArray()
        );

        if ($conversation->customer_id) {
            $emails = array_merge(
                $emails,
                Email::where('customer_id', $conversation->customer_id)->pluck('email')->toArray()
            );
        }

        $threads = Thread::select(['id', 'from', 'to', 'cc', 'bcc'])
            ->where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_CUSTOMER)
            ->where('state', Thread::STATE_PUBLISHED)
            ->get();

        foreach ($threads as $thread) {
            $emails = array_merge(
                $emails,
                [$thread->from],
                (array)$thread->getTo(),
                (array)$thread->getCc(),
                (array)$thread->getBcc()
            );
        }

        foreach ($emails as $value) {
            $value = strtolower((string)Email::sanitizeEmail($value));
            if (!$value || in_array($value, $own_emails) || !strstr($value, '@')) {
                continue;
            }
            if (strtolower(substr(strrchr($value, '@'), 1)) === $domain) {
                return true;
            }
        }

        return false;
    }

    /**
     * Save email from customer as thread.
     */
    public function saveCustomerThread($mailbox, $message_id, $prev_thread, $from, $to, $cc, $bcc, $subject, $body, $attachments, $headers, $date, $is_bounce = false, $keep_customer = false, $reply_to_unverified = false)
    {
        // Fetch date & time setting.
        $use_mail_date_on_fetching = config('app.use_mail_date_on_fetching');

        // Find conversation.
        $new = false;
        $conversation = null;
        $prev_customer_id = null;
        if ($use_mail_date_on_fetching) {
            $now = $date->format('Y-m-d H:i:s');
        } else {
            $now = date('Y-m-d H:i:s');
        }
        $conv_cc = $cc;
        $prev_conv_cc = $conv_cc;
        // To addresses which are added to the conversation CC.
        $new_cc = array_diff($to, $mailbox->getEmails());

        // Customers are created before with email and name
        $customer = Customer::create($from);
        if ($prev_thread) {
            $conversation = $prev_thread->conversation;

            // The sender is not listed in the conversation (a member of a group the customer wrote to):
            // To and Cc of the email are not trusted, so the conversation CC stays as it was.
            // https://github.com/freescout-help-desk/freescout/issues/5898
            if ($keep_customer) {
                $conv_cc = $conversation->getCcArray();
                $prev_conv_cc = $conv_cc;
                $new_cc = [];
            }

            // If reply came from another customer: change customer, add original as CC.
            // If FreeScout will not change the customer, the reply will be shown 
            // as coming from the original customer (not the real sender) and cause confusion.
            // Below after events are fired we roll customer back.
            if ($conversation->customer_id != $customer->id) {
                $prev_customer_id = $conversation->customer_id;
                $prev_customer_email = $conversation->customer_email;

                // Do not add to CC emails from the original's BCC
                if (!in_array($conversation->customer_email, $conversation->getBccArray())) {
                    $conv_cc[] = $conversation->customer_email;
                }
                $conversation->customer_id = $customer->id;
            }
        } else {
            // Create conversation
            $new = true;

            $conversation = new Conversation();
            $conversation->type = Conversation::TYPE_EMAIL;
            $conversation->state = Conversation::STATE_PUBLISHED;
            $conversation->subject = $subject;
            $conversation->setPreview($body);
            $conversation->mailbox_id = $mailbox->id;
            $conversation->customer_id = $customer->id;
            $conversation->created_by_customer_id = $customer->id;
            $conversation->source_via = Conversation::PERSON_CUSTOMER;
            $conversation->source_type = Conversation::SOURCE_TYPE_EMAIL;
            $conversation->created_at = $now;
        }

        $prev_has_attachments = $conversation->has_attachments;
        // Update has_attachments only if email has attachments AND conversation hasn't has_attachments already set
        // Prevent to set has_attachments value back to 0 if the new reply doesn't have any attachment
        if (!$conversation->has_attachments && count($attachments)) {
            // Later we will check which attachments are embedded.
            $conversation->has_attachments = true;
        }

        // Save extra recipients to CC, but do not add the mailbox itself as a CC.
        $conversation->setCc(array_merge($conv_cc, $new_cc));
        // BCC should keep BCC of the first email,
        // so we change BCC only if it contains emails.
        if ($bcc && !$keep_customer) {
            $conversation->setBcc($bcc);
        }
        $conversation->customer_email = $from;
        // Reply from customer makes conversation active.
        // If conversation is marked as Spam the status does not change.
        // https://github.com/freescout-help-desk/freescout/issues/5005
        if (!$conversation->isActive() && !$conversation->isSpam()) {
            $conversation->status = \Eventy::filter('conversation.status_changing', Conversation::STATUS_ACTIVE, $conversation);
        }

        $conversation->setLastReplyAt($now, Conversation::PERSON_CUSTOMER);
        $conversation->last_reply_from = Conversation::PERSON_CUSTOMER;
        // Reply from customer to deleted conversation should undelete it.
        if ($conversation->state == Conversation::STATE_DELETED) {
            $conversation->state = Conversation::STATE_PUBLISHED;
        }
        // Set folder id
        $conversation->updateFolder();

        // Thread
        $thread = new Thread();
        $thread->user_id = $conversation->user_id;
        $thread->type = Thread::TYPE_CUSTOMER;
        $thread->status = $conversation->status;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->message_id = $message_id;
        $thread->headers = $this->headerToStr($headers);
        $thread->body = $body;
        $thread->from = $from;
        $thread->setTo($to);
        $thread->setCc($cc);
        $thread->setBcc($bcc);
        $thread->source_via = Thread::PERSON_CUSTOMER;
        $thread->source_type = Thread::SOURCE_TYPE_EMAIL;
        $thread->customer_id = $customer->id;
        $thread->created_by_customer_id = $customer->id;
        $thread->created_at = $now;
        $thread->updated_at = $now;
        if ($new) {
            $thread->first = true;
        }
        if ($reply_to_unverified) {
            // Shown to agents as a warning.
            $thread->setMeta('rtu', true);
        }
        if ($is_bounce) {
            // Mark the thread as a bounce before CustomerCreatedConversation / CustomerReplied
            // events are fired, otherwise listeners (SendAutoReply) do not see the flag
            // and send an auto reply to a bounce.
            // The rest of the bounce data is saved later in saveBounceData().
            $thread->updateSendStatusData(['is_bounce' => true]);
        }
        $this->saveConversationThread($conversation, $thread, $attachments, $prev_has_attachments);

        // Update conversation here if needed.
        if ($new) {
            $conversation = \Eventy::filter('conversation.created_by_customer', $conversation, $thread, $customer);
        } else {
            $conversation = \Eventy::filter('conversation.customer_replied', $conversation, $thread, $customer);
        }
        // save() will check if something in the model has changed. If it hasn't it won't run a db query.
        $conversation->save();

        // Update folders counters
        $conversation->mailbox->updateFoldersCounters();

        if ($new) {
            event(new CustomerCreatedConversation($conversation, $thread));
            \Eventy::action('conversation.created_by_customer', $conversation, $thread, $customer);
        } else {
            event(new CustomerReplied($conversation, $thread));
            \Eventy::action('conversation.customer_replied', $conversation, $thread, $customer);
        }

        // Simply returning original customer is disabled for better security:
        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-j49f-9g94-3wh4

        // Change customer when reply to the conversation from a completely new email is received.
        // Check From, To, Cc and Bcc in all previous threads.
        if ($prev_customer_id) {
            // A sender who is not listed in the conversation never replaces the customer.
            $change_customer = !$keep_customer;

            $prev_threads = Thread::select(['id', 'from', 'to', 'cc', 'bcc'])
                ->where('conversation_id', $conversation->id)
                ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE])
                ->get();

            foreach ($prev_threads as $prev_thread) {
                if (!$change_customer) {
                    break;
                }
                if ($prev_thread->id == $thread->id) {
                    continue;
                }

                // Sender has been already mentioned in the conversation -
                // no need to change the customer.
                if ($prev_thread->from == $from
                    || in_array($from, $prev_thread->getTo())
                    || in_array($from, $prev_thread->getCc())
                    || in_array($from, $prev_thread->getBcc())
                ) {
                    $change_customer = false;
                    break;
                }
            }

            if ($change_customer) {
                event(new ConversationCustomerChanged($conversation, $prev_customer_id, $prev_customer_email, null, $customer));
            } else {
                // Return original customer back.
                $conversation->customer_id = $prev_customer_id;
                $conversation->customer_email = $prev_customer_email;
                $conversation->setCc(array_merge($prev_conv_cc, $new_cc));
                $conversation->save();
            }
        }

        return $thread;
    }

    /**
     * Save email reply from user as thread.
     */
    public function saveUserThread($mailbox, $message_id, $prev_thread, $user, $from, $to, $cc, $bcc, $body, $attachments, $headers, $date)
    {
        // fetch time setting.
        $use_mail_date_on_fetching = config('app.use_mail_date_on_fetching');

        $conversation = null;
        if ($use_mail_date_on_fetching) {
            $now = $date;
        } else {
            $now = date('Y-m-d H:i:s');
        }
        $user_id = $user->id;

        $conversation = $prev_thread->conversation;
        // Determine assignee.
        switch ($mailbox->ticket_assignee) {
            case Mailbox::TICKET_ASSIGNEE_ANYONE:
                $conversation->user_id = Conversation::USER_UNASSIGNED;
                break;
            case Mailbox::TICKET_ASSIGNEE_REPLYING_UNASSIGNED:
                if (!$conversation->user_id) {
                    $conversation->user_id = $user_id;
                }
                break;
            case Mailbox::TICKET_ASSIGNEE_REPLYING:
                $conversation->user_id = $user_id;
                break;
            case Mailbox::TICKET_ASSIGNEE_KEEP_CURRENT:
                // Do nothing.
                break;
        }

        $prev_has_attachments = $conversation->has_attachments;
        if (!$conversation->has_attachments && count($attachments)) {
            // Later we will check which attachments are embedded.
            $conversation->has_attachments = true;
        }

        // Save extra recipients to CC
        $conv_cc = $conversation->getCcArray();
        $conversation->setCc(array_merge($cc, $to));
        $conversation->setBcc($bcc);

        // Respect mailbox settings for "Status After Replying
        $prev_status = $conversation->status;
        $new_status = ($mailbox->ticket_status == Mailbox::TICKET_STATUS_KEEP_CURRENT ? $conversation->status : $mailbox->ticket_status);
        if ($new_status != $prev_status) {
            $conversation->setStatus($new_status, $user, $update_folder = false);
        }
        $conversation->last_reply_at = $now;
        $conversation->last_reply_from = Conversation::PERSON_USER;
        $conversation->user_updated_at = $now;
        // Set folder id
        $conversation->updateFolder();

        // Set CC for the thread to send user reply to CCed emails also.
        if ($conv_cc) {
            $cc = array_merge($cc, $conv_cc);
        }

        // Thread
        $thread = new Thread();
        $thread->user_id = $conversation->user_id;
        $thread->type = Thread::TYPE_MESSAGE;
        $thread->status = $conversation->status;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->message_id = $message_id;
        $thread->headers = $this->headerToStr($headers);
        $thread->body = $body;
        $thread->from = $from;
        // To must be customer's email
        $thread->setTo([$conversation->customer_email]);
        $thread->setCc($cc);
        $thread->setBcc($bcc);
        $thread->source_via = Thread::PERSON_USER;
        $thread->source_type = Thread::SOURCE_TYPE_EMAIL;
        $thread->customer_id = $conversation->customer_id;
        $thread->created_by_user_id = $user_id;
        $thread->created_at = $now;
        $thread->updated_at = $now;
        $this->saveConversationThread($conversation, $thread, $attachments, $prev_has_attachments, $user_id);

        // Update folders counters
        $conversation->mailbox->updateFoldersCounters();

        if ($new_status != $prev_status) {
            \Eventy::action('conversation.status_changed', $conversation, $user, true, $prev_status);
        }

        event(new UserReplied($conversation, $thread));
        \Eventy::action('conversation.user_replied', $conversation, $thread);

        return $thread;
    }

    /**
     * Save the conversation and the thread along with the attachments: either everything or nothing.
     * Otherwise if an attachment can not be stored, the conversation contains an incomplete message.
     * https://github.com/freescout-help-desk/freescout/issues/5982
     */
    protected function saveConversationThread($conversation, $thread, $attachments, $prev_has_attachments, $user_id = null)
    {
        $saved_attachments = [];
        $attachment_ids = [];
        $image_ids = [];

        // Attachments are stored before starting the transaction, as uploading files
        // to a remote storage may be slow and the conversation must not be locked all that time.
        try {
            $saved_attachments = $this->saveAttachments($attachments, null);
            foreach ($saved_attachments as $saved_attachment) {
                $attachment_ids[] = $saved_attachment['attachment']->id;
            }
            if ($saved_attachments) {
                // After attachments saved to the disk we can replace cids in body (for PLAIN and HTML body)
                $thread->body = $this->replaceCidsWithAttachmentUrls($thread->body, $saved_attachments, $conversation, $prev_has_attachments);
            }
            $thread->body = Thread::replaceBase64ImagesWithAttachments($thread->body, $user_id, null, $image_ids);
        } catch (\Throwable $e) {
            \Helper::logException($e, '[FetchEmails::saveConversationThread()]');
            $this->deleteSavedAttachments(array_merge($attachment_ids, $image_ids));
            throw new EmailImportException($e instanceof \PDOException ? EmailImportException::DATABASE : EmailImportException::ATTACHMENTS, 0, $e);
        }

        foreach ($saved_attachments as $saved_attachment) {
            if (!$saved_attachment['attachment']->embedded) {
                $thread->has_attachments = true;
                break;
            }
        }

        $attachment_ids = array_merge($attachment_ids, $image_ids);
        $this->saveToDatabase($conversation, $thread, $attachment_ids);

        // Attachments are stored successfully, so the next problem needs a new alert.
        try {
            if ($attachment_ids && \Option::get('alert_attachment_storage_sent', false, true, false)) {
                \Option::set('alert_attachment_storage_sent', false);
            }
        } catch (\Throwable $e) {
            // The email is already saved.
            \Helper::logException($e, '[FetchEmails::saveConversationThread()]');
        }
    }

    /**
     * Save the conversation and the thread in one transaction and link the stored attachments to them.
     * The attachments are deleted only if it is certain that the email has not been saved.
     */
    protected function saveToDatabase($conversation, $thread, $attachment_ids)
    {
        $level = \DB::transactionLevel();
        $committing = false;

        try {
            \DB::beginTransaction();

            // save() returns false if saving has been cancelled by a listener.
            if (!$conversation->save()) {
                throw new \RuntimeException('Conversation has not been saved');
            }
            $thread->conversation_id = $conversation->id;
            if (!$thread->save()) {
                throw new \RuntimeException('Thread has not been saved');
            }
            if ($attachment_ids) {
                Attachment::whereIn('id', $attachment_ids)->update(['thread_id' => $thread->id]);
            }

            $committing = true;
            \DB::commit();
            return;
        } catch (\Throwable $e) {
            // Processed below.
        }

        $connected = $this->isDbConnected();
        $this->closeTransaction($level);
        $exists = null;
        try {
            // Another process may have imported the same email in the meantime.
            $exists = Thread::where('message_id', $thread->message_id)->useWritePdo()->value('id');
        } catch (\Throwable $e_exists) {
            $connected = false;
        }

        // An error before the commit always means that nothing has been saved.
        if ($committing) {
            if ($exists && $exists == $thread->id) {
                // The error occurred after the commit, for example in a listener.
                \Helper::logException($e, '[FetchEmails::saveToDatabase()] The email has been saved.');
                return;
            }
            if (!$connected) {
                \Helper::logException($e, '[FetchEmails::saveToDatabase()] Attachments are kept, IDs: '.implode(', ', $attachment_ids).'.');
                throw new EmailImportException(EmailImportException::UNKNOWN, 0, $e);
            }
        }

        $this->deleteSavedAttachments($attachment_ids);

        if ($exists) {
            throw $e;
        }

        \Helper::logException($e, '[FetchEmails::saveToDatabase()]');
        throw new EmailImportException(EmailImportException::DATABASE, 0, $e);
    }

    /**
     * DB::select() can not be used here, as it reconnects automatically.
     */
    protected function isDbConnected()
    {
        try {
            return (bool)\DB::connection()->getPdo()->query('SELECT 1');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Roll back the failed transaction, so that the next emails can be saved.
     */
    protected function closeTransaction($level)
    {
        try {
            if (\DB::transactionLevel() > $level) {
                \DB::rollBack($level);
            }
        } catch (\Throwable $e) {
            // The connection has been lost, so the server rolls back the transaction.
            try {
                \DB::reconnect();
            } catch (\Throwable $e_reconnect) {
                \Helper::logException($e_reconnect, '[FetchEmails::closeTransaction()]');
            }
        }
    }

    /**
     * Delete attachments saved by the import which has failed.
     */
    protected function deleteSavedAttachments($attachment_ids, $thread_id = null)
    {
        try {
            Attachment::deleteUnused($attachment_ids, $thread_id);
        } catch (\Throwable $e) {
            // The original error is more important.
            \Helper::logException($e, '[FetchEmails::deleteSavedAttachments()] Attachment IDs: '.implode(', ', $attachment_ids).'.');
        }
    }

    /**
     * Save attachments from email. If one of them can not be saved, none is kept.
     *
     * @param array    $attachments
     * @param int|null $thread_id
     *
     * @return array
     */
    public function saveAttachments($email_attachments, $thread_id)
    {
        $created_attachments = [];
        $created_ids = [];
        foreach ($email_attachments as $email_attachment) {
            try {
                $created_attachment = Attachment::create(
                    $this->processAttachmentName($email_attachment->getName()),
                    $email_attachment->getMimeType(),
                    Attachment::typeNameToInt($email_attachment->getType()),
                    $email_attachment->getContent(),
                    $uploaded_file = '',
                    $embedded = false,
                    $thread_id
                );
            } catch (\Throwable $e) {
                $this->deleteSavedAttachments($created_ids, $thread_id);
                throw $e;
            }
            if ($created_attachment) {
                $created_ids[] = $created_attachment->id;
                $created_attachments[] = [
                    'imap_attachment' => $email_attachment,
                    'attachment'      => $created_attachment,
                ];
            }
        }

        return $created_attachments;
    }

    /**
     * Remove inline images which are referenced (by cid) only in the quoted part
     * of the email, i.e. in the part which has been cut off by separateReply().
     * Otherwise such images become orphaned attachments of the thread.
     *
     * @param mixed  $attachments
     * @param string $full_body   Body before separateReply().
     * @param string $reply_body  Body after separateReply().
     *
     * @return array
     */
    public function removeQuotedInlineAttachments($attachments, $full_body, $reply_body)
    {
        $result = [];

        foreach ($attachments as $attachment) {
            $cid = trim((string)($attachment->id ?? ''), '<> ');

            if ($cid !== ''
                && stripos((string)($attachment->content_type ?? ''), 'image/') === 0
                && stripos($full_body, 'cid:'.$cid) !== false
                && stripos($reply_body, 'cid:'.$cid) === false
            ) {
                // Referenced only in the quoted text.
                continue;
            }

            $result[] = $attachment;
        }

        return $result;
    }

    /**
     * Remove attachments which are byte-identical to an attachment already
     * received in the conversation. Inline images referenced in the body of
     * the new message are kept: the message shows them.
     *
     * @param mixed  $attachments
     * @param int    $conversation_id
     * @param string $body Body of the new message (after separateReply()).
     *
     * @return array
     */
    public function removeDuplicateAttachments($attachments, $conversation_id, $body)
    {
        // Drafts and internal notes are not part of the email exchange.
        $thread_ids = Thread::where('conversation_id', $conversation_id)
            ->where('state', '!=', Thread::STATE_DRAFT)
            ->where('type', '!=', Thread::TYPE_NOTE)
            ->select('id');

        $existing = Attachment::whereIn('thread_id', $thread_ids)
            ->where('removed_from_draft', false)
            ->get();

        if (!count($existing)) {
            return $attachments;
        }

        $existing_hashes = [];
        $result = [];

        foreach ($attachments as $attachment) {
            $cid = trim((string)($attachment->id ?? ''), '<> ');

            if ($cid !== '' && stripos((string)$body, 'cid:'.$cid) !== false) {
                // Shown in the new message.
                $result[] = $attachment;
                continue;
            }

            $content = (string)$attachment->getContent();
            $hash = null;
            $duplicate = false;
            // Only files of the same size are read and compared.
            foreach ($existing->where('size', strlen($content)) as $existing_attachment) {
                if (!isset($existing_hashes[$existing_attachment->id])) {
                    $existing_hashes[$existing_attachment->id] = $existing_attachment->fileExists()
                        ? md5((string)$existing_attachment->getFileContents())
                        : '';
                }
                if ($hash === null) {
                    $hash = md5($content);
                }
                if ($existing_hashes[$existing_attachment->id] !== ''
                    && hash_equals($existing_hashes[$existing_attachment->id], $hash)
                ) {
                    $duplicate = true;
                    break;
                }
            }

            if (!$duplicate) {
                $result[] = $attachment;
            }
        }

        return $result;
    }

    public function processAttachmentName($name)
    {
        // Fix for Webklex/laravel-imap.
        // https://github.com/freescout-helpdesk/freescout/issues/2782
        if (\Str::startsWith($name, '=?')) {
            $name_decoded = \MailHelper::imapUtf8($name);

            if ($name_decoded) {
                return $name_decoded;
            }
        }

        return $name;
    }

    /**
     * Separate reply in the body.
     *
     * @param string $body
     *
     * @return string
     */
    public function separateReply($body, $is_html, $is_reply, $user_reply_to_notification = false, $prev_message_id = '')
    {
        $cmp_reply_length_desc = function ($a, $b) {
            if (mb_strlen($a) == mb_strlen($b)) {
                return 0;
            }

            return (mb_strlen($a) < mb_strlen($b)) ? -1 : 1;
        };

        $result = '';

        // Can fix broken HTML, remove sensitive parts and etc.
        $body = \Eventy::filter('fetch_emails.separate_reply.preprocess_body', $body ?? '');

        if ($is_html) {
            // Remove Outlook "downlevel-revealed" conditional comments (<![if !vml]>...<![endif]>),
            // preserving the data inside. Otherwise DOMDocument turns them into escaped text.
            $body = preg_replace('/<!\[(?:if\s[^\]]*|endif)\]>/i', '', $body) ?: $body;

            // Extract body content from HTML

            // Proton has it's own unique way of placing replies:
            // https://github.com/freescout-help-desk/freescout/issues/4537#issuecomment-2629836738
            if ($is_reply
                && ($protonmail_quote_pos = mb_strpos($body, '<div class="protonmail_quote">'))
                && ($html_pos = mb_strpos($body, '<html'))
                && $protonmail_quote_pos < $html_pos
            ) {
                $body = mb_substr($body, 0, $protonmail_quote_pos);
            }

            // Split by <html>
            $htmls = [];
            preg_match_all("/<html[^>]*>(.*?)<\/html>/is", $body, $htmls);

            // Some clients (e.g. Yahoo Android) top-post the customer's new reply as plain
            // HTML fragments before the first <html> block, which wraps only the quoted
            // prior message. Here we prepend that pre-<html> content so it enters $result and the
            // reply-separator logic can extract it correctly.
            // https://github.com/freescout-help-desk/freescout/issues/5409
            if (!empty($htmls[0])) {
                $first_html_pos = mb_stripos($body, '<html');
                if ($first_html_pos > 0) {
                    $pre_html = mb_substr($body, 0, $first_html_pos);
                    if (trim(strip_tags($pre_html))) {
                        $result .= $pre_html;
                    }
                }
            }

            if (empty($htmls[0])) {
                $htmls[0] = [$body];
            }
            foreach ($htmls[0] as $html) {
                // One body.
                $dom = new \DOMDocument();
                libxml_use_internal_errors(true);
                //$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
                //$dom->loadHTML(\Helper::mbConvertEncodingHtmlEntities($html));
                $dom->loadHTML(\Symfony\Polyfill\Mbstring\Mbstring::mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8') ?: $html, $this->getLoadHtmlOptions($html));
                libxml_use_internal_errors(false);
                $bodies = $dom->getElementsByTagName('body');
                if ($bodies->length == 1) {
                    $body_el = $bodies->item(0);
                    $html = $dom->saveHTML($body_el);
                }
                preg_match("/<body[^>]*>(.*?)<\/body>/is", $html, $matches);
                if (count($matches)) {
                    $result .= $matches[1];
                }
            }
            if (!$result) {
                $result = $body;
            }
        } else {
            $result = nl2br($body ?? '');
        }

        // This is reply, we need to separate reply text from old text
        if ($is_reply) {
            // Check all separators and choose the shortest reply
            $reply_bodies = [];

            // When a customer replies in Gmail inline (writes answers between
            // the quoted paragraphs) the new text is located inside
            // <div class="gmail_quote"> among the quoted blocks, and all separators
            // (Gmail's one, fsReplyAbove, hashed separator, etc.) are found inside
            // the quote too, so any of them would cut off the customer's answers.
            // In such case the body is left as is.
            // https://github.com/freescout-help-desk/freescout/issues/5825
            if ($is_html && !$user_reply_to_notification && $this->hasGmailInlineReply($result)) {
                return $result;
            }

            $reply_separators = Mail::$alternative_reply_separators;

            if (!empty($this->mailbox->before_reply)) {
                $reply_separators[] = $this->mailbox->before_reply;
            }

            // If user replied to the email notification use only predefined reply separator.
            // https://github.com/freescout-helpdesk/freescout/issues/3580
            if ($user_reply_to_notification && strstr($result, \MailHelper::REPLY_SEPARATOR_NOTIFICATION)) {
                $reply_separators = [\MailHelper::REPLY_SEPARATOR_NOTIFICATION];
            }

            // Try to separate customer reply using hashed reply separator.
            // No other reply separators are used in this case.
            // In this case some extra text may appear below customer's reply:
            //     On Thu, Jan 4, 2024 at 8:41 AM John Doe | Demo <test@example.org> wrote:
            if (config('app.alternative_reply_separation')) {
                if (!$user_reply_to_notification && $prev_message_id) {
                    $hashed_reply_separator = \MailHelper::getHashedReplySeparator($prev_message_id);
                    if (strstr($result, $hashed_reply_separator)) {
                        $reply_separators = [$hashed_reply_separator];
                    }
                }
            }

            // Gmail puts a forwarded message into <div class="gmail_quote"> too, but without
            // a blockquote. A forward can be matched to a conversation via References
            // while the forwarded message itself has never been received, so separators
            // found from the forwarded message onwards must not cut it off.
            // https://github.com/freescout-help-desk/freescout/issues/5952
            $forward_pos = false;
            if ($is_html && !$user_reply_to_notification) {
                $forward_pos = $this->getGmailForwardPos($result);
            }

            foreach ($reply_separators as $reply_separator) {
                if (\Str::startsWith($reply_separator, 'regex:')) {
                    $regex = preg_replace("/^regex:/", '', $reply_separator);
                    $parts = preg_split($regex, $result);
                } else {
                    $parts = explode($reply_separator, $result);
                }
                if (count($parts) > 1) {
                    if ($forward_pos !== false && strlen($parts[0]) >= $forward_pos) {
                        continue;
                    }
                    // When replying to an email notification Outlook places its reply header
                    // (<hr> + div#divRplyFwdMsg containing From/Sent/To/Subject) above the
                    // quoted notification, i.e. above the separator, so it has to be removed
                    // from the extracted reply separately.
                    // https://github.com/freescout-help-desk/freescout/issues/5545
                    if ($user_reply_to_notification) {
                        $parts[0] = preg_replace('/<hr[^>]*>\s*<div[^>]+id="(?:x_)?divRplyFwdMsg".*$/is', '', $parts[0]) ?: $parts[0];
                    }
                    // Check if part contains any real text.
                    $text = \Helper::htmlToText($parts[0]);
                    $text = trim($text);
                    $text = preg_replace('/^\s+/mu', '', $text);

                    if ($text) {
                        $reply_bodies[] = $parts[0];
                    }
                }
            }
            if (count($reply_bodies)) {
                usort($reply_bodies, $cmp_reply_length_desc);

                return $reply_bodies[0];
            }
        }

        return $result;
    }

    /**
     * Position of the first message forwarded from Gmail:
     * <div class="gmail_quote"> starting with the "---------- Forwarded message ---------"
     * header (in any language) instead of the "On ... wrote:" line and a blockquote.
     * https://github.com/freescout-help-desk/freescout/issues/5952
     *
     * @param string $html
     *
     * @return int|false
     */
    public function getGmailForwardPos($html)
    {
        if (is_string($html)
            && stripos($html, 'gmail_quote') !== false
            && preg_match('/<div\s[^>]*?\bclass="gmail_quote(?:\s[^"]*)?"[^>]*>\s*(?:<div[^>]*>\s*)?-{5,}/i', $html, $m, PREG_OFFSET_CAPTURE)
        ) {
            return $m[0][1];
        }

        return false;
    }

    /**
     * Detect Gmail inline reply: new text written between the quoted paragraphs,
     * i.e. there is some content in <div class="gmail_quote"> after
     * the first <blockquote> (in a regular reply there is nothing but the quote).
     * https://github.com/freescout-help-desk/freescout/issues/5825
     *
     * @param string $html
     *
     * @return bool
     */
    public function hasGmailInlineReply($html)
    {
        if (!is_string($html) || stripos($html, 'gmail_quote') === false) {
            return false;
        }

        $has_class = function ($node, $class) {
            return $node->nodeType == XML_ELEMENT_NODE
                && in_array($class, preg_split('/\s+/', trim($node->getAttribute('class'))));
        };

        $has_content = function ($node) {
            if (preg_replace('/[\s\x{00A0}\x{200B}]+/u', '', $node->textContent)) {
                return true;
            }
            if ($node->nodeType == XML_ELEMENT_NODE) {
                if (in_array(strtolower($node->nodeName), ['img', 'table'])) {
                    return true;
                }
                return $node->getElementsByTagName('img')->length > 0;
            }
            return false;
        };

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML(\Symfony\Polyfill\Mbstring\Mbstring::mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8') ?: $html, $this->getLoadHtmlOptions($html));
        libxml_clear_errors();
        libxml_use_internal_errors(false);

        foreach ($dom->getElementsByTagName('div') as $div) {
            if (!$has_class($div, 'gmail_quote')) {
                continue;
            }
            $quote_found = false;
            foreach ($div->childNodes as $child) {
                if ($child->nodeType == XML_ELEMENT_NODE && strtolower($child->nodeName) == 'blockquote') {
                    $quote_found = true;
                    continue;
                }
                if (!$quote_found
                    || ($child->nodeType != XML_ELEMENT_NODE && $child->nodeType != XML_TEXT_NODE)
                    || ($child->nodeType == XML_ELEMENT_NODE && (strtolower($child->nodeName) == 'br' || $has_class($child, 'gmail_attr')))
                ) {
                    continue;
                }
                if ($has_content($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function replaceCidsWithAttachmentUrls($body, $attachments, $conversation, $prev_has_attachments)
    {
        $only_embedded_attachments = true;

        foreach ($attachments as $attachment) {
            // webklex:
            // [type] => image
            // [content_type] => image/png
            // [id] => ii_l0krlfiu0
            // [name] => 2.png
            // [disposition] => inline
            // [img_src] => ...
            // 
            // php-imap:
            // [content] => ...
            // [type] => text
            // [part_number] => 3
            // [content_type] => image/png
            // [id] => ii_l0krolw00
            // [name] => 2.png
            // [disposition] => Webklex\PHPIMAP\Attribute Object
            //     (
            //         [name:protected] => content_disposition
            //         [values:protected] => Array
            //             (
            //                 [0] => inline
            //             )

            //     )
            // [img_src] =>
            // [size] => 2326
            if ($attachment['imap_attachment']->id && (isset($attachment['imap_attachment']->img_src) || strlen($attachment['imap_attachment']->content ?? ''))) {
                $cid = 'cid:'.$attachment['imap_attachment']->id;
                if (strstr($body, $cid)) {
                    $body = str_replace($cid, $attachment['attachment']->url(), $body);
                    // Set embedded flag for the attachment.
                    $attachment['attachment']->embedded = true;
                    $attachment['attachment']->save();
                } else {
                    $only_embedded_attachments = false;
                }
            } else {
                $only_embedded_attachments = false;
            }
        }

        // New message contains only embedded attachents -
        // reset has_attachments flag for the conversation.
        if ($only_embedded_attachments 
            && $conversation 
            && $conversation->has_attachments
            && !$prev_has_attachments
        ) {
            // The conversation is saved later along with the thread.
            $conversation->has_attachments = false;
        }

        return $body;
    }

    /**
     * Convert email object to plain emails.
     *
     * @param array $obj_list
     *
     * @return array
     */
    public function formatEmailList($obj_list)
    {
        $plain_list = [];

        if (!$obj_list) {
            return $plain_list;
        }

        $obj_list = $this->attrToArray($obj_list);

        foreach ($obj_list as $item) {
            $item->mail = Email::sanitizeEmail($item->mail);
            if ($item->mail) {
                $plain_list[] = $item->mail;
            }
        }

        return $plain_list;
    }

    public function attrToArray($attr)
    {
        if (!$attr) {
            return [];
        }

        if (is_object($attr) && get_class($attr) == 'Webklex\PHPIMAP\Attribute') {
            $attr = $attr->get();
        }

        return $attr;
    }

    public function attrToDate($attr)
    {
        if (!$attr) {
            return null;
        }

        if (is_object($attr) && get_class($attr) == 'Webklex\PHPIMAP\Attribute') {
            // A malformed date (for example taken from a "date=" parameter
            // of a Content-* header) must not stop fetching of the whole mailbox.
            try {
                $attr = $attr->toDate();
            } catch (\Throwable $e) {
                return null;
            }
        }

        return $attr;
    }

    /**
     * Options for DOMDocument::loadHTML().
     *
     * LIBXML_PARSEHUGE (https://github.com/freescout-help-desk/freescout/issues/5304)
     * removes the libxml2 limit of 256 nesting levels. A deeply nested body
     * exhausts the stack in PHP 8.1 and 8.2 when the tree is walked (segmentation fault,
     * the message stays unread and stops fetching), so the flag is used
     * only when the nesting of the HTML is moderate.
     *
     * @param string $html
     *
     * @return int
     */
    public function getLoadHtmlOptions($html)
    {
        if (self::getHtmlMaxDepth((string)$html, 200) > 200) {
            return 0;
        }

        return LIBXML_PARSEHUGE;
    }

    /**
     * Approximate maximum nesting level of HTML tags (void tags are ignored,
     * unclosed tags are counted as nested). Stops as soon as $limit is exceeded.
     *
     * @param string $html
     * @param int    $limit
     *
     * @return int
     */
    public static function getHtmlMaxDepth($html, $limit = 200)
    {
        // Less tags than the limit can not nest deeper.
        if (substr_count($html, '<') <= $limit) {
            return 0;
        }

        $void = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
        $depth = 0;
        $max = 0;

        preg_replace_callback('/<(\/?)([a-z][a-z0-9:-]*)[^>]*?(\/?)>/i', function ($m) use (&$depth, &$max, $void, $limit) {
            if ($max > $limit) {
                return '';
            }
            $name = strtolower($m[2]);
            if ($m[1] === '/') {
                if ($depth > 0) {
                    $depth--;
                }
            } elseif ($m[3] !== '/' && !in_array($name, $void)) {
                $depth++;
                if ($depth > $max) {
                    $max = $depth;
                }
            }

            return '';
        }, $html);

        return $max;
    }

    /**
     * The same email may be fetched with different header sets (a copy from the Sent folder has only
     * the minimal headers), so a different headers string alone does not make it a new email.
     * It is new only if the Date differs too.
     */
    public static function isNewEmailWithSameMessageId($existing_headers, $new_headers)
    {
        return $existing_headers != $new_headers
            && trim(\MailHelper::getHeader($existing_headers, 'Date'))
                != trim(\MailHelper::getHeader($new_headers, 'Date'));
    }

    public function headerToStr($header)
    {
        if (!is_string($header)) {
            $header = $header->raw;
        }
        return \Helper::utf8Encode($header);
    }

    /**
     * We have to sort messages manually, as they can be in non-chronological order.
     *
     * @param Collection $messages
     *
     * @return Collection
     */
    public function sortMessage($messages)
    {
        $messages = $messages->sortBy(function ($message, $key) {
            $date = $this->attrToDate($message->getDate());
            if ($date) {
                if (isset($date->timestamp)) {
                    return $date->timestamp;
                } else {
                    return (string)$date;
                }
            } else {
                return 0;
            }
        });

        return $messages;
    }

    /**
     * Create customers from emails.
     *
     * @param array $emails_data
     */
    public function createCustomers($emails, $exclude_emails)
    {
        foreach ($emails as $item) {
            // Email belongs to mailbox
            // if (in_array(Email::sanitizeEmail($item->mail), $exclude_emails)) {
            //     continue;
            // }
            $data = [];
            if (!empty($item->personal)) {
                $name_parts = Customer::parseName($item->personal);
                if (!empty($name_parts['first_name'])) {
                    $data['first_name'] = $name_parts['first_name'];
                }
                if (!empty($name_parts['last_name'])) {
                    $data['last_name'] = $name_parts['last_name'];
                }
            }
            Customer::create($item->mail, $data);
        }
    }

    /**
     * Check if the error means that the IMAP stream has timed out or was closed.
     */
    public function isStreamTimeout($error)
    {
        return is_string($error) && stripos($error, 'no response') !== false;
    }

    public function setSeen($message, $mailbox)
    {
        $flag = \Eventy::filter('fetch_emails.set_seen_flag', ['Seen'], $message, $mailbox);

        // Avoid unnecessary IMAP STORE and FETCH commands
        // if the message already has all the flags.
        $flags = $message->getFlags();
        foreach ((array)$flag as $flag_name) {
            if (!$flags->has(strtolower($flag_name))) {
                $message->setFlag($flag);
                break;
            }
        }
        \Eventy::action('fetch_emails.after_set_seen', $message, $mailbox, $this);
    }
}
