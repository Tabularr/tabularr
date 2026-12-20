<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\SubtitleManager\SubtitleStepText;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use PHPUnit\Framework\TestCase;

final class SubtitleStepTextTest extends TestCase
{
    public function testATextReadKnowsItsFileAndFormat(): void
    {
        $fingerprint = new SourceFingerprint(12, 3);
        $read = SubtitleStepText::read('text', '/cache/entry/t2.ASS', $fingerprint);

        self::assertTrue($read->isRead());
        self::assertSame(['text', '/cache/entry/t2.ASS', 'ass'], [$read->text, $read->path, $read->extension]);
        self::assertEquals($fingerprint->ofText('text', 'ass'), $read->fingerprint);
    }

    public function testPendingAndFailedHoldNoText(): void
    {
        $fingerprint = new SourceFingerprint(12, 3);
        $failed = SubtitleStepText::failed('The file cannot be read.', $fingerprint);

        self::assertSame(SubtitlePreviewState::Pending, SubtitleStepText::pending()->state);
        self::assertFalse(SubtitleStepText::pending()->isRead());
        self::assertSame([SubtitlePreviewState::Failed, 'The file cannot be read.', '', $fingerprint], [$failed->state, $failed->reason, $failed->text, $failed->fingerprint]);
    }
}
