<?php
namespace Tests\Unit;

use Tests\TestCase;

class SsrfProtectionTest extends TestCase
{
    public function testCheckUrlIpAndHost(): void
    {
        $test_hosts = [
            // Disallowed.
            '127.0.0.1' => '',
            '0x7f000001' => '',
            '127.0.1' => '',
            '2130706433' => '',
            '0177.0.0.1' => '',
            '127.000.000.001' => '',
            '0x7f.0x0.0x0.0x1' => '',
            '::ffff:7f00:1' => '',
            '0000:0000:0000:0000:0000:ffff:7f00:0001' => '',
            '0:0:0:0:0:0:0:1' => '',
            '0000:0000:0000:0000:0000:0000:0000:0001' => '',
            '::ffff:127.1' => '',
            '[fd00:ec2::254]' => '', // The AWS Metadata
            'fd00:ec2::254' => '', // The AWS Metadata
            '169.254.169.254' => '', // The AWS Metadata
            '2852039166' => '', // The AWS Metadata
            '0xa9fea9fe' => '', // The AWS Metadata
            '0251.0376.0251.0376' => '', // The AWS Metadata
            '::ffff:a9fe:a9fe' => '', // The AWS Metadata
            '[::ffff:169.254.169.254]' => '', // The AWS Metadata
            '::ffff:169.254.169.254' => '', // The AWS Metadata
            '0000:0000:0000:0000:0000:ffff:a9fe:a9fe' => '', // The AWS Metadata 
            '0x00000000000000000000ffffa9fea9fe' => '', // The AWS Metadata
            '[::1]' => '', // IPv6 loopback
            '::1' => '', // IPv6 loopback
            '[::ffff:127.0.0.1]' => '', // Special IPv6 address
            '::ffff:127.0.0.1' => '', // Special IPv6 address
            '0x00000000000000000000ffff7f000001' => '', // Special IPv6 address
            '127.0.0.1:7700' => '', // Host with port
            'localhost:7700' => '', // Host with port
            '[::1]:7700' => '', // IPv6 with port

            '１２７.０.０.１' => '', // Fullwidth digits
            '127。0。0。1' => '', // Ideographic full stops
            '①②⑦.0.0.1' => '', // Circled digits
            'ｌｏｃａｌｈｏｓｔ:7700' => '', // Fullwidth letters
            "lo\u{AD}calhost" => '', // Soft hyphen
            '１６９.２５４.１６９.２５４' => '', // The AWS Metadata
            '０ｘ７ｆ００００01' => '',
            'example.org／@127.0.0.1' => '', // Fullwidth slash

            '127.0.0.1.' => '', // Trailing dot
            'localhost.' => '',

            // Allowed.
            '2001:0db8:85a3:0000:0000:8a2e:0370:7334' => 'https://[2001:0db8:85a3:0000:0000:8a2e:0370:7334]',
            'example.org' => 'https://example.org',
            'example.org:8443' => 'https://example.org:8443',
        ];
        foreach ($test_hosts as $host => $result) {
            $this->assertEquals($result, \Helper::checkUrlHost('https://'.$host), $host);
        }
    }
}