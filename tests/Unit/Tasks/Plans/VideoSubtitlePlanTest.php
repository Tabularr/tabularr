<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Core\Utils\PathNormalizer;
use App\Tasks\Plans\VideoSubtitlePlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoSubtitlePlanTest extends TestCase
{
    private const string PATH = '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04.mkv';

    public function testAValidPlanNamesEachVideoAndItsTracksInStreamOrder(): void
    {
        $plan = VideoSubtitlePlan::fromArray([
            'version' => 1,
            'entries' => [$this->entry([
                'tracks' => [
                    ['stream_order' => 4, 'unique_id' => '555', 'line_overrides' => []],
                    ['stream_order' => 2, 'unique_id' => '333', 'line_overrides' => ['10000:abc' => 'keep']],
                    ['stream_order' => 5, 'unique_id' => null],
                ],
            ])],
        ]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $entry = $plan->getValue()->entries()[0];
        self::assertSame(12, $entry->videoId);
        self::assertSame(PathNormalizer::normalize(self::PATH), $entry->targetPath());
        self::assertSame([PathNormalizer::normalize(self::PATH)], $plan->getValue()->targetPaths());
        self::assertSame(1_824_113_221, $entry->fingerprint()->size);
        self::assertSame([2, 4, 5], array_map(static fn($track): int => $track->streamOrder, $entry->tracks));
        self::assertSame('333', $entry->tracks[0]->uniqueId);
        self::assertSame(['10000:abc' => 'keep'], $entry->tracks[0]->lineOverrides);
        self::assertNull($entry->tracks[2]->uniqueId);
        self::assertSame([], $entry->tracks[2]->lineOverrides);
    }

    public function testATrackCarriesTheCuesOfTheEditStep(): void
    {
        $cue = ['start' => 1000, 'end' => 2000, 'text' => 'Edited', 'from' => '1000:abc'];
        $read = fn(mixed $cues): \App\Core\Models\Result => VideoSubtitlePlan::fromArray(['version' => 1, 'entries' => [$this->entry(['tracks' => [['stream_order' => 2, 'cues' => $cues]]])]]);

        $plan = $read([$cue]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame([$cue], array_map(static fn(\App\MediaProcessing\Subtitles\Cues\EditedCue $edited): array => $edited->toArray(), $plan->getValue()->entries()[0]->tracks[0]->editedCues));
        self::assertTrue($read([[...$cue, 'start' => -1]])->isFailure());
    }

    public function testAnEmptyUniqueIdReadsAsNone(): void
    {
        $plan = VideoSubtitlePlan::fromArray(['version' => 1, 'entries' => [$this->entry([
            'tracks' => [['stream_order' => 3, 'unique_id' => '  ']],
        ])]]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertNull($plan->getValue()->entries()[0]->tracks[0]->uniqueId);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidPlans(): iterable
    {
        $entry = [
            'video_id' => 12,
            'path' => self::PATH,
            'fingerprint' => ['size' => 10, 'mtime' => 1_790_000_000],
            'tracks' => [['stream_order' => 2, 'unique_id' => '333']],
        ];

        yield 'wrong version' => [['version' => 3, 'entries' => [$entry]], 'version'];
        yield 'unknown entry key' => [['version' => 1, 'entries' => [[...$entry, 'container' => 'mkv']]], 'Unknown key "container"'];
        yield 'no tracks' => [['version' => 1, 'entries' => [[...$entry, 'tracks' => []]]], 'names no track'];
        yield 'track not an object' => [['version' => 1, 'entries' => [[...$entry, 'tracks' => ['2']]]], 'must be an object'];
        yield 'unknown track key' => [['version' => 1, 'entries' => [[...$entry, 'tracks' => [['stream_order' => 2, 'title' => 'x']]]]], 'Unknown key "title"'];
        yield 'no stream order' => [['version' => 1, 'entries' => [[...$entry, 'tracks' => [['unique_id' => '333']]]]], 'stream order'];
        yield 'negative stream order' => [['version' => 1, 'entries' => [[...$entry, 'tracks' => [['stream_order' => -1]]]]], 'stream order'];
        yield 'same track twice' => [['version' => 1, 'entries' => [[...$entry, 'tracks' => [['stream_order' => 2], ['stream_order' => 2]]]]], 'stream 2 twice'];
        yield 'bad override' => [['version' => 1, 'entries' => [[...$entry, 'tracks' => [['stream_order' => 2, 'line_overrides' => ['a' => 'x']]]]]], 'keep or remove'];
        yield 'same video twice' => [['version' => 1, 'entries' => [$entry, $entry]], 'twice'];
        yield 'no fingerprint' => [['version' => 1, 'entries' => [[...$entry, 'fingerprint' => null]]], 'fingerprint'];
    }

    /** @param array<string, mixed> $raw */
    #[DataProvider('invalidPlans')]
    public function testAnInvalidPlanFailsWithItsReason(array $raw, string $reason): void
    {
        $plan = VideoSubtitlePlan::fromArray($raw);

        self::assertTrue($plan->isFailure());
        self::assertStringContainsString($reason, $plan->getMessage());
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function entry(array $overrides = []): array
    {
        return [
            'video_id' => 12,
            'path' => self::PATH,
            'fingerprint' => ['size' => 1_824_113_221, 'mtime' => 1_790_000_000],
            'tracks' => [['stream_order' => 2, 'unique_id' => '333', 'line_overrides' => []]],
            ...$overrides,
        ];
    }
}
