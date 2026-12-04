<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Find\FindMixedAudioLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * Find Mixed Audio Language spells a language the way {@see LanguageUtils} does.
 *
 * The finder turns each track's tag into a string for its layout comparison, and a copy of
 * "how do I spell a language?" of its own drifts: it once used `strtoupper($raw)`, so a season
 * whose episodes were tagged 'jpn' and 'ja', one language in two spellings, was reported as
 * having mixed audio languages. Every expectation here is derived from LanguageUtils at run
 * time, so the authority is what the finder is held to.
 */
final class AudioLanguageVocabularyTest extends TestCase
{
    /**
 * Pairs of tags that name the SAME language in different ways. Each row is checked
 * against LanguageUtils before it is used, so a row cannot quietly become vacuous if
 * the map changes underneath it.
 *
 * @return iterable<string, array{string, string}>
 */
    public static function equivalentTagPairs(): iterable
    {
        yield 'ISO-639-2/T vs ISO-639-1 (Japanese)' => ['jpn', 'ja'];
        yield 'ISO-639-2 vs ISO-639-1 (English)'    => ['eng', 'en'];
        yield 'regional vs bare (English)'          => ['en-US', 'eng'];
        yield 'regional vs bare (Portuguese)'       => ['pt-BR', 'por'];
        yield 'bibliographic vs terminological (German)' => ['ger', 'deu'];
        yield 'bibliographic vs terminological (French)' => ['fre', 'fra'];
        yield 'bibliographic vs terminological (Chinese)' => ['chi', 'zho'];
        yield 'underscore separator (Spanish)'      => ['es_MX', 'spa'];
        yield 'case difference'                     => ['ENG', 'eng'];
        yield 'surrounding whitespace'              => [' eng ', 'eng'];
    }

    /**
 * @return iterable<string, array{string, string}>
 */
    public static function genuinelyDifferentTagPairs(): iterable
    {
        yield 'English vs Japanese' => ['eng', 'jpn'];
        yield 'German vs Dutch'     => ['deu', 'nld'];
        yield 'Spanish vs Portuguese' => ['spa', 'por'];
    }

    /**
 * The floor. Without it, deleting provider rows would leave a green test that proves
 * nothing. The failure mode this suite has hit before.
 */
    public function testTheProvidersCoverEnoughGroundToBeWorthTrusting(): void
    {
        self::assertGreaterThanOrEqual(
            10,
            iterator_count(self::equivalentTagPairs()),
            'the equivalence table has shrunk — it is the only thing holding the finders to LanguageUtils',
        );
        self::assertGreaterThanOrEqual(3, iterator_count(self::genuinelyDifferentTagPairs()));
    }

    /**
 * Fixture guard: every "equivalent" row must actually be equivalent per the authority,
 * and every "different" row must actually differ. If LanguageUtils stops folding one
 * of these, this fails here. Loudly and in one place. Instead of silently turning
 * the behavioral assertions below into tautologies.
 */
    public function testTheEquivalenceTableAgreesWithTheAuthority(): void
    {
        $languageUtils = new LanguageUtils();

        foreach (self::equivalentTagPairs() as $label => [$left, $right]) {
            $normalizedLeft = $languageUtils->normalizeToIso2($left);
            self::assertNotNull($normalizedLeft, "'{$left}' no longer resolves ({$label})");
            self::assertSame(
                $normalizedLeft,
                $languageUtils->normalizeToIso2($right),
                "'{$left}' and '{$right}' are no longer the same language ({$label})",
            );
        }

        foreach (self::genuinelyDifferentTagPairs() as $label => [$left, $right]) {
            self::assertNotSame(
                $languageUtils->normalizeToIso2($left),
                $languageUtils->normalizeToIso2($right),
                "'{$left}' and '{$right}' now normalize alike ({$label})",
            );
        }
    }

    #[DataProvider('equivalentTagPairs')]
    public function testTheLayoutFinderReadsEquivalentTagsAsOneLanguage(string $left, string $right): void
    {
        $a = new TaskRunFile('/library/Show/Specials/S00E01.mkv');
        $b = new TaskRunFile('/library/Show/Specials/S00E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->mixedLanguageFinder([
            $a->getRealPath() => [$left],
            $b->getRealPath() => [$right],
        ])->processBatch($batch);

