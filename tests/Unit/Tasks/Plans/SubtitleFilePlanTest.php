<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;
use App\Tasks\Plans\SubtitleFileEntry;
use App\Tasks\Plans\SubtitleFilePlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleFilePlanTest extends TestCase
{
    private const string PATH = '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04.en.srt';

    public function testAValidPlanCarriesEachEntryInOrder(): void
    {
        $plan = $this->parse([
            'version' => 1,
            'entries' => [
                $this->entry(['line_overrides' => ['10000:abc' => 'keep', '30000:def' => 'remove']]),
                $this->entry(['video_id' => 13, 'path' => '/tv/Harbor Lights/Season 01/Harbor Lights - S01E05.srt', 'line_overrides' => []]),
            ],
        ]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $entries = $plan->getValue()->entries();
        self::assertCount(2, $entries);
        self::assertInstanceOf(SubtitleFileEntry::class, $entries[0]);
        self::assertSame(12, $entries[0]->videoId);
        self::assertSame(PathNormalizer::normalize(self::PATH), $entries[0]->targetPath());
        self::assertSame(41213, $entries[0]->fingerprint()->size);
        self::assertSame(1_790_000_000, $entries[0]->fingerprint()->mtime);
        self::assertSame(['10000:abc' => 'keep', '30000:def' => 'remove'], $entries[0]->lineOverrides);
        self::assertSame([], $entries[1]->lineOverrides);
        self::assertSame(
            [PathNormalizer::normalize(self::PATH), PathNormalizer::normalize('/tv/Harbor Lights/Season 01/Harbor Lights - S01E05.srt')],
            $plan->getValue()->targetPaths(),
        );
    }

    public function testAnEntryWithoutLineOverridesHasNone(): void
    {
        $entry = $this->entry();
        unset($entry['line_overrides']);

        $plan = $this->parse(['version' => 1, 'entries' => [$entry]]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame([], $plan->getValue()->entries()[0]->lineOverrides);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidPlans(): iterable
    {
        $entry = [
            'video_id' => 12,
            'path' => self::PATH,
            'fingerprint' => ['size' => 41213, 'mtime' => 1_790_000_000],
        ];

        yield 'wrong version' => [['version' => 2, 'entries' => [$entry]], 'version'];
        yield 'no entries' => [['version' => 1, 'entries' => []], 'at least one entry'];
        yield 'unknown entry key' => [['version' => 1, 'entries' => [[...$entry, 'language' => 'en']]], 'Unknown key "language"'];
        yield 'no video id' => [['version' => 1, 'entries' => [[...$entry, 'video_id' => 0]]], 'video ID'];
        yield 'relative path' => [['version' => 1, 'entries' => [[...$entry, 'path' => 'Show.en.srt']]], 'absolute path'];
        yield 'no fingerprint' => [['version' => 1, 'entries' => [array_diff_key($entry, ['fingerprint' => true])]], 'fingerprint'];
        yield 'no modification time' => [['version' => 1, 'entries' => [[...$entry, 'fingerprint' => ['size' => 1]]]], 'modification time'];
        yield 'bad override action' => [['version' => 1, 'entries' => [[...$entry, 'line_overrides' => ['10000:abc' => 'drop']]]], 'keep or remove'];
        yield 'override list' => [['version' => 1, 'entries' => [[...$entry, 'line_overrides' => ['keep']]]], 'must be an object'];
        yield 'same file twice' => [['version' => 1, 'entries' => [$entry, $entry]], 'twice'];
        yield 'new name in another folder' => [['version' => 1, 'entries' => [[...$entry, 'new_name' => '../Show.en.srt']]], 'new name in its own folder'];
        yield 'new name with another extension' => [['version' => 1, 'entries' => [[...$entry, 'new_name' => 'Show.en.ass']]], 'its own extension'];
        yield 'new name with no stem' => [['version' => 1, 'entries' => [[...$entry, 'new_name' => '.srt']]], 'new name'];
        yield 'unknown taken-name choice' => [['version' => 1, 'entries' => [[...$entry, 'on_conflict' => 'overwrite']]], 'taken name'];
    }

    public function testANameAndLanguageEntryCarriesItsNewNameAndChoice(): void
    {
        $plan = $this->parse(['version' => 1, 'entries' => [$this->entry(['new_name' => 'Show.en.sdh.SRT', 'on_conflict' => 'keep_both'])]]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame('Show.en.sdh.SRT', $plan->getValue()->entries()[0]->newName);
        self::assertSame(SubtitleNameConflict::KeepBoth, $plan->getValue()->entries()[0]->onConflict);
        self::assertSame('', $this->parse(['version' => 1, 'entries' => [$this->entry()]])->getValue()->entries()[0]->newName);
    }

    /** @param array<string, mixed> $raw */
    #[DataProvider('invalidPlans')]
    public function testAnInvalidPlanFailsWithItsReason(array $raw, string $reason): void
    {
        $plan = $this->parse($raw);

        self::assertTrue($plan->isFailure());
        self::assertStringContainsString($reason, $plan->getMessage());
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<SubtitleFilePlan>
     */
    private function parse(array $raw): Result
    {
        return SubtitleFilePlan::fromArray($raw);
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
            'fingerprint' => ['size' => 41213, 'mtime' => 1_790_000_000],
            'line_overrides' => [],
            ...$overrides,
        ];
    }
}
