<?php

namespace App\Exceptions;

/**
 * An email could not be imported. The message is always one of the texts below,
 * the original exception is written to the App Logs.
 */
class EmailImportException extends \Exception
{
    const ATTACHMENTS = 'Attachment storage failed';
    const DATABASE = 'Saving to the database failed';
    // The connection was lost during COMMIT.
    const UNKNOWN = 'It is unknown if the email has been saved to the database';
}
