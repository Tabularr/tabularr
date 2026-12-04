<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MediaInfoBreakdownLabels;
use PHPUnit\Framework\TestCase;

/** Codec merges preserve first-row metadata and clamp inconsistent distinct counts. */
final class MediaInfoBreakdownLabelsMutationTest extends TestCase
{
    /** Codec merges preserve the first metadata row and normalize counts. */
    public function testMergePreservesFirstRowMetadataAndNormalizesCounts(): void
    {
        self::assertSame([
            ['label' => 'SRT', 'value' => 'SRT', 'count' => 3, 'extra' => 'first'],
            ['label' => 'ASS', 'count' => 0],
        ], MediaInfoBreakdownLabels::applyToBreakdownRows('text.codecs', [
            ['label' => 'UTF-8', 'value' => null, 'count' => '1', 'extra' => 'first'],
            ['label' => 'SubRip', 'value' => 'SubRip', 'count' => 2, 'extra' => 'second'],
            ['label' => 'ASS'],
        ], true));
        self::assertSame(
            ['text' => ['unique_codecs' => 0, 'codecs' => [['format' => 'SRT', 'count' => 2]]]],
            MediaInfoBreakdownLabels::applyToTrackStats(['text' => ['unique_codecs' => 0, 'codecs' => [
                ['format' => 'UTF-8', 'count' => 1], ['format' => 'SubRip', 'count' => 1],
            ]]], true),
        );
    }

    /** Invalid kind payloads leave subsequent valid codec groups accessible. */
    public function testMalformedKindsRemainUntouchedWhileLaterKindsAreTranslated(): void
    {
        self::assertSame([
            'video' => 'invalid', 'audio' => ['codecs' => null],
            'text' => ['codecs' => [['format' => 'SRT', 'count' => 0]]],
        ], MediaInfoBreakdownLabels::applyToTrackStats([
            'video' => 'invalid', 'audio' => ['codecs' => null], 'text' => ['codecs' => [['format' => 'UTF-8']]],
        ], true));
    }
}
