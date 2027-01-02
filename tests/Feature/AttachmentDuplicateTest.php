<?php

namespace Tests\Feature;

use App\Attachment;
use App\User;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem;
use Tests\Fixtures\TruncatingLocalAdapter;
use Tests\TestCase;

class AttachmentDuplicateTest extends TestCase
{
    private $user;

    protected function setUp(): void
    {
        parent::setUp();
        \Storage::fake(Attachment::DISK);
        $this->user = factory(User::class)->create(['role' => User::ROLE_ADMIN]);
    }

    private function createAttachment($file_name = 'report.txt', $content = 'data')
    {
        return Attachment::create($file_name, 'text/plain', Attachment::TYPE_TEXT, $content, null, false, null, $this->user->id);
    }

    /**
     * The recorded size has to describe the stored copy. Attachments stored
     * before the size was read from the disk can carry a size which does not
     * match their file, and a copy must not inherit it.
     */
    public function test_duplicate_records_the_size_of_the_stored_copy()
    {
        $attachment = $this->createAttachment();
        $attachment->size = 999;
        $attachment->save();

        $copy = $attachment->duplicate();

        $this->assertNotNull($copy);
        $this->assertNotEquals($attachment->id, $copy->id);
        $this->assertSame(4, (int)$copy->size);
        $this->assertSame(4, (int)\Storage::disk(Attachment::getDiskName())->size($copy->getStorageFilePath()));
        $this->assertSame('data', $copy->getFileContents());
    }

    /**
     * A storage provider can report a successful write while storing fewer
     * bytes than it was given. Such a copy must be rejected, and it must not
     * leave an attachment record or an unreferenced file behind.
     */
    public function test_duplicate_rejects_an_incomplete_copy()
    {
        $attachment = $this->createAttachment();

        $this->useTruncatingDisk();

        $count_before = Attachment::count();

        $this->assertNull($attachment->duplicate());
        $this->assertSame($count_before, Attachment::count());
        $this->assertSame('data', $attachment->getFileContents());
        $this->assertTrue($attachment->fileExists());
    }

    /**
     * SVG files are sanitized when they are written. The source has been
     * sanitized already, so its copy has the same size and is accepted.
     */
    public function test_duplicate_copies_an_svg_attachment()
    {
        $attachment = $this->createAttachment(
            'image.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><!-- comment --><rect/></svg>'
        );

        $copy = $attachment->duplicate();

        $this->assertNotNull($copy);
        $this->assertSame($attachment->getFileContents(), $copy->getFileContents());
    }

    private function useTruncatingDisk()
    {
        // Keep the root of the faked disk, so the source file stays readable.
        $root = \Storage::disk(Attachment::DISK)->getDriver()->getAdapter()->getPathPrefix();

        \Storage::set(Attachment::DISK, new FilesystemAdapter(
            new Filesystem(new TruncatingLocalAdapter($root))
        ));
    }
}
