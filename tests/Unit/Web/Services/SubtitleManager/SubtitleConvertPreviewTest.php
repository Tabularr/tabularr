<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\SubtitleManager\SubtitleConvertPreview;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use PHPUnit\Framework\TestCase;

final class SubtitleConvertPreviewTest extends TestCase
{
    public function testEachStateCarriesWhatItKnows(): void
    {
        $converted = ['before' => new CueList([]), 'after' => new CueList([]), 'afterText' => 'converted', 'changes' => [], 'keeps' => [], 'drops' => []];
        $fingerprint = new SourceFingerprint(41, 7);

        $ready = SubtitleConvertPreview::ready('ass', 'srt', 'source', $converted, null, $fingerprint);
        $pending = SubtitleConvertPreview::pending();
        $failed = SubtitleConvertPreview::failed('The file cannot be read.', $fingerprint);

        self::assertSame([SubtitlePreviewState::Ready, 'ass', 'srt', 'source', $fingerprint, ''], [$ready->state, $ready->source, $ready->target, $ready->sourceText, $ready->fingerprint, $ready->reason]);
        self::assertSame([SubtitlePreviewState::Pending, null, ''], [$pending->state, $pending->converted, $pending->afterText()]);
        self::assertSame([SubtitlePreviewState::Failed, 'The file cannot be read.', $fingerprint], [$failed->state, $failed->reason, $failed->fingerprint]);
    }

    public function testTheAfterTextIsTheCleanedTextOnlyWhenTheCleanWrites(): void
    {
        $converted = ['before' => new CueList([]), 'after' => new CueList([]), 'afterText' => 'converted', 'changes' => [], 'keeps' => [], 'drops' => []];
        $clean = ['before' => new CueList([]), 'after' => new CueList([]), 'afterText' => 'cleaned', 'wouldWrite' => true, 'skipped' => '', 'changes' => [], 'reasons' => []];

        self::assertSame('converted', SubtitleConvertPreview::ready('ass', 'srt', '', $converted, null, null)->afterText());
        self::assertSame('cleaned', SubtitleConvertPreview::ready('ass', 'srt', '', $converted, $clean, null)->afterText());
        self::assertSame('converted', SubtitleConvertPreview::ready('ass', 'srt', '', $converted, [...$clean, 'wouldWrite' => false], null)->afterText());
    }
}
