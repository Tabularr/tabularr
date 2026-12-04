<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\SubtitleManager\SubtitleStepPreview;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use PHPUnit\Framework\TestCase;

final class SubtitleStepPreviewTest extends TestCase
{
    public function testEachStateCarriesWhatItKnows(): void
    {
        $clean = ['before' => new CueList([]), 'after' => new CueList([]), 'afterText' => '', 'wouldWrite' => false, 'skipped' => '', 'changes' => [], 'reasons' => []];
        $fingerprint = new SourceFingerprint(41, 7);

        $ready = SubtitleStepPreview::ready($clean, $fingerprint, 'Show.en.srt');
        $pending = SubtitleStepPreview::pending();
        $failed = SubtitleStepPreview::failed('The file cannot be read.', $fingerprint);

        self::assertSame([SubtitlePreviewState::Ready, $clean, $fingerprint, 'Show.en.srt', ''], [$ready->state, $ready->clean, $ready->fingerprint, $ready->name, $ready->reason]);
        self::assertSame([SubtitlePreviewState::Pending, null, null], [$pending->state, $pending->clean, $pending->fingerprint]);
        self::assertSame([SubtitlePreviewState::Failed, 'The file cannot be read.', $fingerprint, null], [$failed->state, $failed->reason, $failed->fingerprint, $failed->clean]);
    }
}
