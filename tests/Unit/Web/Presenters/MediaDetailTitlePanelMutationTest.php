<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Web\Presenters\MediaDetailTitlePanel;
use App\Web\Repositories\TitleDetailsSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Title panels suppress absent facts and merge language counts before ranking them. */
final class MediaDetailTitlePanelMutationTest extends TestCase
{
    /** Title durations round at minute and hour transitions. */
    #[DataProvider('durations')]
    public function testDurationsRoundAtMinuteAndHourBoundaries(float $seconds, string $expected): void
    {
        $panel = $this->panel(['runtime' => $seconds, 'total_duration' => $seconds]);
        self::assertSame($expected, array_column($panel->about, 'value', 'label')['Runtime'] ?? '');
        self::assertSame($expected, array_column($panel->library, 'value', 'label')['Total runtime'] ?? '');
    }

    /** @return iterable<string, array{float, string}> */
    public static function durations(): iterable
    {
        yield 'zero' => [0.0, ''];
        yield 'below half minute' => [29.0, ''];
        yield 'half minute' => [30.0, '1m'];
        yield 'above half minute' => [31.0, '1m'];
        yield 'whole hour' => [3600.0, '1h'];
        yield 'hour and minute' => [3660.0, '1h 01m'];
    }

    /** Empty title facts omit their rows and count tables. */
    public function testEmptyFactsDoNotLeaveEmptyRowsOrCountTables(): void
    {
        $panel = $this->panel(['kind' => 'series', 'group_count' => 0, 'member_count' => 0]);
        self::assertSame([], $panel->about);
        self::assertSame([['label' => 'Files', 'value' => '0']], $panel->library);
        self::assertSame([], $panel->counts);
        self::assertSame([], $this->panel(['kind' => 'movie', 'member_count' => 3])->counts);
        self::assertSame([['label' => 'Files', 'value' => '0']], $this->panel(['kind' => 'movie', 'member_count' => 3])->library);
    }

    /** Language aliases merge before sorting and retain unknown counts. */
    public function testLanguagesMergeBeforeRankingAndUnknownCountsRemainVisible(): void
    {
        $languages = self::createStub(LanguageUtils::class);
        $languages->method('displayName')->willReturnMap([['a', 'Alpha'], ['alias', 'Alpha'], ['b', 'Beta'], ['', '']]);
        $summary = TitleDetailsSummary::fromRow(['kind' => 'series', 'file_count' => 3, 'status' => ' ended ', 'release_date' => 'not 2026-01-02'], [
            'audioLanguages' => ['b' => 2, 'a' => 1, 'alias' => 2, '' => 1],
        ]);
        $panel = MediaDetailTitlePanel::fromSummary($summary, new ByteFormatter(), $languages);
        self::assertSame([
            ['label' => 'Alpha', 'count' => 3, 'share' => '100%'],
            ['label' => 'Beta', 'count' => 2, 'share' => '67%'],
            ['label' => 'Unknown', 'count' => 1, 'share' => '33%'],
        ], $panel->counts[0]['rows']);
        self::assertSame(0, $panel->counts[0]['more']);
        self::assertContains(['label' => 'Status', 'value' => 'Ended'], $panel->about);
        self::assertContains(['label' => 'Released', 'value' => 'not 2026-01-02'], $panel->about);
    }

    /** Count shares clamp oversized totals and tolerate empty libraries. */
    public function testCountSharesClampAndZeroFilesAvoidDivision(): void
    {
        foreach ([0 => '0%', 1 => '100%'] as $files => $share) {
            $summary = TitleDetailsSummary::fromRow(['file_count' => $files], ['videoFormats' => ['HEVC' => 2]]);
            $panel = MediaDetailTitlePanel::fromSummary($summary, new ByteFormatter(), new LanguageUtils());
            self::assertSame([['label' => 'HEVC', 'count' => 2, 'share' => $share]], $panel->counts[0]['rows']);
        }
    }

    /** @param array<string, mixed> $row */
    private function panel(array $row): MediaDetailTitlePanel
    {
        return MediaDetailTitlePanel::fromSummary(TitleDetailsSummary::fromRow($row, []), new ByteFormatter(), new LanguageUtils());
    }
}
