<?php

namespace Illuminate\Log;

/**
 * If the log file can not be opened (for example, logrotate recreated it
 * with another owner), Monolog throws UnexpectedValueException on every write.
 * Laravel then fails while reporting the original exception and every page
 * returns 500. Instead of breaking the app, send the record to PHP error_log
 * and retry the file on the next write.
 */
trait FallbackToErrorLog
{
    protected $fallbackNoticeSent = false;

    protected function write(array $record)
    {
        try {
            parent::write($record);
            $this->fallbackNoticeSent = false;
        } catch (\UnexpectedValueException $e) {
            if (!$this->fallbackNoticeSent) {
                error_log('[freescout] '.$e->getMessage());
                $this->fallbackNoticeSent = true;
            }
            error_log(rtrim((string) $record['formatted']));
        }
    }
}
