<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Inventory\InventoryVideoRow;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\MatchOutcome;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\UnmatchedSubtitle;
use App\MediaProcessing\Subtitles\Inventory\VideoMatch;
use PHPUnit\Framework\TestCase;

final class SubtitleInventoryTest extends TestCase
{
    public function testCountsAndFindsSourcesAcrossVideos(): void
    {
        $factory = new SubtitleInventoryFactory();
        $first = self::track($factory, 1, '11');
        $second = self::track($factory, 1, '12');
        $third = self::track($factory, 2, '21');
        $inventory = new SubtitleInventory([
            $factory->video(new InventoryVideoRow(1, '/tv/A.mkv', 'A.mkv', 1, 1, ''), null, [], '', null, [$first, $second]),
            $factory->video(new InventoryVideoRow(2, '/tv/B.mkv', 'B.mkv', 1, 1, ''), null, [], '', null, [$third]),
        ], [], [], false);

        self::assertSame(3, $inventory->sourceCount());
        self::assertSame($third, $inventory->find('embedded:2:uid:21'));
        self::assertNull($inventory->find('embedded:1:uid:21'));
    }

    public function testAnEmptyInventoryHasNoSources(): void
    {
        self::assertSame(0, (new SubtitleInventory([], [], [], false))->sourceCount());
    }

    public function testListedPathKeysHoldEveryListedFileAndNoTrack(): void
    {
        $factory = new SubtitleInventoryFactory();
        $tags = new SubtitleNameTags('srt', 'English', 'en', false, false, false, false);
        $external = $factory->external(1, '/tv/A.en.srt', '.en.srt', $tags, new MatchEvidence(MatchEvidenceKind::ExactStem));
        $unmatched = new UnmatchedSubtitle('/tv/subs_final.srt', $tags, VideoMatch::unmatched(MatchOutcome::NoEvidence, 'No episode number in the name.'), null);
        $inventory = new SubtitleInventory([
            $factory->video(new InventoryVideoRow(1, '/tv/A.mkv', 'A.mkv', 1, 1, ''), null, [], '', null, [$external, self::track($factory, 1, '11')]),
        ], [$unmatched], [], false);

        self::assertSame([
            PathNormalizer::onDiskKey('/tv/A.en.srt') => true,
            PathNormalizer::onDiskKey('/tv/subs_final.srt') => true,
        ], $inventory->listedPathKeys());
    }

    private static function track(SubtitleInventoryFactory $factory, int $videoId, string $uniqueId): SubtitleSource
    {
        return $factory->embedded($videoId, '/tv/x.mkv', $uniqueId, 1, '', 'en', 'en', ['forced' => false, 'hearingImpaired' => false, 'commentary' => false, 'default' => false], SubtitleFormat::Srt, 'UTF-8', 10, new SourceFingerprint(1, 1));
    }
}
