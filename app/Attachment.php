<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    const TYPE_TEXT = 0;
    const TYPE_MULTIPART = 1;
    const TYPE_MESSAGE = 2;
    const TYPE_APPLICATION = 3;
    const TYPE_AUDIO = 4;
    const TYPE_IMAGE = 5;
    const TYPE_VIDEO = 6;
    const TYPE_MODEL = 7;
    const TYPE_OTHER = 8;

    const DIRECTORY = 'attachment';

    const DISK = 'local_app';

    const MIME_TYPE_MAX_LENGTH = 127;

    // This token type was used for backward compatibility for some time
    // and has been deprecated.
    //const TOKEN_TYPE_LEGACY = 1;
    // For backward compatibility.
    const TOKEN_TYPE_MD5    = 2;
    // Legacy HMAC: the signed string is id.size.file_name without separators,
    // so different triples may produce the same token.
    // Kept only for attachments which already exist (links in sent emails
    // and in thread bodies must keep working).
    const TOKEN_TYPE_SHA256 = 3;
    // Current way: HMAC of an unambiguous, delimited string.
    const TOKEN_TYPE_HMAC_V2 = 4;

    // https://github.com/Webklex/laravel-imap/blob/master/src/IMAP/Attachment.php
    public static $types = [
        'message'     => self::TYPE_MESSAGE,
        'application' => self::TYPE_APPLICATION,
        'audio'       => self::TYPE_AUDIO,
        'image'       => self::TYPE_IMAGE,
        'video'       => self::TYPE_VIDEO,
        'model'       => self::TYPE_MODEL,
        'text'        => self::TYPE_TEXT,
        'multipart'   => self::TYPE_MULTIPART,
        'other'       => self::TYPE_OTHER,
    ];

    public static $type_extensions = [
        self::TYPE_VIDEO => ['flv', 'mp4', 'm3u8', 'ts', '3gp', 'mov', 'avi', 'wmv'],
    ];

    public $timestamps = false;

    /**
     * Get thread.
     */
    public function thread()
    {
        return $this->belongsTo('App\Thread');
    }

    /**
     * Save attachment to file and database.
     */
    public static function create($file_name, $mime_type, $type, $content, $uploaded_file, $embedded = false, $thread_id = null, $user_id = null, $upload_mode = \Helper::UPLOAD_MODE_DEFAULT)
    {
        // Content "0" is valid, so check strictly instead of using empty().
        if (($content === null || $content === false || $content === '') && !$uploaded_file) {
            return false;
        }

        // Sanitize mime type.
        // https://github.com/freescout-helpdesk/freescout/issues/3048
        $mime_duplicate = strpos($mime_type, "application/vnd.openxmlformats", 1);
        if ($mime_duplicate) {
            $mime_type = substr($mime_type, $mime_duplicate);
        }
        $mime_type = substr($mime_type, 0, self::MIME_TYPE_MAX_LENGTH);

        $orig_extension = pathinfo($file_name, PATHINFO_EXTENSION);

        // Add underscore to the extension if file has restricted extension.
        $file_name = \Helper::sanitizeUploadedFileName($file_name, $uploaded_file, $content, $mime_type, $upload_mode);

        // Replace some symbols in file name.
        // Gmail can not load image if it contains spaces.
        $file_name = preg_replace('/[ #\/]/', '_', $file_name);
        // Replace soft hyphens.
        $file_name = str_replace(html_entity_decode('&#xAD;'), '_', $file_name);

        // A file can be named "0".
        if ($file_name === null || $file_name === false || $file_name === '') {
            if (!$orig_extension) {
                preg_match("/.*\/([^\/]+)$/", $mime_type, $m);
                if (!empty($m[1])) {
                    $orig_extension = $m[1];
                }
            }
            $file_name = uniqid();
            if ($orig_extension) {
                $file_name .= '.'.$orig_extension;
            }
        }

        // https://github.com/freescout-helpdesk/freescout/issues/2385
        // Fix for webklex/php-imap.
        if ($file_name == 'undefined' && $mime_type == 'message/rfc822') {
            $file_name = 'RFC822.eml';
        }

        // https://github.com/freescout-helpdesk/freescout/issues/1412#issuecomment-1658881493
        if ($file_name == 'undefined' && $mime_type == 'text/calendar') {
            $file_name = 'calendar.ics';
        }

        if (strlen($file_name) > 255) {
            $without_ext = pathinfo($file_name, PATHINFO_FILENAME);
            $extension = pathinfo($file_name, PATHINFO_EXTENSION);
            // 125 because file name may have unicode symbols.
            $file_name = \Helper::substrUnicode($without_ext, 0, 125-strlen($extension)-1);
            $file_name .= '.'.$extension;
        }

        if (!$type) {
            $type = self::detectType($mime_type, $orig_extension);
        }

        $attachment = new self();
        $attachment->thread_id = $thread_id;
        $attachment->user_id = $user_id;
        $attachment->file_name = $file_name;
        $attachment->mime_type = $mime_type;
        $attachment->type = $type;
        $attachment->embedded = $embedded;
        $attachment->token_type = self::TOKEN_TYPE_HMAC_V2;
        $attachment->save();

        try {
            $file_info = self::saveFileToDisk($attachment, $file_name, $content, $uploaded_file);
            if (!$file_info['saved']) {
                throw new \RuntimeException('Could not save attachment file: '.$file_info['file_path']);
            }

            $attachment->file_dir = $file_info['file_dir'];
            $attachment->size = self::getDisk()->size($file_info['file_path']);
            $attachment->save();
        } catch (\Throwable $e) {
            // Remove the placeholder row before checking if the file is still in use.
            self::where('id', $attachment->id)->delete();
            if (isset($file_info)) {
                self::deleteUnusedFile($file_info['file_dir'], $file_name);
            }
            throw $e;
        }

        return $attachment;
    }

    /**
     * Save file to the disk and return file_dir.
     * $content may be a resource pointing to the file in remote storage.
     * 'saved' is false in the returned array if the file could not be written.
     * $keep_path is never used for the new file, even if the storage wrongly reports that it is free.
     */
    public static function saveFileToDisk($attachment, $file_name, $content, $uploaded_file, $keep_path = null)
    {
        // Save file from content or copy file.
        // We have to keep file name as is, so if file exists we create extra folder.
        // Examples: 1/2/3
        $file_dir = self::generatePath($attachment->id);

        $i = 0;
        // After this number of attempts $i is retrieved from DB
        // instead of checking file existence.
        // https://github.com/freescout-help-desk/freescout/issues/5730
        $check_db_from = 4;
        do {
            // $i starts from 1.
            $i++;
            // Try to get the latest $i for this file name from DB.
            if ($i == $check_db_from) {
                $db_i = (int)self::where('file_name', $file_name)
                    ->where('file_dir', 'like', addcslashes($file_dir, '%_\\').'%')
                    ->count();
                if ($db_i && $db_i >= $check_db_from-1) {
                    $i = $db_i + 1;
                }
            }
            $file_path = self::DIRECTORY.DIRECTORY_SEPARATOR.$file_dir.$i.DIRECTORY_SEPARATOR.$file_name;
        } while ($file_path === $keep_path || self::getDisk()->exists($file_path));

        $file_dir .= $i.DIRECTORY_SEPARATOR;

        $saved = false;
        try {
            if ($uploaded_file) {
                $saved = $uploaded_file->storeAs(self::DIRECTORY.DIRECTORY_SEPARATOR.$file_dir, $file_name, self::getDiskName());
            } else {
                $saved = self::getDisk()->put($file_path, $content);
            }
        } catch (\Exception $e) {
            \Helper::logException($e, '[Attachment::saveFileToDisk()]');
        }

        // $content may be a stream resource rather than a string; the SVG sanitizer needs
        // actual string content, so let it re-read the just-written file in that case instead
        // of treating the resource as file content.
        try {
            if ($saved) {
                \Helper::sanitizeUploadedFileData($file_path, is_resource($content) ? null : $content, self::getDiskName());
            }
        } catch (\Throwable $e) {
            // The caller does not know the path yet, so it can not remove the file.
            self::deleteUnusedFile($file_dir, $file_name);
            throw $e;
        }

        return [
            'file_dir'  => $file_dir,
            'file_path' => $file_path,
            'saved'     => (bool)$saved,
        ];
    }

    /**
     * Remove a file which has been written but is not used by any attachment.
     */
    protected static function deleteUnusedFile($file_dir, $file_name)
    {
        try {
            // The storage may have wrongly reported that the path of another attachment is free.
            if (self::where('file_dir', $file_dir)->where('file_name', $file_name)->exists()) {
                return;
            }
            self::getDisk()->delete(self::DIRECTORY.DIRECTORY_SEPARATOR.$file_dir.$file_name);
        } catch (\Exception $e) {
            \Helper::logException($e, '[Attachment::deleteUnusedFile()]');
        }
    }

    /**
     * Get file path.
     * Examples: 1/2, 1/3.
     *
     * @param int $id
     *
     * @return string
     */
    public static function generatePath($id)
    {
        $hash = md5($id);

        $first = -1;
        $second = 0;

        for ($i = 0; $i < strlen($hash); $i++) {
            if (is_numeric($hash[$i])) {
                if ($first == -1) {
                    $first = $hash[$i];
                } else {
                    $second = $hash[$i];
                    break;
                }
            }
        }
        if ($first == -1) {
            $first = 0;
        }

        return $first.DIRECTORY_SEPARATOR.$second.DIRECTORY_SEPARATOR;
    }

    /**
     * Detect attachment type by it's mime type.
     *
     * @param string $mime_type
     *
     * @return int
     */
    public static function detectType($mime_type, $extension = '')
    {
        if (preg_match("/^text\//", $mime_type)) {
            return self::TYPE_TEXT;
        } elseif (preg_match("/^message\//", $mime_type)) {
            return self::TYPE_MESSAGE;
        } elseif (preg_match("/^application\//", $mime_type)) {
            // This is tricky mime type.
            // For .mp4 mime type can be application/octet-stream
            if (!empty($extension) && in_array(strtolower($extension), self::$type_extensions[self::TYPE_VIDEO])) {
                return self::TYPE_VIDEO;
            }
            return self::TYPE_APPLICATION;
        } elseif (preg_match("/^audio\//", $mime_type)) {
            return self::TYPE_AUDIO;
        } elseif (preg_match("/^image\//", $mime_type)) {
            return self::TYPE_IMAGE;
        } elseif (preg_match("/^video\//", $mime_type)) {
            return self::TYPE_VIDEO;
        } elseif (preg_match("/^model\//", $mime_type)) {
            return self::TYPE_MODEL;
        } else {
            return self::TYPE_OTHER;
        }
    }

    /**
     * Convert type name to integer.
     */
    public static function typeNameToInt($type_name)
    {
        if (!empty(self::$types[$type_name])) {
            return self::$types[$type_name];
        } else {
            return self::TYPE_OTHER;
        }
    }

    /**
     * Get attachment full public URL.
     *
     * @return string
     */
    public function url()
    {
        $file_path = $this->getStorageFilePath();

        // URL must contain only forward slashes.
        $file_path = str_replace(DIRECTORY_SEPARATOR, '/', $file_path);

        // Attachments must always be served via application (/storage/attachment/...)
        // to check the token and permissions, even if they are stored in S3.
        // So the URL is always built using the local disk.
        $file_url = Storage::disk(self::DISK)->url($file_path);

        // Fix percents.
        // https://github.com/freescout-helpdesk/freescout/issues/3530
        $file_url = str_replace('%', '%25', $file_url);

        return $file_url.'?id='.$this->id.'&token='.$this->getToken();
    }

    /**
     * Index inline image references by attachment ID and token. A URL in
     * quoted text, a link or a data attribute does not embed the image.
     */
    public static function inlineImageAttachmentIds($body)
    {
        if (stripos($body, '<img') === false) {
            return [];
        }
        // Keep the uploads if we cannot reliably inspect the HTML.
        if (!class_exists('\DOMDocument')) {
            return null;
        }
        $dom = new \DOMDocument();
        if (!$dom->loadHTML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }

        $references = [];
        foreach ($dom->getElementsByTagName('img') as $image) {
            $url = parse_url(trim($image->getAttribute('src')));
            if (empty($url['query']) || strpos($url['path'] ?? '', '/storage/'.self::DIRECTORY.'/') === false) {
                continue;
            }
            parse_str($url['query'], $query);
            if (isset($query['id'], $query['token']) && is_string($query['id']) && is_string($query['token'])) {
                $references[$query['id']][$query['token']] = true;
            }
        }

        return $references;
    }

    /**
     * Get hashed security token for the attachment.
     */
    public function getToken()
    {
        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-89ww-mfww-5vr6
        /*if ($this->token_type == self::TOKEN_TYPE_MD5) {
            // Backward compatibility.
            // \Hash::make() may contain . and / symbols which may cause problems.
            return md5(config('app.key').$this->id.$this->size);
        } else {*/

        if ((int)$this->token_type === self::TOKEN_TYPE_SHA256) {
            // Backward compatibility for attachments created before TOKEN_TYPE_HMAC_V2.
            return hash_hmac('sha256', $this->id.$this->size.$this->file_name, config('app.key'));
        }

        // id and size are integers, so '|' unambiguously separates the fields
        // (file_name goes last and may contain any symbols).
        // The prefix separates this HMAC from any other HMAC made with the app key.
        return hash_hmac(
            'sha256',
            'attachment-v2|'.(int)$this->id.'|'.(int)$this->size.'|'.$this->file_name,
            config('app.key')
        );
    }

    /**
     * Outputs the current Attachment as download
     */
    public function download($view = false, $headers = [])
    {
        // #533
        //return self::getDisk()->download($this->getStorageFilePath(), \Str::ascii($this->file_name));
        if ($view) {
            $headers['Content-Disposition'] = '';
        }
        $file_name = $this->file_name;

        if ($file_name == "RFC822"){
            $file_name = $file_name.'.eml';
        }

        // Cache attachments in browser - 1 month.
        $headers['Cache-Control'] = 'max-age=2592000';

        return self::getDisk()->download($this->getStorageFilePath(), $file_name, $headers);
    }

    /**
     * Convert size into human readable format.
     *
     * @return string
     */
    public function getSizeName()
    {
        return self::formatBytes($this->size);
    }

    /**
     * attachment/...
     */
    public function getStorageFilePath()
    {
        return self::DIRECTORY.DIRECTORY_SEPARATOR.$this->file_dir.$this->file_name;
    }

    /**
     * /var/html/storage/app/attachment/...
     */
    public function getLocalFilePath($full = true)
    {
        if ($full) {
            return self::getDisk()->path(self::DIRECTORY.DIRECTORY_SEPARATOR.$this->file_dir.$this->file_name);
        } else {
            return DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.self::DIRECTORY.DIRECTORY_SEPARATOR.$this->file_dir.$this->file_name;
        }
    }

    /**
     * Check if the attachment file actually exists on the disk.
     */
    public function fileExists()
    {
        return self::getDisk()->exists(self::DIRECTORY.DIRECTORY_SEPARATOR.$this->file_dir.$this->file_name);
    }

    public static function formatBytes($size, $precision = 0)
    {
        $size = (int) $size;
        if ($size > 0) {
            $base = log($size) / log(1024);
            $suffixes = [' b', ' KB', ' MB', ' GB', ' TB'];

            return round(pow(1024, $base - floor($base)), $precision).$suffixes[floor($base)];
        } else {
            return $size;
        }
    }

    /**
     * Delete attachments from disk and DB.
     * Embeds are not taken into account.
     *
     * @param array $attachments
     */
    public static function deleteByIds($attachment_ids)
    {
        if (!count($attachment_ids)) {
            return;
        }
        $attachments = self::whereIn('id', $attachment_ids)->get();

        // Delete from disk
        self::deleteForever($attachments);
    }

    /**
     * Delete attachments by thread IDs.
     */
    public static function deleteByThreadIds($thread_ids)
    {
        if (!count($thread_ids)) {
            return;
        }
        $attachments = self::whereIn('thread_id', $thread_ids)->get();

        // Delete from disk
        self::deleteForever($attachments);
    }

    public static function deleteForever($attachments)
    {
        // Delete from disk
        foreach ($attachments as $attachment) {
            self::getDisk()->delete($attachment->getStorageFilePath());
        }

        // Delete from DB
        self::whereIn('id', $attachments->pluck('id')->toArray())->delete();
    }

    /**
     * Delete attachments and update Thread & Conversation.
     */
    public static function deleteAttachments($attachments)
    {
        if (!$attachments instanceof \Illuminate\Support\Collection) {
            $attachments = collect($attachments);
        }

        self::deleteForever($attachments);

        $thread_ids = $attachments->pluck('thread_id')->filter()->unique()->all();
        if (!$thread_ids) {
            return;
        }

        // Check what remains after the entire batch has been deleted.
        $threads = Thread::whereIn('id', $thread_ids)
            ->where('has_attachments', true)
            ->doesntHave('attachments')
            ->get();
        foreach ($threads as $thread) {
            $thread->has_attachments = false;
            $thread->save();
        }

        $conversations = Conversation::whereIn('id', $threads->pluck('conversation_id')->unique()->all())
            ->where('has_attachments', true)
            ->whereDoesntHave('threads', function ($query) {
                $query->where('has_attachments', true);
            })->get();
        foreach ($conversations as $conversation) {
            $conversation->has_attachments = false;
            $conversation->save();
        }
    }

    /**
     * Create a copy of the attachment and it's file.
     * The copy belongs to the current user, as users can send only their own uploads.
     * Returns null if the file could not be copied.
     */
    public function duplicate($thread_id = null)
    {
        if (!$this->fileExists()) {
            return null;
        }

        $new_attachment = null;
        $new_file_dir = null;
        $content_stream = '';
        $attachment_file = null;
        // Size of the source file as it is stored right now. Read from the
        // storage instead of using $this->size: the column can be stale for
        // attachments stored before the size was read from the disk.
        $source_size = self::sizeOnDisk($this->getStorageFilePath());

        try {
            if (\Helper::isLocalStorage()) {
                $attachment_file = new \Illuminate\Http\UploadedFile(
                    $this->getLocalFilePath(), $this->file_name,
                    null, null, true
                );
            } else {
                // File in remote storage.
                $content_stream = $this->getFileStream();
                if (!is_resource($content_stream)) {
                    throw new \Exception('Could not read attachment file: '.$this->getStorageFilePath());
                }
            }

            $new_attachment = $this->replicate();
            $new_attachment->thread_id = $thread_id;
            if (auth()->id()) {
                $new_attachment->user_id = auth()->id();
            }
            // Never let the copy point to the original file,
            // otherwise deleting the copy deletes the original file.
            $new_attachment->file_dir = null;
            $new_attachment->save();

            $file_info = Attachment::saveFileToDisk($new_attachment, $new_attachment->file_name, $content_stream, $attachment_file, $this->getStorageFilePath());
            $new_file_dir = $file_info['file_dir'];

            if (!$file_info['saved']) {
                throw new \Exception('Could not save attachment file: '.$file_info['file_path']);
            }

            // A storage provider can report a successful write while storing
            // fewer bytes than it was given. The copy is only usable when it
            // holds what the source holds, so an incomplete copy is treated as
            // a failure and removed below instead of being reported as saved.
            $copied_size = self::sizeOnDisk($file_info['file_path']);

            if ($source_size !== null && $copied_size !== $source_size && !$this->copyChangesSize()) {
                throw new \Exception(sprintf(
                    'Attachment copy is incomplete: %s bytes stored, %s expected: %s',
                    $copied_size === null ? 'unknown' : $copied_size,
                    $source_size,
                    $file_info['file_path']
                ));
            }

            $new_attachment->file_dir = $new_file_dir;
            // Same as Attachment::create(): the recorded size is the size of
            // the stored copy, not the size of the original record.
            $new_attachment->size = $copied_size === null ? $this->size : $copied_size;
            $new_attachment->save();

            return $new_attachment;
        } catch (\Throwable $e) {
            \Helper::logException($e, '[Attachment::duplicate()]');

            // If the file could not be copied - delete the copy, but not the original file.
            // The record goes first, as only files without a record are removed.
            if ($new_attachment && $new_attachment->id) {
                Attachment::where('id', $new_attachment->id)->delete();
            }
            if ($new_file_dir) {
                self::deleteUnusedFile($new_file_dir, $new_attachment->file_name);
            }

            return null;
        } finally {
            if (is_resource($content_stream)) {
                fclose($content_stream);
            }
        }
    }

    /**
     * Copy several sets of attachments before anything is sent. The copies are
     * not bound to a thread yet. Returns null and removes the copies already
     * made if any attachment can not be copied.
     *
     * @return array|null Under the same keys: lists of [original, copy].
     */
    public static function duplicateSets($sets)
    {
        $copies = [];
        $copy_ids = [];
        foreach ($sets as $key => $attachments) {
            $copies[$key] = [];
            foreach ($attachments as $attachment) {
                try {
                    $copy = $attachment->duplicate();
                } catch (\Throwable $e) {
                    \Helper::logException($e, '[Attachment::duplicateSets()]');
                    $copy = null;
                }
                if (!$copy) {
                    // One by one, so that a failure does not leave the other copies behind.
                    foreach ($copy_ids as $copy_id) {
                        try {
                            self::deleteByIds([$copy_id]);
                        } catch (\Throwable $e) {
                            \Helper::logException($e, '[Attachment::duplicateSets()]');
                        }
                    }

                    return null;
                }
                $copy_ids[] = $copy->id;
                $copies[$key][] = [$attachment, $copy];
            }
        }

        return $copies;
    }

    /**
     * Size of a stored file, or null when the storage can not report it.
     */
    protected static function sizeOnDisk($file_path)
    {
        try {
            $size = self::getDisk()->size($file_path);

            return $size === false ? null : (int)$size;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * SVG files are sanitized when they are written, so the stored copy is
     * legitimately different from the source and the two sizes can not be
     * compared.
     */
    protected function copyChangesSize()
    {
        return $this->mime_type == 'image/svg+xml'
            || strtolower(pathinfo($this->file_name, PATHINFO_EXTENSION)) == 'svg';
    }

    public function getFileContents()
    {
        try {
            return self::getDisk()->get($this->getStorageFilePath());
        } catch (\Exception $e) {
            // File not found at path:...
            \Helper::logException($e, '[Attachment::getFileContents()]');
            return '';
        }
    }

    /**
     * Same as getFileContents(), but as a stream instead of loading the whole
     * file into memory - use this when the bytes are only being copied
     * elsewhere (e.g. duplicating/forwarding an attachment).
     */
    public function getFileStream()
    {
        try {
            return self::getDisk()->readStream($this->getStorageFilePath());
        } catch (\Exception $e) {
            \Helper::logException($e, '[Attachment::getFileStream()]');
            return null;
        }
    }

    public static function getDiskName()
    {
        if (\Helper::isLocalStorage()) {
            return self::DISK;
        } else {
            return config('filesystems.default');
        }
    }

    public static function getDisk()
    {
        return Storage::disk(self::getDiskName());
    }
}
