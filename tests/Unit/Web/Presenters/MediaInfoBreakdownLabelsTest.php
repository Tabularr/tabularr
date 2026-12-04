<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\Cast;
use App\Web\Presenters\MediaInfoBreakdownLabels;
use PHPUnit\Framework\TestCase;

/**
 * Locks the statistics side of the friendly labels: buckets that collapse onto one name are
 * summed rather than listed twice, the filter value follows the merged label, and the whole
 * thing is inert when the preference is off.
 */
final class MediaInfoBreakdownLabelsTest extends TestCase
{
    /**
     * The cached stats payload is untyped JSON, so read it back through narrowing helpers
     * rather than chaining offsets into `mixed`.
     *
     * @param array<array-key, mixed> $trackStats
     * @return list<array{format: string, count: int}>
     */
    private static function codecRows(array $trackStats, string $kind): array
    {
        $kindStats = $trackStats[$kind] ?? null;
        if (!is_array($kindStats) || !is_array($kindStats['codecs'] ?? null)) {
            return [];
        }

        $rows = [];
        foreach ($kindStats['codecs'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'format' => Cast::toString($row['format'] ?? ''),
                'count'  => Cast::toInt($row['count'] ?? 0),
            ];
        }

        return $rows;
    }

    /** @param array<array-key, mixed> $trackStats */
    private static function uniqueCodecs(array $trackStats, string $kind): ?int
    {
        $kindStats = $trackStats[$kind] ?? null;
        if (!is_array($kindStats) || !isset($kindStats['unique_codecs'])) {
            return null;
        }

        return Cast::toInt($kindStats['unique_codecs']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{label: string, value: string, count: int}>
     */
    private static function plainRows(array $rows): array
    {
        return array_map(
            static fn(array $row): array => [
                'label' => Cast::toString($row['label'] ?? ''),
                'value' => Cast::toString($row['value'] ?? ''),
                'count' => Cast::toInt($row['count'] ?? 0),
            ],
            $rows,
        );
    }

    public function testBucketsSharingALabelAreMergedAndCountsSummed(): void
    {
        $trackStats = [
            'text' => [
                'total'         => 100,
                'unique_codecs' => 3,
                'codecs'        => [
                    ['format' => 'UTF-8', 'count' => 60],
                    ['format' => 'ASS', 'count' => 30],
                    ['format' => 'SubRip', 'count' => 10],
                ],
            ],
        ];

        $result = MediaInfoBreakdownLabels::applyToTrackStats($trackStats, true);

        self::assertSame(
            [
                ['format' => 'SRT', 'count' => 70],
                ['format' => 'ASS', 'count' => 30],
            ],
            self::codecRows($result, 'text'),
        );
    }

    /** The merged list is re-sorted, so a merge that overtakes a bigger bucket ranks correctly. */
    public function testMergedBucketIsReSortedByItsCombinedCount(): void
    {
        $trackStats = [
            'text' => [
                'codecs' => [
                    ['format' => 'ASS', 'count' => 50],
                    ['format' => 'UTF-8', 'count' => 30],
                    ['format' => 'SubRip', 'count' => 25],
                ],
            ],
        ];

        $rows = self::codecRows(MediaInfoBreakdownLabels::applyToTrackStats($trackStats, true), 'text');

        self::assertSame(['format' => 'SRT', 'count' => 55], $rows[0]);
    }

    public function testUniqueCodecCountDropsByTheNumberOfMergedRows(): void
    {
        $trackStats = [
            'text' => [
                'unique_codecs' => 3,
                'codecs'        => [
                    ['format' => 'UTF-8', 'count' => 60],
                    ['format' => 'SubRip', 'count' => 10],
                    ['format' => 'ASS', 'count' => 30],
                ],
            ],
        ];

        $result = MediaInfoBreakdownLabels::applyToTrackStats($trackStats, true);

        self::assertSame(2, self::uniqueCodecs($result, 'text'));
    }

    public function testUniqueCodecCountIsUntouchedWhenNothingMerges(): void
    {
        $trackStats = [
            'audio' => [
                'unique_codecs' => 2,
                'codecs'        => [
                    ['format' => 'AAC', 'count' => 5],
                    ['format' => 'MLP FBA', 'count' => 1],
                ],
            ],
        ];

        $result = MediaInfoBreakdownLabels::applyToTrackStats($trackStats, true);

        self::assertSame(2, self::uniqueCodecs($result, 'audio'));
        self::assertSame(
            [['format' => 'AAC', 'count' => 5], ['format' => 'TrueHD', 'count' => 1]],
            self::codecRows($result, 'audio'),
        );
    }

    public function testDisabledPreferenceLeavesTheStatsCompletelyUntouched(): void
    {
        $trackStats = [
            'text' => [
                'unique_codecs' => 2,
                'codecs'        => [
                    ['format' => 'UTF-8', 'count' => 60],
                    ['format' => 'SubRip', 'count' => 10],
                ],
            ],
        ];

        self::assertSame($trackStats, MediaInfoBreakdownLabels::applyToTrackStats($trackStats, false));
    }

    /**
     * A breakdown groups by `format` alone, so there is no profile to read. Leaving the raw
     * name is the honest option rather than guessing which tracks were Layer 3.
     */
    public function testMpegAudioKeepsItsRawNameInStatsWhereNoProfileExists(): void
    {
        $trackStats = [
            'audio' => ['codecs' => [['format' => 'MPEG Audio', 'count' => 42]]],
        ];

        $result = MediaInfoBreakdownLabels::applyToTrackStats($trackStats, true);

        self::assertSame([['format' => 'MPEG Audio', 'count' => 42]], self::codecRows($result, 'audio'));
    }

    public function testMissingOrMalformedTrackStatsAreLeftAlone(): void
    {
        self::assertSame([], MediaInfoBreakdownLabels::applyToTrackStats([], true));
        self::assertSame(
            ['audio' => ['total' => 3]],
            MediaInfoBreakdownLabels::applyToTrackStats(['audio' => ['total' => 3]], true),
        );
    }

    // -------------------------------------------------------------------------
    // Live "Show all" breakdown rows (label + value + count)
    // -------------------------------------------------------------------------

    public function testBreakdownRowsMergeAndTheFilterValueFollowsTheLabel(): void
    {
        $rows = [
            ['label' => 'UTF-8', 'value' => 'UTF-8', 'count' => 60],
            ['label' => 'SubRip', 'value' => 'SubRip', 'count' => 10],
        ];

        $result = self::plainRows(MediaInfoBreakdownLabels::applyToBreakdownRows('text.codecs', $rows, true));

        // The click-through filter must select the merged set, not whichever raw value came
        // first. FilterConditionBuilder expands "SRT" back to UTF-8 + SubRip.
        self::assertSame([['label' => 'SRT', 'value' => 'SRT', 'count' => 70]], $result);
    }

    /**
     * Only the codec dimensions are format breakdowns. `audio.format_commercials` is a
     * different column that is already a friendly name.
     */
    public function testNonCodecDimensionsAreNeverTouched(): void
    {
        $rows = [['label' => 'UTF-8', 'value' => 'UTF-8', 'count' => 1]];

        self::assertSame($rows, MediaInfoBreakdownLabels::applyToBreakdownRows('audio.format_commercials', $rows, true));
        self::assertSame($rows, MediaInfoBreakdownLabels::applyToBreakdownRows('title.studios', $rows, true));
        self::assertSame($rows, MediaInfoBreakdownLabels::applyToBreakdownRows('files.extensions.video', $rows, true));
        // `general` has no translation table at all.
        self::assertSame($rows, MediaInfoBreakdownLabels::applyToBreakdownRows('general.codecs', $rows, true));
    }

    public function testBreakdownRowsAreUntouchedWhenDisabled(): void
    {
        $rows = [['label' => 'UTF-8', 'value' => 'UTF-8', 'count' => 1]];

        self::assertSame($rows, MediaInfoBreakdownLabels::applyToBreakdownRows('text.codecs', $rows, false));
    }
}
