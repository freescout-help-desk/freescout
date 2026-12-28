<?php

namespace Tests\Feature;

use App\Attachment;
use App\User;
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
     * SVG files are sanitized when they are written, so the size of the copy
     * is not compared with the size of the source.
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
        \Storage::extend('truncating', function ($app, $config) {
            return new \League\Flysystem\Filesystem(new TruncatingLocalAdapter($config['root']));
        });

        $config = config('filesystems.disks.'.Attachment::DISK);
        $config['driver'] = 'truncating';
        config(['filesystems.disks.'.Attachment::DISK => $config]);

        // FilesystemManager keeps the resolved disks, so they have to be
        // dropped for the new driver to be picked up.
        $manager = \Storage::getFacadeRoot();
        $property = new \ReflectionProperty($manager, 'disks');
        $property->setAccessible(true);
        $property->setValue($manager, []);
    }
}
