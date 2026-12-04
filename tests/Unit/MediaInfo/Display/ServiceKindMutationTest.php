<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Display;

use App\MediaInfo\Display\ServiceKind;
use PHPUnit\Framework\TestCase;

/** Verifies version boundaries and whitespace in service kinds. */
final class ServiceKindMutationTest extends TestCase
{
    public function testVersionAndContainerWhitespaceIsAccepted(): void
    {
        self::assertTrue(ServiceKind::reportsTrackFlags(' 26.05 ', 'mkv'));
        self::assertTrue(ServiceKind::reportsTrackFlags('23.11', ' MP4 '));
        self::assertFalse(ServiceKind::reportsTrackFlags('26.05junk', 'mp4'));
        self::assertFalse(ServiceKind::reportsTrackFlags('junk26.05', 'mp4'));
    }

    public function testEmptyAbbreviationNeverMatchesPadding(): void
    {
        self::assertFalse(ServiceKind::contains('  HI  ', ''));
        self::assertFalse(ServiceKind::contains('   ', ''));
    }

    public function testSplittingPreservesUnknownAbbreviationsAndOrder(): void
    {
        self::assertSame(['HI', 'VI', 'future'], ServiceKind::splitAbbreviations(" \tHI  VI\nfuture "));
        self::assertSame(['Hearing Impaired', 'Visually Impaired', 'future'], array_map(ServiceKind::label(...), ServiceKind::splitAbbreviations(" HI\tVI future ")));
        self::assertSame([], array_map(ServiceKind::label(...), ServiceKind::splitAbbreviations(null)));
        self::assertSame([], ServiceKind::splitAbbreviations('  '));
    }
}
