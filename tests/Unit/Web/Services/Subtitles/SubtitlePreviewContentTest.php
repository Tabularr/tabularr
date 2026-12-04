<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Subtitles;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Services\Subtitles\SubtitlePreviewContent;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use PHPUnit\Framework\TestCase;

/** Covers {@see SubtitlePreviewContent}: each state carries what it names and nothing more. */
final class SubtitlePreviewContentTest extends TestCase
{
    public function testReadyCarriesTheCuesAndTheirFiles(): void
    {
        $cues = new CueList([new Cue(1, 0, 1000, 'Hi', 'Hi', false, false, false)]);

        $content = SubtitlePreviewContent::ready($cues, '/a.srt', '/a.sup', 12, true);

        self::assertSame(SubtitlePreviewState::Ready, $content->state);
        self::assertSame($cues, $content->cues);
        self::assertSame(['', '/a.srt', '/a.sup', 12, true], [$content->reason, $content->textPath, $content->imagePath, $content->bytes, $content->legacyEncoding]);
    }

    public function testTheOtherStatesHaveNoCuesOrFiles(): void
    {
        foreach ([
            [SubtitlePreviewContent::pending(), SubtitlePreviewState::Pending, ''],
            [SubtitlePreviewContent::failed('Down.'), SubtitlePreviewState::Failed, 'Down.'],
            [SubtitlePreviewContent::unreadable('Pictures.'), SubtitlePreviewState::Unreadable, 'Pictures.'],
        ] as [$content, $state, $reason]) {
            self::assertSame($state, $content->state);
            self::assertSame($reason, $content->reason);
            self::assertTrue($content->cues->isEmpty());
            self::assertNull($content->textPath);
            self::assertNull($content->imagePath);
            self::assertNull($content->bytes);
            self::assertFalse($content->legacyEncoding);
        }
    }
}
