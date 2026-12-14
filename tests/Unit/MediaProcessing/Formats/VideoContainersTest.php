<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Formats;

use App\MediaProcessing\Formats\VideoContainers;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Web\Services\SubtitleManager\SubtitleActionRules;
use PHPUnit\Framework\TestCase;

/**
 * The lists of {@see VideoContainers} and the text a person reads about them agree, so a refusal
 * names exactly the containers its feature takes.
 */
final class VideoContainersTest extends TestCase
{
    public function testHasReadsAnExtensionInAnySpelling(): void
    {
        self::assertTrue(VideoContainers::has(VideoContainers::EDIT_TRACKS, '.MKV'));
        self::assertTrue(VideoContainers::has(VideoContainers::REWRITE_TRACKS, 'mov'));
        self::assertFalse(VideoContainers::has(VideoContainers::EDIT_TRACKS, 'mov'));
        self::assertFalse(VideoContainers::has(VideoContainers::EMBED_INTO, 'm4v'));
        self::assertFalse(VideoContainers::has(VideoContainers::PREVIEW, ''));
    }

    public function testEachRefusalNamesItsList(): void
    {
        self::assertSame('MKV, MP4, and M4V', VideoContainers::named(VideoContainers::EDIT_TRACKS));
        self::assertStringContainsString(VideoContainers::named(VideoContainers::EDIT_TRACKS), SubtitleApplyGates::TRACK_EDIT_CONTAINER);
        self::assertStringContainsString(str_replace(', and ', ', or ', VideoContainers::named(VideoContainers::REWRITE_TRACKS)), SubtitleActionRules::CONTAINER_NOT_REWRITABLE);
        self::assertStringContainsString(str_replace(' and ', ' or ', VideoContainers::named(VideoContainers::EMBED_INTO)), SubtitleActionRules::EMBED_CONTAINER);
    }

    /** Each list holds only what a feature checked on the tools does, and never two of one container. */
    public function testEachListIsDistinctAndLowercase(): void
    {
        foreach ([VideoContainers::EDIT_TRACKS, VideoContainers::REWRITE_TRACKS, VideoContainers::EMBED_INTO, VideoContainers::BLANK_FORCED_INTO, VideoContainers::EXTRACT_FROM, VideoContainers::PREVIEW] as $list) {
            self::assertSame(array_values(array_unique($list)), $list);
            self::assertSame(array_map(strtolower(...), $list), $list);
        }
        self::assertSame([], array_diff(VideoContainers::EDIT_TRACKS, VideoContainers::REWRITE_TRACKS), 'A container whose tracks can be edited can be rewritten.');
    }
}
