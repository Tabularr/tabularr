<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User;

use App\Tasks\Contracts\Task;
use App\Tasks\User\Audio\ExtractAudio;
use App\Tasks\User\Audio\FixIncompatibleAac;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Check\CheckVideoTruncation;
use App\Tasks\User\Convert\ExtractVideo;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Fix\RebuildTrackSizeMetadata;
use App\Tasks\User\Fix\RepairDurationMismatch;
use App\Tasks\User\Fix\RepairUnreadableContainers;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The audio and video tasks that read every file as a video declare the video extensions, so
 * a run on a folder never hands them the music beside the videos.
 */
final class AudioVideoFileTypesTest extends TestCase
{
    /** @return iterable<string, array{class-string}> */
    public static function tasks(): iterable
    {
        yield 'Repair Files Missing Audio or Video reads an audio file as missing its video' => [RepairUnreadableContainers::class];
        yield 'Remux would remux the music in the folder' => [Remux::class];
        yield 'Repair Duration Mismatch reads an audio file as having no video length' => [RepairDurationMismatch::class];
        yield 'Extract Audio would copy a music file into a hidden .mka beside it' => [ExtractAudio::class];
        yield 'Extract Video skips every subtitle as needing a scan first' => [ExtractVideo::class];
        yield 'Check Video Truncation passes over a video in any other container' => [CheckVideoTruncation::class];
        yield 'Fix AAC 5.1 Channel Layout would encode a 6-channel .m4a again' => [FixIncompatibleAac::class];
        yield 'Rebuild Track Size Metadata reads an audio file as having no video size' => [RebuildTrackSizeMetadata::class];
        yield 'Remove Audio in Other Languages skips every music file as needing MKV first' => [RemoveNonEnglishAudio::class];
        yield 'Rename from MediaInfo fails every music file for its unknown resolution' => [RenameFromMediaInfo::class];
    }

    /** @param class-string $class */
    #[DataProvider('tasks')]
    public function testTheTaskReadsOnlyVideoFilesByDefault(string $class): void
    {
        $attributes = (new \ReflectionClass($class))->getAttributes(Task::class);

        self::assertCount(1, $attributes);
        self::assertSame(['@video'], $attributes[0]->newInstance()->defaults['include_extensions'] ?? null);
    }
}
