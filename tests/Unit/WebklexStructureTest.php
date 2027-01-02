<?php

namespace Tests\Unit;

use Tests\Fixtures\FixtureWebklexMessage;
use Webklex\PHPIMAP\Header;
use Webklex\PHPIMAP\Structure;

class WebklexStructureTest extends FixtureWebklexMessage
{
    public function testAdjacentBoundaries()
    {
        // Gaps of zero and one byte between boundaries gave a negative length.
        foreach (['XXXX', 'XXaXX'] as $start) {
            $structure = $this->parseStructure('XX', str_repeat($start, 50)."\r\n\r\n".str_repeat('a', 1000)."\r\n");

            $total = 0;
            foreach ($structure->parts as $part) {
                $total += $part->bytes;
            }
            $this->assertLessThanOrEqual(1100, $total);
        }
    }

    public function testNestingDepthIsLimited()
    {
        // Each level holds the next level and a text part.
        $raw = "text\r\n";
        for ($i = 100; $i > 0; $i--) {
            $inner = sprintf('b%03d', $i + 1);
            $boundary = sprintf('--b%03d', $i);
            $raw = $boundary."\r\nContent-Type: multipart/mixed; boundary=\"".$inner."\"\r\n\r\n".$raw."\r\n"
                .$boundary."\r\n\r\ntext\r\n".$boundary."--\r\n";
        }
        $structure = $this->parseStructure('b001', $raw);

        // One text part per split level and the multipart left unsplit.
        $non_empty = array_filter($structure->parts, function ($part) {
            return $part->bytes > 0;
        });
        $this->assertCount(Structure::MAX_DEPTH + 1, $non_empty);
    }

    public function testNumberOfPartsIsLimited()
    {
        $structure = $this->parseStructure('XX', str_repeat("XX\r\n\r\na\r\n", Structure::MAX_PARTS + 500));

        $this->assertCount(Structure::MAX_PARTS, $structure->parts);
    }

    private function parseStructure(string $boundary, string $raw): Structure
    {
        return new Structure($raw, new Header("Content-Type: multipart/mixed; boundary=\"".$boundary."\"\r\n"));
    }
}
