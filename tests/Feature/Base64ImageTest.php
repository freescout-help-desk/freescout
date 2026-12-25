<?php

namespace Tests\Feature;

use App\Attachment;
use App\Thread;
use Tests\TestCase;

class Base64ImageTest extends TestCase
{
    public static function dataUriProvider()
    {
        return [
            'plain' => ['data:image/png;base64,', 'image/png'],
            'name parameter' => ['data:image/png;name=a.png;base64,', 'image/png'],
            'charset parameter' => ['data:image/svg+xml;charset=utf-8;base64,', 'image/svg+xml'],
            'uppercase encoding' => ['data:image/png;BASE64,', 'image/png'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dataUriProvider')]
    public function test_base64_images_become_attachments($prefix, $mime_type)
    {
        \Storage::fake(Attachment::DISK);
        $created_ids = [];
        $data = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>');

        $body = Thread::replaceBase64ImagesWithAttachments('<p><img src="'.$prefix.$data.'"></p>', null, null, $created_ids);

        $this->assertCount(1, $created_ids);
        $attachment = Attachment::findOrFail($created_ids[0]);
        $this->assertSame($mime_type, $attachment->mime_type);
        $this->assertSame('<p><img src="'.$attachment->url().'"></p>', $body);
    }
}
