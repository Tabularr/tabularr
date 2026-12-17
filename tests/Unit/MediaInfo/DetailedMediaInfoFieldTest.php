<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\MediaInfo\DetailedMediaInfoField;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaInfo/DetailedMediaInfoField.php
 *
 * 700 2 A-FAST-READ-WITHOUT-A-DELAY-KEEPS-THE-LONG-LENGTH: a file's length, and each subtitle
 * track's, count from the start of a clock that starts late only once a read gave the video
 * track's delay, so a filename token or a File Filters condition on a length waits for the
 * detailed read of a file whose fast read left that delay empty, as a delay does.
 */
final class DetailedMediaInfoFieldTest extends TestCase
{
    public function testTheLengthsAreFieldsAFastReadCanGetWrong(): void
    {
        self::assertSame(DetailedMediaInfoField::Length, DetailedMediaInfoField::forColumn('general.duration'));
        self::assertSame(DetailedMediaInfoField::Length, DetailedMediaInfoField::forColumn('text.duration'));
        self::assertSame(DetailedMediaInfoField::Length, DetailedMediaInfoField::forFilterKey('General', 'duration'));
        self::assertFalse(DetailedMediaInfoField::Length->isAudio(), 'The video track says whether the length waits.');
    }

    public function testALengthAFastReadStoresAsTheDetailedReadDoesNeedsNothing(): void
    {
        self::assertNull(DetailedMediaInfoField::forColumn('video.duration'), 'A video track\'s own length is read from its blocks at both levels.');
        self::assertNull(DetailedMediaInfoField::forColumn('general.file_size'));
    }
}
