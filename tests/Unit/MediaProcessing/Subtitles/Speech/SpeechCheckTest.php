<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A check names what the aligner found as the kind New Subtitles shows, keeps every figure the
 * Sync to Audio step shows through its JSON, and gives the change to write only when there is one.
 */
final class SpeechCheckTest extends TestCase
{
    /** @return iterable<string, array{list<SubtitleSyncPart>, list<int>, SpeechCheckKind}> */
    public static function changes(): iterable
    {
        yield 'no part' => [[], [], SpeechCheckKind::InSync];
        yield 'a shift under a tenth of a second' => [[SubtitleSyncPart::everyLine(1.0, -60)], [], SpeechCheckKind::InSync];
        yield 'the small step between 24 and 23.976' => [[SubtitleSyncPart::everyLine(24000 / 23976, 0)], [], SpeechCheckKind::Speed];
        yield 'lines late' => [[SubtitleSyncPart::everyLine(1.0, -2_300)], [], SpeechCheckKind::Late];
        yield 'lines early' => [[SubtitleSyncPart::everyLine(1.0, 1_200)], [], SpeechCheckKind::Early];
        yield 'a frame rate pair' => [[SubtitleSyncPart::everyLine(SubtitleSpeed::PalToFilm->factor(1.0), 300)], [], SpeechCheckKind::Speed];
        yield 'a drift' => [[SubtitleSyncPart::everyLine(1.0006, 0)], [], SpeechCheckKind::Drift];
        yield 'parts' => [[SubtitleSyncPart::range(1, 40, 1.0, 0), SubtitleSyncPart::range(41, null, 1.0, -90_000)], [], SpeechCheckKind::Parts];
        yield 'no shift with lines taken out' => [[SubtitleSyncPart::range(1, 40, 1.0, 0)], [41, 42], SpeechCheckKind::Cut];
    }

    /**
     * @param list<SubtitleSyncPart> $parts
     * @param list<int> $removed The lines no part covers, which the check lists.
     */
    #[DataProvider('changes')]
    public function testNamesWhatTheAlignerFound(array $parts, array $removed, SpeechCheckKind $kind): void
    {
        $check = self::check($parts, 42);

        self::assertSame($kind, $check->kind());
        self::assertSame($parts === [] ? [] : $removed, $check->removedLines);
        self::assertSame($kind->hasChange(), $check->change() !== null);
    }

    public function testARefusalNamesItsReason(): void
    {
        self::assertSame(SpeechCheckKind::TooFewLines, self::refused(SpeechRefusal::TooFewLines)->kind());
        self::assertSame(SpeechCheckKind::Unclear, self::refused(SpeechRefusal::NotClearlyBest)->kind());
        self::assertSame(SpeechCheckKind::Unclear, self::refused(SpeechRefusal::CoversTooLittle)->kind());
        self::assertSame(SpeechCheckKind::Unclear, self::refused(SpeechRefusal::NoPiecesAgree)->kind());
        self::assertSame(SpeechCheckKind::Unclear, self::refused(SpeechRefusal::PartsCross)->kind());
        self::assertSame(SpeechCheckKind::OnlyDub, SpeechCheck::profileRefused(SpeechProfileRefusal::OnlyDubs, '2026-12-09 10:00:00')->kind());
        self::assertSame(SpeechCheckKind::NotRead, SpeechCheck::profileRefused(SpeechProfileRefusal::ReadFailed, '2026-12-09 10:00:00')->kind());
        self::assertSame(SpeechCheckKind::Waiting, SpeechCheck::waiting()->kind());
        self::assertNull(self::refused(SpeechRefusal::NotClearlyBest)->change());
    }

    public function testADriftIsHowFarTheLastLineMovesMoreThanTheFirst(): void
    {
        $check = self::check([SubtitleSyncPart::everyLine(1.0006, 0)], 40, 2_000_000);

        self::assertSame(1_200, $check->driftMs());
    }

    public function testItsJsonKeepsEveryFigure(): void
    {
        $parts = [new SubtitleSyncPart([1, 2, 3, 7, 8], 1.0, -400), SubtitleSyncPart::range(9, null, 25 / (24000 / 1001), 1_500)];
        $alignment = SpeechAlignment::lined(12, $parts, [4.6, 9.2], 11, 0.48, 4.6, 1.3, [SubtitleSpeed::None, SubtitleSpeed::PalToFilm], 0.7, 0.8, -400, 1.0);
        $check = SpeechCheck::ofAlignment($alignment, self::profile(), 'English', 1_900_000, '2026-12-09 10:00:00');

        $back = SpeechCheck::fromJson($check->toJson());

        self::assertNotNull($back);
        self::assertSame($check->toJson(), $back->toJson());
        self::assertSame([1, 2, 3, 7, 8], $back->parts[0]->lines);
        self::assertTrue($back->parts[1]->throughEnd);
        self::assertSame([4, 5, 6], $back->removedLines);
        self::assertTrue($back->coversOnlyPart);
        self::assertSame('English', $back->audioLanguage);
        self::assertSame('5.1', $back->audioLayout);
        self::assertSame('center', $back->audioChannel);
        self::assertSame(SpeechCheckKind::Parts, $back->kind());
    }

    /** A refusal of parts that cross keeps how many lines they would have put out of order. */
    public function testItsJsonKeepsHowManyLinesCrossingPartsWouldPutOutOfOrder(): void
    {
        $alignment = SpeechAlignment::lined(1_499, [SubtitleSyncPart::range(1, 700, 1.0, 0), SubtitleSyncPart::range(701, null, 1.0, -1_100)], [5.0, 4.0], 1_400, 0.95, 4.0, 1.3, [SubtitleSpeed::None], 0.9, 0.9, 0, 1.0)->crossing(18);
        $check = SpeechCheck::ofAlignment($alignment, self::profile(), 'English', 1_900_000, '2026-12-09 10:00:00');

        $back = SpeechCheck::fromJson($check->toJson());

        self::assertNotNull($back);
        self::assertSame(SpeechRefusal::PartsCross, $back->refusal);
        self::assertSame(18, $back->crossingLines);
        self::assertSame([], $back->parts);
        self::assertNull($back->change());
    }

    public function testUnreadableJsonIsNoCheck(): void
    {
        self::assertNull(SpeechCheck::fromJson('not json'));
        self::assertNull(SpeechCheck::fromJson('{"parts": [[1]]}'));
    }

    /** @param list<SubtitleSyncPart> $parts */
    private static function check(array $parts, int $lines, int $lastLineMs = 1_000_000): SpeechCheck
    {
        $alignment = SpeechAlignment::lined($lines, $parts, array_fill(0, count($parts), 8.0), $lines, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, 0, 1.0);

        return SpeechCheck::ofAlignment($alignment, self::profile(), 'English', $lastLineMs, '2026-12-09 10:00:00');
    }

    private static function refused(SpeechRefusal $refusal): SpeechCheck
    {
        $alignment = SpeechAlignment::refused(30, $refusal, 30, 0.4, 1.1, 1.4, [SubtitleSpeed::None], 0.2, 0.3, -1_000, 1.0);

        return SpeechCheck::ofAlignment($alignment, self::profile(), 'English', 1_000_000, '2026-12-09 10:00:00');
    }

    private static function profile(): SpeechProfile
    {
        return new SpeechProfile(str_repeat("\x80", 200_000), -10.0, new SpeechAudioTrack(1, 'eac3', 6, '5.1', 'en', ''), SpeechChannel::Center);
    }
}
