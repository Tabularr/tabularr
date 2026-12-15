<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Core\Utils\PathNormalizer;
use App\Tasks\Plans\SubtitleEmbedPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleEmbedPlanTest extends TestCase
{
    private const string VIDEO = '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04.mkv';

    private const string SRT = '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04.en.sdh.srt';

    public function testAValidPlanNamesEachVideoAndTheFilesToEmbedWithTheirLanguageAndType(): void
    {
        $plan = SubtitleEmbedPlan::fromArray(['version' => 1, 'entries' => [self::entry()]]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $entry = $plan->getValue()->entries()[0];
        self::assertSame(12, $entry->videoId);
        self::assertSame([PathNormalizer::normalize(self::VIDEO)], $plan->getValue()->targetPaths(), 'The task works on the video.');
        self::assertSame(1_824_113_221, $entry->fingerprint()->size);
        $file = $entry->files[0];
        self::assertSame(PathNormalizer::normalize(self::SRT), $file->path);
        self::assertSame(41_213, $file->fingerprint()->size);
        self::assertSame('en', $file->language);
        self::assertFalse($file->forced);
        self::assertTrue($file->hearingImpaired);
    }

    public function testAVideoKeepsItsContainerOnlyWhenThePlanSaysSo(): void
    {
        $plain = SubtitleEmbedPlan::fromArray(['version' => 1, 'entries' => [self::entry()]]);
        $kept = SubtitleEmbedPlan::fromArray(['version' => 1, 'entries' => [['keeps_container' => true] + self::entry()]]);

        self::assertTrue($plain->isSuccess(), $plain->getMessage());
        self::assertFalse($plain->getValue()->entries()[0]->keepsContainer);
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertTrue($kept->getValue()->entries()[0]->keepsContainer);
    }

    public function testAFileWithNoLanguageEmbedsAsUndetermined(): void
    {
        $entry = self::entry();
        $entry['files'] = [['language' => ''] + self::file()];
        $entry['files'][] = ['path' => '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04.pt-BR.srt', 'fingerprint' => ['size' => 9, 'mtime' => 1_790_000_000], 'language' => 'pt-BR'];

        $plan = SubtitleEmbedPlan::fromArray(['version' => 1, 'entries' => [$entry]]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame(['', 'pt-BR'], array_map(static fn($file): string => $file->language, $plan->getValue()->entries()[0]->files));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidEntries(): iterable
    {
        $entry = self::entry();
        yield 'no file' => [['files' => []] + $entry, 'names no subtitle file'];
        yield 'a file in another folder' => [['files' => [['path' => '/tv/Other/Other.en.srt'] + self::file()]] + $entry, 'not beside its video'];
        yield 'a language that is not a code' => [['files' => [['language' => 'English!'] + self::file()]] + $entry, 'not a code'];
        yield 'a file with no fingerprint' => [['files' => [['path' => self::SRT, 'language' => 'en']]] + $entry, 'fingerprint'];
        yield 'an unknown file key' => [['files' => [['title' => 'English'] + self::file()]] + $entry, 'Unknown key "title"'];
        yield 'a container mark that is no yes or no' => [['keeps_container' => 'mp4'] + $entry, 'invalid container mark'];
        yield 'a relative video' => [['path' => 'Season 01/Harbor Lights - S01E04.mkv'] + $entry, 'absolute path'];
    }

    /** @param array<string, mixed> $entry */
    #[DataProvider('invalidEntries')]
    public function testAnInvalidEntryIsRefusedWithTheFieldItNames(array $entry, string $message): void
    {
        $plan = SubtitleEmbedPlan::fromArray(['version' => 1, 'entries' => [$entry]]);

        self::assertTrue($plan->isFailure());
        self::assertStringContainsString($message, $plan->getMessage());
    }

    public function testAFileTwoVideosNameIsRefused(): void
    {
        $other = ['video_id' => 13, 'path' => '/tv/Harbor Lights/Season 01/Harbor Lights - S01E05.mkv'] + self::entry();

        $plan = SubtitleEmbedPlan::fromArray(['version' => 1, 'entries' => [self::entry(), $other]]);

        self::assertTrue($plan->isFailure());
        self::assertStringContainsString('twice', $plan->getMessage());
    }

    /** @return array{video_id: int, path: string, fingerprint: array{size: int, mtime: int}, files: list<array<string, mixed>>} */
    private static function entry(): array
    {
        return [
            'video_id' => 12,
            'path' => self::VIDEO,
            'fingerprint' => ['size' => 1_824_113_221, 'mtime' => 1_790_000_000],
            'files' => [self::file()],
        ];
    }

    /** @return array{path: string, fingerprint: array{size: int, mtime: int}, language: string, forced: bool, hearing_impaired: bool} */
    private static function file(): array
    {
        return [
            'path' => self::SRT,
            'fingerprint' => ['size' => 41_213, 'mtime' => 1_790_000_000],
            'language' => 'en',
            'forced' => false,
            'hearing_impaired' => true,
        ];
    }
}
