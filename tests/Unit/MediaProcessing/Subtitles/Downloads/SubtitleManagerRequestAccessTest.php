<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Downloads;

use App\Core\Files\WritePolicy;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAccess;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;

/**
 * A request to the subtitle manager is stopped by what a person chose, Library Access set to Read
 * Only for every library or for the subtitle's own, and never by whether Tabularr itself can write
 * there, because the subtitle manager changes the file, often as another user.
 */
final class SubtitleManagerRequestAccessTest extends TestCase
{
    public function testReadOnlyForEveryLibraryStopsARequest(): void
    {
        self::assertSame(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, SubtitleManagerRequestAccess::refusal(FixedWritePolicy::globallyReadOnly(), '/media/a.en.srt'));
    }

    public function testReadOnlyForTheSubtitlesLibraryStopsARequest(): void
    {
        self::assertStringStartsWith(WritePolicy::LIBRARY_READ_ONLY_START, SubtitleManagerRequestAccess::refusal(FixedWritePolicy::readOnlyUnder(['/media']), '/media/a.en.srt'));
    }

    public function testALibraryTabularrCannotWriteStillLetsTheManagerChangeTheFile(): void
    {
        self::assertSame('', SubtitleManagerRequestAccess::refusal(FixedWritePolicy::notWritableUnder(['/media']), '/media/a.en.srt'));
        self::assertSame('', SubtitleManagerRequestAccess::refusal(FixedWritePolicy::readAndWrite(), '/media/a.en.srt'));
    }
}
