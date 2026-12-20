<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use PHPUnit\Framework\TestCase;

final class SourceFingerprintTest extends TestCase
{
    public function testAFingerprintEqualsOnlyTheSameSizeAndTime(): void
    {
        $fingerprint = new SourceFingerprint(10, 20);

        self::assertTrue($fingerprint->equals(new SourceFingerprint(10, 20)));
        self::assertFalse($fingerprint->equals(new SourceFingerprint(11, 20)));
        self::assertFalse($fingerprint->equals(new SourceFingerprint(10, 21)));
    }

    /** A conversion of a video to MP4 takes the mark off and writes a line break inside a cue another way. */
    public function testOneTextHasOneStampHoweverItsLinesEnd(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\nOne\ntwo\n\n";
        $dated = new SourceFingerprint(10, 20);
        $stamp = $dated->ofText($text, 'srt')->text;

        self::assertNotNull($stamp);
        self::assertSame($stamp, $dated->ofText("\u{FEFF}" . str_replace("\n", "\r\n", $text), 'srt')->text);
        self::assertSame($stamp, $dated->ofText(str_replace('One' . "\n", 'One' . "\r\n", $text), 'srt')->text);
        self::assertNotSame($stamp, $dated->ofText($text, 'vtt')->text);
        self::assertNotSame($stamp, $dated->ofText(str_replace('two', 'Two', $text), 'srt')->text);
        self::assertSame(['size' => 10, 'mtime' => 20, 'text' => $stamp], $dated->ofText($text, 'srt')->toPage());
    }
}
