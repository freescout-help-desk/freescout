<?php

namespace Tests\Feature;

use App\Attachment;
use Tests\TestCase;

class AttachmentCreationTest extends TestCase
{
    public function testRejectedWriteDoesNotLeaveAnAttachmentOrPartialFile()
    {
        \Storage::fake(Attachment::DISK);
        $disk = Attachment::getDisk();
        $original = Attachment::create('report.txt', 'text/plain', Attachment::TYPE_TEXT, 'original', null);
        $count = Attachment::count();

        $storage = \Mockery::mock($disk);
        $storage->shouldReceive('put')->once()->andReturnUsing(function ($path) use ($disk) {
            $disk->put($path, 'partial');

            return false;
        });
        \Storage::set(Attachment::DISK, $storage);

        try {
            Attachment::create('report.txt', 'text/plain', Attachment::TYPE_TEXT, 'complete', null);
            $this->fail('A rejected write must not produce an attachment');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not save attachment file', $e->getMessage());
        }

        $this->assertSame($count, Attachment::count());
        $this->assertSame([$original->getStorageFilePath()], $disk->allFiles(Attachment::DIRECTORY));
        $this->assertSame('original', $original->getFileContents());
    }

    public function testSizeFailureCleansUpTheNewFileAndRecord()
    {
        \Storage::fake(Attachment::DISK);
        $disk = Attachment::getDisk();
        $count = Attachment::count();
        $storage = \Mockery::mock($disk);
        $storage->shouldReceive('size')->once()->andThrow(new \RuntimeException('Size unavailable'));
        \Storage::set(Attachment::DISK, $storage);

        try {
            Attachment::create('report.txt', 'text/plain', Attachment::TYPE_TEXT, 'report', null);
            $this->fail('The storage exception must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('Size unavailable', $e->getMessage());
        }

        $this->assertSame($count, Attachment::count());
        $this->assertSame([], $disk->allFiles(Attachment::DIRECTORY));
    }
}
