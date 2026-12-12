<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitlesView;
use App\Web\Services\NewSubtitlesPage;
use App\Web\Services\NewSubtitleStrip;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleTextLanguages;

/**
 * The values of the strip Edit Subtitles shows when Review opened it.
 *
 * Mirrors: src/Web/Services/NewSubtitleStrip.php
 */
final class NewSubtitleStripTest extends TestCase
{
    /**
     * A strip of a walk names the steps that fix the alerts of every subtitle of the walk that
     * waits, so the dialog marks the steps of each subtitle it has selected and not only of the
     * one it previews. A subtitle that is checked, or that has no alert a step fixes, names none.
     */
    public function testAStripOfAWalkNamesTheAlertStepsOfEverySubtitleOfTheWalkThatWaits(): void
    {
        $asked = [];
        $rows = [
            7 => self::row(7, NewSubtitleReason::New),
            8 => self::row(8, NewSubtitleReason::VideoChanged),
            9 => self::row(9, NewSubtitleReason::VideoChanged, NewSubtitlesView::Checked),
        ];
        $page = self::createStub(NewSubtitlesPage::class);
        $page->method('rowsByIds')->willReturnCallback(static function (array $ids, bool $readMissing = false) use (&$asked, $rows): array {
            $asked[] = [$ids, $readMissing];

            return array_values(array_filter($rows, static fn(NewSubtitlePageRow $row): bool => in_array($row->listing->id, $ids, true)));
        });
        $page->method('waitingAmong')->willReturn([7, 8]);

        $fields = (new NewSubtitleStrip($page, self::createStub(ViewRenderer::class)))->fields(7, readMissing: true, walk: [7, 8, 9]);

        self::assertSame([[[7], true], [[8, 9], false]], $asked, 'Only the strip\'s own row reads the facts nothing has read, and the rest of the walk comes from the facts already known, because reading them would read every video\'s tracks on each drawing of the strip.');
        self::assertNotNull($fields);
        self::assertSame([], $fields['steps'], 'The strip\'s own row has no alert a step fixes.');
        self::assertSame([['id' => 8, 'steps' => ['sync' => []]]], $fields['walkAlerts'], 'The row whose video changed is answered by Basic Sync, whose alert the strip writes as its sentence and not as a label.');
    }

    /** A strip that Review did not open on a walk names no other subtitle's steps. */
    public function testAStripWithoutAWalkNamesNoOtherSubtitlesSteps(): void
    {
        $page = self::createStub(NewSubtitlesPage::class);
        $page->method('rowsByIds')->willReturn([self::row(8, NewSubtitleReason::VideoChanged)]);
        $page->method('waitingAmong')->willReturn([8]);

        $fields = (new NewSubtitleStrip($page, self::createStub(ViewRenderer::class)))->fields(8);

        self::assertNotNull($fields);
        self::assertSame(['sync'], $fields['steps']);
        self::assertSame([], $fields['walkAlerts']);
    }

    private static function row(int $id, NewSubtitleReason $reason, NewSubtitlesView $status = NewSubtitlesView::Waiting): NewSubtitlePageRow
    {
        $listing = new NewSubtitleListing($id, 100 + $id, null, 'Show - S01E0' . $id . '.en.srt', '/media/tv/Show/Show - S01E0' . $id . '.en.srt', NewSubtitleSource::Scan, $reason, '2026-11-28 10:00:00', null, 1, 'Show', 2020, 'series', 1, $id);

        return new NewSubtitlePageRow($listing, $status, '', 'en', 'English', false, false, false, '', '', NewSubtitleAlerts::of($reason, SubtitleRowFacts::describe(null, null, null, language: SubtitleTextLanguages::english())));
    }
}
