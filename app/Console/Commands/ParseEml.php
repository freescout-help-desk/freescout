<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ParseEml extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'freescout:parse-eml {file? : Path to the EML file (default: storage/logs/email.eml)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Parse EML file';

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
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $file = $this->argument('file') ?: storage_path('logs/email.eml');

        if (!is_readable($file) || !is_file($file)) {
            $this->error('File not found or not readable: '.$file);
            return 1;
        }

        $email = file_get_contents($file);

        // No mailbox or IMAP connection is needed to parse an EML file.
        try {
            $message = \MailHelper::parseEml($email);
        } catch (\Exception $e) {
            $this->error('Could not parse EML file: '.$e->getMessage());
            return 1;
        }

        $this->line('Headers: ');
        $this->info($message->getHeader()->raw);
        $this->line('From: ');
        $this->info(json_encode($message->getFrom()[0] ?? [], JSON_UNESCAPED_UNICODE));
        $this->line('Reply-To: ');
        $this->info(json_encode($message->getReplyTo()[0] ?? [], JSON_UNESCAPED_UNICODE));
        $this->line('In-Reply-To: ');
        $this->info($message->getInReplyTo());
        $this->line('References: ');
        $this->info(json_encode(array_values(array_filter(preg_split('/[, <>]/', $message->getReferences() ?? ''))), JSON_UNESCAPED_UNICODE));
        $this->line('Date: ');
        $this->info($message->getDate());
        $this->line('Subject: ');
        $this->info($message->getSubject());
        $this->line('Text Body: ');
        $this->info($message->getTextBody());
        $this->line('HTML Body: ');
        $html_body = $message->getHTMLBody() ?? '';
        $this->info($html_body);

        $attachments = $message->getAttachments();
        if (count($attachments)) {
            $this->line('Attachments: ');
            foreach ($attachments as $attachment) {
                $this->info('— '.$attachment->getName().(strstr($html_body, 'cid:'.$attachment->id) ? ' (embedded)' : ''));
            }
        }

        return 0;
    }
}
