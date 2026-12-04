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
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Find\FindMixedAudioLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/** Mixed seasons match differing files and retain their comparison reports. */
final class FindMixedAudioLanguageTest extends TestCase
{
    use \Tests\Support\Tasks\SeasonFinderCharacterization;

    #[DataProvider('seasonCases')]
    public function testSeasonOutputsStayTheSame(string $case): void
    {
        $this->assertSeasonCharacterization(FindMixedAudioLanguage::class, $case);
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

    /** @param array<string, mixed> $options */
    private static function runOptionsWith(array $options): TaskRunOptions
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        return $runOptions;
    }

    /** @param array<string, mixed> $options */
    private function task(MediaInfoService $mediainfo, array $options = []): FindMixedAudioLanguage
    {
        return new FindMixedAudioLanguage(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfo,
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            new LanguageUtils(),
            self::runOptionsWith($options),
        );
    }

    /**
 * A mediainfo service that hands each path a record whose audio tracks carry the
 * given language tags, in order.
 *
 * @param array<string, list<string>> $languagesByPath
 */
    private function mediainfoFor(array $languagesByPath): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            function (TaskRunFile $item) use ($languagesByPath): Result {
                $languages = $languagesByPath[$item->getRealPath()] ?? [];
                $tracks = [];
                foreach ($languages as $language) {
                    $tracks[] = new MediaInfoAudio(language: $language);
                }
                return Result::successWithObject(new MediaInfoRecord(audioTracks: $tracks));
            },
        );
        return $service;
    }

    /** @return iterable<string, array{list<list<string>>, list<bool>}> */
    public static function seasonLayouts(): iterable
    {
        yield 'one odd file' => [[['eng'], ['jpn'], ['en']], [false, true, false]];
        yield 'tie' => [[['eng'], ['jpn']], [true, true]];
        yield 'tied leaders' => [[['eng'], ['en'], ['jpn'], ['ja'], ['fra']], [true, true, true, true, true]];
        yield 'uniform' => [[['eng'], ['en']], [false, false]];
        yield 'no audio majority' => [[[], [], ['eng']], [false, false, true]];
        yield 'undetermined majority' => [[['und'], [''], ['eng']], [false, false, true]];
        yield 'ordered layouts' => [[['eng', 'jpn'], ['jpn', 'eng'], ['en', 'ja']], [false, true, false]];
    }

    /** @param list<list<string>> $layouts
     * @param list<bool> $matches
     */
    #[DataProvider('seasonLayouts')]
    public function testOnlyDifferentLayoutsMatch(array $layouts, array $matches): void
    {
        $files = [];
        $byPath = [];
        foreach ($layouts as $index => $layout) {
            $file = new TaskRunFile('/library/Show/S01E0' . ($index + 1) . '.mkv');
            $files[] = $file;
            $byPath[$file->getRealPath()] = $layout;
        }
        $batch = new BatchContext($files);
        $this->task($this->mediainfoFor($byPath))->processBatch($batch);

        foreach ($files as $index => $file) {
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
            self::assertSame($matches[$index], $outcome->matched);
            self::assertNotNull($outcome->report);
            if (!$matches[$index] && in_array(true, $matches, true)) {
                self::assertStringContainsString('most common', $outcome->report->summary);
                self::assertSame(FileReportTagTone::Fact, $outcome->report->details[0]->tone);
            }
        }
    }

    public function testFailedProbesDoNotContributeToTheMostCommonLayout(): void
    {
        $files = array_map(
            static fn(int $episode): TaskRunFile => new TaskRunFile('/library/Show/S01E0' . $episode . '.mkv'),
            [1, 2, 3, 4],
        );
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'eng')])),
            Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'eng')])),
            Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'jpn')])),
            Result::databaseFailure('Probe unavailable'),
        );
        $batch = new BatchContext($files);
        $this->task($service)->processBatch($batch);

        self::assertSame([false, false, true, false], array_map(
            static fn(TaskRunFile $file): ?bool => $batch->getOutcome($file)?->matched,
            $files,
        ));
        self::assertSame(ItemResolution::Failed, $batch->getOutcome($files[3])?->resolution);
        $majority = $batch->getOutcome($files[0]);
        self::assertNotNull($majority);
        self::assertNotNull($majority->report);
        self::assertStringContainsString('most common', $majority->report->summary);
    }

    public function testASeasonWithDifferingLanguageLayoutsFlagsEveryMember(): void
    {
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => ['eng'],
            $b->getRealPath() => ['eng', 'jpn'],
        ]))->processBatch($batch);

        $outcomeA = $batch->getOutcome($a);
        $outcomeB = $batch->getOutcome($b);
        self::assertNotNull($outcomeA, 'a mixed-layout season flags every member');
        self::assertNotNull($outcomeB);
        self::assertTrue($outcomeA->matched);
        self::assertTrue($outcomeB->matched);
    }

    public function testAUniformSeasonIsStoppedWithReportedMisses(): void
    {
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => ['eng', 'jpn'],
            $b->getRealPath() => ['eng', 'jpn'],
        ]))->processBatch($batch);

        self::assertFalse($batch->getOutcome($a)?->hasEffect() ?? true, 'a single-layout season is stopped before processing');
        self::assertFalse($batch->getOutcome($b)?->hasEffect() ?? true);
    }

    public function testTrackOrderIsPartOfTheLayoutSoAReorderCountsAsMixed(): void
    {
        // Same two languages, different order -> different layout key -> flagged.
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => ['eng', 'jpn'],
            $b->getRealPath() => ['jpn', 'eng'],
        ]))->processBatch($batch);

        $outcomeA = $batch->getOutcome($a);
        $outcomeB = $batch->getOutcome($b);
        self::assertNotNull($outcomeA, 'track order is part of the layout');
        self::assertNotNull($outcomeB);
        self::assertTrue($outcomeA->matched);
        self::assertTrue($outcomeB->matched);
    }

    public function testTheSameLanguageUnderDifferentTagsIsNotMixed(): void
    {
        // 'jpn' and 'ja' are the same language. A layout key built from the raw
        // uppercased tag would read 'JPN' and 'JA' as two layouts and flag a
        // consistent season as mixed.
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => ['jpn'],
            $b->getRealPath() => ['ja'],
        ]))->processBatch($batch);

        self::assertFalse(
            $batch->getOutcome($a)?->hasEffect() ?? true,
            "'jpn' and 'ja' are one language, so the season is uniform and is stopped",
        );
        self::assertFalse($batch->getOutcome($b)?->hasEffect() ?? true);
    }

    public function testARegionalVariantDoesNotMakeASeasonMixed(): void
    {
        // en-US and eng are both English. The whole point of normalizing is that the
        // layout is about languages, not about how each encoder spelled the tag.
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => ['en-US'],
            $b->getRealPath() => ['eng'],
        ]))->processBatch($batch);

        self::assertFalse($batch->getOutcome($a)?->hasEffect() ?? true);
        self::assertFalse($batch->getOutcome($b)?->hasEffect() ?? true);
    }

    public function testTwoUnknownTagsStayDistinctInsteadOfCollapsingToUnd(): void
    {
        // The counterpart risk: folding everything the map does not carry into 'UND'
        // would turn the old false positive into a false negative. Two tags that are
        // genuinely different. And that normalizeToIso2() cannot resolve. Must still
        // read as two layouts.
        self::assertNull(
            (new LanguageUtils())->normalizeToIso2('qya'),
            'fixture guard: qya must be a tag the normalizer does NOT resolve',
        );
        self::assertNull((new LanguageUtils())->normalizeToIso2('tlh'));

        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => ['qya'],
            $b->getRealPath() => ['tlh'],
        ]))->processBatch($batch);

        $outcomeA = $batch->getOutcome($a);
        self::assertNotNull($outcomeA, 'unknown tags must not all collapse into one bucket');
        self::assertTrue($outcomeA->matched);
    }

    public function testMissingLanguageTagsCollapseToUndAndDoNotFlagAUniformSeason(): void
    {
        // A null language becomes 'UND'; two episodes that are both a single untagged
        // track share the layout ['UND'] and so are NOT mixed.
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => [],
            $b->getRealPath() => [],
        ]))->processBatch($batch);

        // Both episodes have an empty layout [] -> the same key -> uniform -> stopped.
        self::assertFalse($batch->getOutcome($a)?->hasEffect() ?? true);
        self::assertFalse($batch->getOutcome($b)?->hasEffect() ?? true);
    }

    // What the pass WRITES

    /**
 * Only the language list decides the verdict; the rest of the per-track table the task
 * records is what the result view actually SHOWS, and every field of it can stop being
 * written with the flagging above still correct. `force` and `default` are the pair
 * worth naming: they are rendered as 'Yes'/'No', so an absent tag has to come out 'No'
 * rather than blank. A nullable bool read as "unknown" would print an empty cell in a
 * column the user reads as an answer.
 */
    public function testTheRecordedTrackTableCarriesEveryFieldWithItsFallback(): void
    {
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            static function (TaskRunFile $item) use ($a): Result {
                if ($item->getRealPath() === $a->getRealPath()) {
                    return Result::successWithObject(new MediaInfoRecord(audioTracks: [
                        new MediaInfoAudio(
                            format: 'E-AC-3',
                            title: 'Surround',
                            language: 'eng',
                            default: true,
                            forced: true,
                        ),
                        // Nothing tagged at all. Every fallback fires at once.
                        new MediaInfoAudio(),
                    ]));
                }

                // A second, different layout so the season is mixed and both are processed.
                return Result::successWithObject(new MediaInfoRecord(audioTracks: [
                    new MediaInfoAudio(language: 'jpn'),
                ]));
            },
        );

        $batch = new BatchContext([$a, $b]);
        $this->task($service)->processBatch($batch);

        self::assertSame(['EN', 'UND'], $a->getItemDataValue('languageLayout'));
        self::assertSame(2, $a->getItemDataValue('audioTrackCount'));
        self::assertSame(
            [
                ['track' => 1, 'language' => 'EN', 'title' => 'Surround', 'codec' => 'E-AC-3', 'force' => 'Yes', 'default' => 'Yes'],
                ['track' => 2, 'language' => 'UND', 'title' => 'N/A', 'codec' => 'Unknown', 'force' => 'No', 'default' => 'No'],
            ],
            $a->getItemDataValue('audioTracks'),
            'Tracks are numbered from 1 in order; an untagged flag reads No, not blank.',
        );

        self::assertSame(['JA'], $b->getItemDataValue('languageLayout'));
        self::assertSame(1, $b->getItemDataValue('audioTrackCount'));
        self::assertTrue($batch->getBatchDataValue('hasMixedLayouts'));
    }

    /** A uniform season never claims mixed layouts, and never records the flag as false-y. */
    public function testAUniformSeasonNeverSetsTheMixedLayoutFlag(): void
    {
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');

        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => ['eng', 'jpn'],
            $b->getRealPath() => ['eng', 'jpn'],
        ]))->processBatch($batch);

        self::assertNull($batch->getBatchDataValue('hasMixedLayouts'));
        // The per-item table is still recorded. BeforeBatch reads every episode before it
        // decides, so the layout it derived is on the item either way.
        self::assertSame(['EN', 'JA'], $a->getItemDataValue('languageLayout'));
        self::assertSame(2, $a->getItemDataValue('audioTrackCount'));
    }

    /**
     * Episode one carries only a default English track, and episode two adds a Japanese dub
     * that is not the default.
     *
     * @param array<string, mixed> $options
     */
    private function extraDubSeasonIsFlagged(array $options): bool
    {
        $a = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/Season 01/S01E02.mkv');
        $tracks = [
            $a->getRealPath() => [new MediaInfoAudio(language: 'eng', default: true)],
            $b->getRealPath() => [new MediaInfoAudio(language: 'eng', default: true), new MediaInfoAudio(language: 'jpn', default: false)],
        ];
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            static fn(TaskRunFile $item): Result => Result::successWithObject(new MediaInfoRecord(audioTracks: $tracks[$item->getRealPath()])),
        );

        $batch = new BatchContext([$a, $b]);
        $this->task($service, $options)->processBatch($batch);
        return $batch->getOutcome($a)?->matched === true;
    }

    public function testAnExtraDubIsAMismatchByDefault(): void
    {
        self::assertTrue($this->extraDubSeasonIsFlagged([]));
    }

    public function testComparingTheDefaultTrackOnlyIgnoresAnExtraDub(): void
    {
        self::assertFalse($this->extraDubSeasonIsFlagged(['default_track_only' => true]));
    }

    public function testDefaultTrackSelectionUsesALaterDefaultInsteadOfTheFirstTrack(): void
    {
        $a = new TaskRunFile('/library/Show/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/S01E02.mkv');
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(language: 'jpn', default: false),
                new MediaInfoAudio(language: 'eng', default: true),
            ])),
            Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'eng', default: true)])),
        );
        $batch = new BatchContext([$a, $b]);

        $this->task($service, ['default_track_only' => true])->processBatch($batch);

        self::assertSame(['EN'], $a->getItemDataValue('languageLayout'));
        self::assertSame(['EN'], $b->getItemDataValue('languageLayout'));
        self::assertFalse($batch->shouldContinueBatch());
        self::assertFalse($batch->getOutcome($a)?->hasEffect() ?? true);
    }

    public function testUnknownTagsNormalizeWhitespaceAndCaseBeforeLayoutComparison(): void
    {
        $a = new TaskRunFile('/library/Show/S01E01.mkv');
        $b = new TaskRunFile('/library/Show/S01E02.mkv');
        $batch = new BatchContext([$a, $b]);
        $this->task($this->mediainfoFor([
            $a->getRealPath() => [' zzq '], $b->getRealPath() => ['ZZQ'],
        ]))->processBatch($batch);

        self::assertSame(['ZZQ'], $a->getItemDataValue('languageLayout'));
        self::assertFalse($batch->shouldContinueBatch());
    }


    /**
     * Each case's layouts, options, whether the first file matched, its summary, and the chips
     * of each report row: the file's own layout first, then each layout of the season, one chip
     * for each audio track.
     *
     * @return iterable<string, array{list<list<string>>, array<string, mixed>, bool, string, list<list<string>>}>
     */
    public static function comparisonReports(): iterable
    {
        yield 'different layout' => [[['eng', 'jpn'], ['eng'], ['eng']], [], true, 'Unlike the most common audio layout in the season', [['English', 'Japanese'], ['English', 'Japanese'], ['English']]];
        yield 'reference member' => [[['eng'], ['eng', 'jpn']], [], true, 'One of 2 audio layouts in the season, which has no most common one', [['English'], ['English'], ['English', 'Japanese']]];
        yield 'uniform' => [[['eng'], ['en']], [], false, "The season's episodes share one audio layout", [['English'], ['English']]];
        yield 'default only' => [[['eng', 'jpn'], ['eng']], ['default_track_only' => true], false, "The season's episodes share one audio layout", [['English'], ['English']]];
        yield 'no audio' => [[[], []], [], false, "The season's episodes have no audio track", [['No audio'], ['No audio']]];
        yield 'undetermined' => [[['und'], ['und']], [], false, "The season's episodes share one audio layout", [['Undetermined'], ['Undetermined']]];
        yield 'unknown code' => [[['qya'], ['tlh']], [], true, 'One of 2 audio layouts in the season, which has no most common one', [['QYA'], ['QYA'], ['TLH']]];
        yield 'four tracks' => [[['eng', 'eng', 'eng', 'eng'], ['eng', 'eng', 'eng'], ['eng', 'eng', 'eng']], [], true, 'Unlike the most common audio layout in the season', [['English', 'English', 'English', 'English'], ['English', 'English', 'English', 'English'], ['English', 'English', 'English']]];
    }

    /**
     * The layouts are data: the summary names no layout, and each layout is a row of chips, one
     * for each audio track, so the task monitor shows "English | English | English" rather than
     * "English, English, and English". Only the first season row carries the label.
     *
     * @param list<list<string>> $layouts
     * @param array<string, mixed> $options
     * @param list<list<string>> $rows
     */
    #[DataProvider('comparisonReports')]
    public function testAMatchAndAMissNameTheComparison(array $layouts, array $options, bool $matched, string $summary, array $rows): void
    {
        $files = [];
        $byPath = [];
        foreach ($layouts as $i => $layout) {
            $file = new TaskRunFile('/library/Show/Season 01/S01E0' . ($i + 1) . '.mkv');
            $files[] = $file;
            $byPath[$file->getRealPath()] = $layout;
        }
        $batch = new BatchContext($files);
        $this->task($this->mediainfoFor($byPath), $options)->processBatch($batch);
        $outcome = $batch->getOutcome($files[0]);
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($matched, $outcome->matched);
        self::assertFalse($outcome->changed);
        self::assertFalse($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        self::assertSame(['Audio', 'Season layouts', ...array_fill(0, count($rows) - 2, '')], array_column($outcome->report->details, 'label'));
        self::assertSame($matched ? FileReportTagTone::Found : FileReportTagTone::Fact, $outcome->report->details[0]->tone);
        self::assertSame(FileReportTagTone::Fact, $outcome->report->details[1]->tone);
        self::assertSame($rows, array_map(static fn($detail): array => array_column($detail->items, 'text'), $outcome->report->details));
        foreach ($files as $file) {
            self::assertNotNull($batch->getOutcome($file)?->report);
        }
    }

    public function testAnUnreadableFileCarriesTheMediaInfoCause(): void
    {
        $file = new TaskRunFile('/library/Show/Season 01/unreadable.mkv');
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::databaseFailure('Probe error at ' . $file->getRealPath()));
        $task = $this->task($service);
        $batch = new BatchContext([$file]);
        $task->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Failed, $outcome->resolution);
        self::assertFalse($outcome->hasEffect());
        self::assertNotNull($outcome->report);
        self::assertSame('Could not read the MediaInfo', $outcome->report->summary);
        self::assertSame('output', $outcome->report->details[0]->kind);
        self::assertStringContainsString('Probe error at ' . $file->getRealPath(), $outcome->report->details[0]->text);
        $result = $task->processItem($file);
        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the MediaInfo', \App\Tasks\Batch\Results\FileReport::failure($result)->summary);
    }

    public function testASecondTitleUsesItsOwnLayouts(): void
    {
        $a = new TaskRunFile('/library/First/S01E01.mkv');
        $b = new TaskRunFile('/library/First/S01E02.mkv');
        $c = new TaskRunFile('/library/Second/S01E01.mkv');
        $task = $this->task($this->mediainfoFor([
            $a->getRealPath() => ['eng'], $b->getRealPath() => ['jpn'], $c->getRealPath() => ['fra'],
        ]));
        $first = new BatchContext([$a, $b]);
        $second = new BatchContext([$c]);
        $task->processBatch($first);
        $task->processBatch($second);

        self::assertSame('One of 2 audio layouts in the season, which has no most common one', $first->getOutcome($a)?->report?->summary);
        $outcome = $second->getOutcome($c);
        self::assertNotNull($outcome);
        self::assertFalse($outcome->hasEffect());
        self::assertSame("The season's episodes share one audio layout", $outcome->report?->summary);
        self::assertSame(['French'], array_column($outcome->report->details[1]->items ?? [], 'text'));
    }
}