        self::assertFalse(
            $batch->getOutcome($a)?->hasEffect() ?? true,
            "'{$left}' and '{$right}' are one language, so this season is not mixed",
        );
        self::assertFalse($batch->getOutcome($b)?->hasEffect() ?? true);
    }

    /**
 * The positive control. Everything above asserts that something does NOT happen, so
 * a finder that flagged nothing at all. Or that had been stubbed into inertness.
 * Would pass every one of them.
 */
    #[DataProvider('genuinelyDifferentTagPairs')]
    public function testTheLayoutFinderStillFlagsAGenuineMismatch(string $left, string $right): void
    {
        $a = new TaskRunFile('/library/Show/Specials/S00E01.mkv');
        $b = new TaskRunFile('/library/Show/Specials/S00E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->mixedLanguageFinder([
            $a->getRealPath() => [$left],
            $b->getRealPath() => [$right],
        ])->processBatch($batch);

        $outcome = $batch->getOutcome($a);
        self::assertNotNull($outcome, "'{$left}' vs '{$right}' is a real mismatch and must still be flagged");
        self::assertTrue($outcome->matched);
    }

    /**
 * The finder against the authority, so a file tagged 'jpn' reads as the one tagged 'ja' does.
 *
 * @param string $tag
 */
    #[DataProvider('everyTagUsedAnywhereInThisTest')]
    public function testTheFinderSpellsATagTheWayTheNormalizerDoes(string $tag): void
    {
        $expected = (new LanguageUtils())->normalizeToIso2($tag);
        self::assertNotNull($expected, "fixture guard: '{$tag}' must resolve");

        $layoutItem = new TaskRunFile('/library/Show/Specials/S00E01.mkv');
        $layoutOther = new TaskRunFile('/library/Show/Specials/S00E02.mkv');
        $this->mixedLanguageFinder([
            $layoutItem->getRealPath() => [$tag],
            // A second, different layout so the batch is flagged and processing continues.
            $layoutOther->getRealPath() => [$tag, $tag],
        ])->processBatch(new BatchContext([$layoutItem, $layoutOther]));

        self::assertSame(
            [$expected],
            $layoutItem->getItemDataValue('languageLayout'),
            "FindMixedAudioLanguage spells '{$tag}' differently from LanguageUtils",
        );
    }

    /** @return iterable<string, array{string}> */
    public static function everyTagUsedAnywhereInThisTest(): iterable
    {
        $seen = [];
        foreach ([self::equivalentTagPairs(), self::genuinelyDifferentTagPairs()] as $pairs) {
            foreach ($pairs as [$left, $right]) {
                foreach ([$left, $right] as $tag) {
                    if (!isset($seen[$tag])) {
                        $seen[$tag] = true;
                        yield $tag => [$tag];
                    }
                }
            }
        }
    }

    /**
 * An unresolvable tag keeps its raw form instead of folding into 'UND'. This is the
 * other half of the contract: normalizing must not make two languages the map does
 * not carry look identical.
 */
    public function testAnUnresolvableTagIsKeptRatherThanCollapsedToUnd(): void
    {
        self::assertNull(
            (new LanguageUtils())->normalizeToIso2('qya'),
            "fixture guard: 'qya' must be a tag the normalizer does NOT resolve",
        );

        $item = new TaskRunFile('/library/Show/Specials/S00E01.mkv');
        $other = new TaskRunFile('/library/Show/Specials/S00E02.mkv');
        $this->mixedLanguageFinder([$item->getRealPath() => ['qya'], $other->getRealPath() => ['qya', 'qya']])
            ->processBatch(new BatchContext([$item, $other]));

        self::assertSame(['QYA'], $item->getItemDataValue('languageLayout'));
    }

    /** @param array<string, list<string>> $languagesByPath */
    private function mixedLanguageFinder(array $languagesByPath): FindMixedAudioLanguage
    {
        return new FindMixedAudioLanguage(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoFor($languagesByPath),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            new LanguageUtils(),
            new TaskRunOptions(),
        );
    }


    /** @param array<string, list<string>> $languagesByPath */
    private function mediainfoFor(array $languagesByPath): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            function (TaskRunFile $item) use ($languagesByPath): Result {
                $tracks = [];
                foreach ($languagesByPath[$item->getRealPath()] ?? [] as $language) {
                    $tracks[] = new MediaInfoAudio(language: $language);
                }
                return Result::successWithObject(new MediaInfoRecord(audioTracks: $tracks));
            },
        );
        return $service;
    }

    /** BatchLogPresenter and Logger are both final, so this is a real, silent presenter. */
    private function silentPresenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );

        return new BatchLogPresenter($logger, self::createStub(ProcessState::class));
    }
}
