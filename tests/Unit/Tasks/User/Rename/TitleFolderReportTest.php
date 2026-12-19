<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Services\ServarrTitleRecords;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaManager\TitleFolders\TitleFolderComparer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\TitleFolderReport;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;

/**
 * Find Renamed Title Folders reads each title's suggested folder once, puts the title's row on its
 * first file and never asks the media manager to rename anything.
 */
#[AllowMockObjectsWithoutExpectations]
final class TitleFolderReportTest extends TestCase
{
    private const string TITLE = '/media/Series/Receiver (2024) {tvdb-447835}';

    /** @var ServarrProcessor&MockObject */
    private ServarrProcessor $servarr;

    private MediaTitleFolderChoiceRepository $keeps;

    /** @var list<array{int, int, ?int, array<array-key, mixed>}> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->servarr = $this->createMock(ServarrProcessor::class);
        $this->servarr->expects(self::never())->method('renameTitleDirectory');
        $keeps = $this->createMock(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(null, MediaTitleFolderChoice::class));
        $this->keeps = $keeps;
    }

    public function testItRunsOncePerTitle(): void
    {
        self::assertSame(BatchMode::TITLE, $this->task()->getDefaultBatchMode());
    }

    /** The title is compared once, and the title's row and each of its files carry the verdict and its values. */
    public function testAnIdChangeIsTheTitlesVerdictOnEachOfItsFiles(): void
    {
        $this->servarr->expects(self::once())->method('suggestTitleDirectory')->with(self::TITLE)
            ->willReturn(self::suggestion('Receiver (2024) {tvdb-447826}', '447826'));
        [$batch, $first, $second] = $this->batch();

        $this->task()->processBatch($batch);

        $row = $batch->getOutcome($first);
        self::assertTrue($row?->matched);
        self::assertSame('The folder names tvdb-447835, and Main holds tvdb-447826', $row->report?->summary);
        $values = [
            'differences'      => 'ID changed',
            'priority'         => 2,
            'folder'           => 'Receiver (2024) {tvdb-447835}',
            'suggested_folder' => 'Receiver (2024) {tvdb-447826}',
            'folder_id'        => 'tvdb-447835',
            'manager_id'       => 'tvdb-447826',
            'kept'             => '',
        ];
        self::assertSame([$values, $values], array_map(static fn(array $file): array => $file[3], $this->files));
        self::assertSame(41, $this->files[0][1]);
        $firstSummary = $batch->getOutcome($first)?->report?->summary;
        $secondOutcome = $batch->getOutcome($second);
        self::assertNotNull($secondOutcome);
        self::assertSame($firstSummary, $secondOutcome->report?->summary);
        self::assertTrue($secondOutcome->matched);
    }

    /**
     * Romance as a real Sonarr 5 library held it on 2026-11-13: TVDB 438923, The Romance (2021),
     * while the folder's TVDB 475104 answered the live MBC series of 2002.
     */
    public function testAWrongTitleHeldRanksFirstOffersNoFolderAndSaysHowToFixIt(): void
    {
        $this->servarr->method('suggestTitleDirectory')->willReturn(Result::successWithObject(new MediaManagerFolderSuggestion(
            'Romance (2002) {tvdb-475104}',
            'The Romance (2021) {tvdb-438923}',
            true,
            'tvdb',
            '438923',
            heldTitle    : 'The Romance (2021)',
            folderId     : '475104',
            folderIdTitle: 'Romance (2002)',
        )));
        [$batch, $first] = $this->batch();

        $this->task()->processBatch($batch);

        $row = $batch->getOutcome($first);
        self::assertTrue($row?->matched);
        self::assertSame('Main holds The Romance (2021), tvdb-438923, and the folder names Romance (2002), tvdb-475104', $row->report?->summary);
        self::assertSame(
            ['Wrong title held', 'The folder is right and Main holds the wrong series. In Main, remove the series without deleting its files, then add it again by searching tvdb:475104.'],
            array_map(static fn($detail): string => $detail->kind === 'tags' ? implode(', ', array_column($detail->items, 'text')) : $detail->text, $row->report->details),
        );
        self::assertSame([
            'differences'      => 'Wrong title held',
            'priority'         => 1,
            'folder'           => 'Romance (2002) {tvdb-475104}',
            'suggested_folder' => '',
            'folder_id'        => 'tvdb-475104',
            'manager_id'       => 'tvdb-438923',
            'kept'             => '',
        ], $this->recorded()[0] ?? []);
    }

    /**
     * A Receiver folder whose id was typed as Romance's answers a live series too. The row stays
     * Wrong title held, but the folder's name settles nothing, so the report asks the user to
     * check both titles and gives no re-add.
     */
    public function testAWrongTitleHeldWhoseFolderNameSettlesNothingAsksTheUserToCheck(): void
    {
        $this->servarr->method('suggestTitleDirectory')->willReturn(Result::successWithObject(new MediaManagerFolderSuggestion(
            'Receiver (2024) {tvdb-475104}',
            'Receiver (2024) {tvdb-447826}',
            true,
            'tvdb',
            '447826',
            heldTitle    : 'Receiver (2024)',
            folderId     : '475104',
            folderIdTitle: 'Romance (2002)',
        )));
        [$batch, $first] = $this->batch();

        $this->task()->processBatch($batch);

        $row = $batch->getOutcome($first);
        self::assertTrue($row?->matched);
        self::assertSame('Main holds Receiver (2024), tvdb-447826, and the folder names Romance (2002), tvdb-475104', $row->report?->summary);
        self::assertSame(
            ['Wrong title held', 'The folder name does not settle which series is right. Check whether it holds Romance (2002) or Receiver (2024), then correct the series in Main or the ID in the folder name.'],
            array_map(static fn($detail): string => $detail->kind === 'tags' ? implode(', ', array_column($detail->items, 'text')) : $detail->text, $row->report->details),
        );
        self::assertSame(['Wrong title held', 1, ''], [$this->recorded()[0]['differences'] ?? null, $this->recorded()[0]['priority'] ?? null, $this->recorded()[0]['suggested_folder'] ?? null]);
    }

    public function testAKeptNameStillListsAWrongTitleHeld(): void
    {
        $this->servarr->method('suggestTitleDirectory')->willReturn(Result::successWithObject(new MediaManagerFolderSuggestion(
            'Receiver (2024) {tvdb-447835}',
            'Other (2021) {tvdb-9}',
            true,
            'tvdb',
            '9',
            heldTitle    : 'Other (2021)',
            folderId     : '447835',
            folderIdTitle: 'Receiver (2024)',
        )));
        $keeps = $this->createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(
            new MediaTitleFolderChoice(3, 'Receiver (2024) {tvdb-447835}', 'tvdb-9', '2026-11-13 10:00:00'),
            MediaTitleFolderChoice::class,
        ));
        $this->keeps = $keeps;
        [$batch, $first] = $this->batch();

        $this->task()->processBatch($batch);

        self::assertTrue($batch->getOutcome($first)?->matched);
        self::assertSame(['Wrong title held', 'Kept'], [$this->recorded()[0]['differences'] ?? null, $this->recorded()[0]['kept'] ?? null]);
    }

    /** @return iterable<string, array{Result<MediaManagerFolderSuggestion>, string, string}> */
    public static function answers(): iterable
    {
        yield 'a match' => [self::suggestion('Receiver (2024) {tvdb-447835}', '447835'), 'unchanged', 'The folder matches Main'];
        yield 'a copy' => [
            Result::noOp('Sonarr holds series 5 at "/media/Other/Receiver", which is another folder than this one.')->withFailureReason(MediaManagerNoItemReason::HeldAtAnotherFolder),
            'skipped',
            'Main holds this title at another folder',
        ];
        yield 'a title Sonarr does not hold' => [Result::noOp('Sonarr Main has not matched the title yet.'), 'matched', 'Main does not hold this title'];
        yield 'a request that went unanswered' => [Result::dependencyFailure('Could not read the suggested title folder'), 'failed', 'The media manager did not answer for this title'];
        yield 'a kind with no folder format' => [Result::successWithObject(MediaManagerFolderSuggestion::unsupported('Receiver (2024) {tvdb-447835}')), 'skipped', 'Main does not rename this kind of title'];
        yield 'a deleted id' => [
            Result::successWithObject(new MediaManagerFolderSuggestion('Receiver (2024) {tvdb-447835}', null, true, 'tvdb', '447835', goneAtSource: true)),
            'matched',
            'Main reports tvdb-447835 deleted at TVDB',
        ];
        yield 'a replaced id' => [
            Result::successWithObject(new MediaManagerFolderSuggestion('Receiver (2024) {tvdb-447835}', 'Receiver (2024) {tvdb-447835}', true, 'tvdb', '447835', replacementId: '447826')),
            'matched',
            'TVDB replaced tvdb-447835 with tvdb-447826',
        ];
    }

    /** @param Result<MediaManagerFolderSuggestion> $answer */
    #[DataProvider('answers')]
    public function testEveryAnswerSaysWhatItMeansForTheTitle(Result $answer, string $lane, string $summary): void
    {
        $this->servarr->method('suggestTitleDirectory')->willReturn($answer);
        [$batch, $first] = $this->batch();

        $this->task()->processBatch($batch);

        $outcome = $batch->getOutcome($first);
        self::assertSame($summary, $outcome?->report?->summary);
        self::assertSame($lane, match (true) {
            $outcome->isFailed() => 'failed',
            $outcome->isSkipped() => 'skipped',
            $outcome->matched => 'matched',
            default => 'unchanged',
        });
        self::assertSame($lane === 'matched', $this->files !== []);
    }

    public function testATitleNoMediaManagerCoversIsListedAsNotManaged(): void
    {
        $this->servarr->expects(self::never())->method('suggestTitleDirectory');
        [$batch, $first] = $this->batch();

        $this->task(type: null)->processBatch($batch);

        self::assertTrue($batch->getOutcome($first)?->matched);
        self::assertSame('Not managed', $this->files[0][3]['differences']);
        self::assertSame(9, $this->files[0][3]['priority']);
    }

    public function testAKeptUnmanagedFolderIsLeftOut(): void
    {
        $keeps = $this->createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(
            new MediaTitleFolderChoice(3, 'Receiver (2024) {tvdb-447835}', '', '2026-11-13 10:00:00'),
            MediaTitleFolderChoice::class,
        ));
        $this->keeps = $keeps;
        [$batch, $first] = $this->batch();

        $this->task(type: null)->processBatch($batch);

        self::assertSame('The folder name is kept on purpose', $batch->getOutcome($first)?->report?->summary);
        self::assertSame([], $this->recorded());
    }

    public function testMusicAndAFileOutsideATitleAreSkipped(): void
    {
        $this->servarr->expects(self::never())->method('suggestTitleDirectory');
        [$batch, $first] = $this->batch();
        $this->task(kind: MediaKind::Music)->processBatch($batch);
        self::assertSame('This report covers series and movies', $batch->getOutcome($first)?->report?->summary);

        [$batch, $first] = $this->batch();
        $this->task(titlePath: '')->processBatch($batch);
        self::assertSame('The file is in no library, so it has no title folder', $batch->getOutcome($first)?->report?->summary);
    }

    public function testAKeptNameIsListedOnlyWhenTheRunIncludesKeptNames(): void
    {
        $this->servarr->method('suggestTitleDirectory')->willReturn(self::suggestion('Receiver Extended Edition (2024) {tvdb-447835}', '447835'));
        $keeps = $this->createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(
            new MediaTitleFolderChoice(3, 'Receiver (2024) {tvdb-447835}', 'tvdb-447835', '2026-11-13 10:00:00'),
            MediaTitleFolderChoice::class,
        ));
        $this->keeps = $keeps;

        [$batch, $first] = $this->batch();
        $this->task()->processBatch($batch);
        self::assertSame('The folder name is kept on purpose', $batch->getOutcome($first)?->report?->summary);
        self::assertSame([], $this->recorded());

        [$batch, $first] = $this->batch();
        $this->task(includeKept: true)->processBatch($batch);
        self::assertTrue($batch->getOutcome($first)?->matched);
        $values = $this->recorded()[0] ?? [];
        self::assertSame(['Shortened', 'Kept'], [$values['differences'] ?? null, $values['kept'] ?? null]);
    }

    /**
     * A folder Shorten Long Paths for Windows shortened is left out as kept for that reason, and a
     * run that includes kept names lists it with that reason in its Kept column.
     */
    public function testAFolderShortenLongPathsForWindowsShortenedIsKeptForThatReason(): void
    {
        $this->servarr->method('suggestTitleDirectory')->willReturn(self::suggestion('Receiver Extended Edition (2024) {tvdb-447835}', '447835'));
        $keeps = $this->createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(
            new MediaTitleFolderChoice(3, 'Receiver (2024) {tvdb-447835}', 'tvdb-447835', '2026-12-05 10:00:00', MediaTitleFolderChoice::REASON_SHORTENED),
            MediaTitleFolderChoice::class,
        ));
        $this->keeps = $keeps;

        [$batch, $first] = $this->batch();
        $this->task()->processBatch($batch);
        self::assertSame(NameMark::fromStars('*Shorten Long Paths for Windows* shortened the folder name, which is kept on purpose'), $batch->getOutcome($first)?->report?->summary);

        [$batch, $first] = $this->batch();
        $this->task(includeKept: true)->processBatch($batch);
        self::assertSame('Kept, Shortened for Windows', $this->recorded()[0]['kept'] ?? null);
    }

    /**
     * A folder whose name an option of a rename task gave is left out with that option's name, and a
     * run that includes kept names says in its Kept column what the option did.
     */
    #[DataProvider('optionReasons')]
    public function testAFolderNameAnOptionGaveIsKeptForThatReason(string $reason, string $options, string $kept): void
    {
        $this->servarr->method('suggestTitleDirectory')->willReturn(self::suggestion('Receiver Extended ★ Edition (2024) {tvdb-447835}', '447835'));
        $keeps = $this->createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(
            new MediaTitleFolderChoice(3, 'Receiver (2024) {tvdb-447835}', 'tvdb-447835', '2026-12-15 10:00:00', $reason),
            MediaTitleFolderChoice::class,
        ));
        $this->keeps = $keeps;

        [$batch, $first] = $this->batch();
        $this->task()->processBatch($batch);
        self::assertFalse($batch->getOutcome($first)?->matched);
        self::assertSame($options . ' gave the folder name, which is kept on purpose', $batch->getOutcome($first)->report?->summary);

        [$batch, $first] = $this->batch();
        $this->task(includeKept: true)->processBatch($batch);
        self::assertSame($kept, $this->recorded()[0]['kept'] ?? null);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function optionReasons(): iterable
    {
        yield 'characters' => [MediaTitleFolderChoice::REASON_CHARACTERS, 'Replace Special Characters', 'Kept, Special Characters Replaced'];
        yield 'title length' => [MediaTitleFolderChoice::REASON_TITLE_LENGTH, 'Shorten Long Titles', 'Kept, Long Title Shortened'];
        yield 'both' => [MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH, 'Replace Special Characters and Shorten Long Titles', 'Kept, Special Characters Replaced and Long Title Shortened'];
    }

    /** @return list<array<array-key, mixed>> The values each recorded row carries. */
    private function recorded(): array
    {
        return array_map(static fn(array $file): array => $file[3], $this->files);
    }

    /** @return Result<MediaManagerFolderSuggestion> */
    private static function suggestion(string $suggested, string $managerId): Result
    {
        return Result::successWithObject(new MediaManagerFolderSuggestion('Receiver (2024) {tvdb-447835}', $suggested, true, 'tvdb', $managerId));
    }

    /** @return array{BatchContext, TaskRunFile, TaskRunFile} */
    private function batch(): array
    {
        $this->files = [];
        $first = new TaskRunFile(self::TITLE . '/Season 01/Receiver - S01E01.mkv');
        $second = new TaskRunFile(self::TITLE . '/Season 01/Receiver - S01E02.mkv');
        foreach ([$first, $second] as $index => $file) {
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 41 + $index, 'media_entry_ids' => []]);
        }
        $batch = new BatchContext([$first, $second]);
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('linkFile')->willReturnCallback(function (int $job, int $file, ?int $group, array $values): Result {
            $this->files[] = [$job, $file, $group, $values];
            return Result::successWithInt(1);
        });
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('updateResultColumns')->willReturn(Result::successWithInt(1));
        $batch->setResultRecorder(new TaskResultRecorder($repository, $jobs, self::createStub(LoggerInterface::class), 9));

        return [$batch, $first, $second];
    }

    private function task(?string $type = 'sonarr', MediaKind $kind = MediaKind::Series, string $titlePath = self::TITLE, bool $includeKept = false): TitleFolderReport
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn($titlePath);
        $kinds = self::createStub(MediaTypeClassifier::class);
        $kinds->method('getMediaKind')->willReturn($kind);
        $options = new TaskRunOptions();
        $options->initialize(['include_kept' => $includeKept]);

        return new TitleFolderReport(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $titles,
            $kinds,
            MediaManagerPorts::router(self::createStub(LoggerInterface::class), $type),
            new MediaManagerFolderRenamers(MediaManagerPorts::keyed(new ServarrTitleRecords($this->servarr, new ServarrLanguageMapper(new LanguageUtils())))),
            MediaManagerPorts::pathContexts($type),
            new TitleFolderComparer(),
            $this->keeps,
            $options,
            $this->presenter(),
        );
    }

    /** A real BatchLogPresenter, which is final. The task only calls setShowItemPath() on it. */
    private function presenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        return new BatchLogPresenter(
            new Logger(LogThreshold::Silent, LogThreshold::Silent, new LogClock($config), 'test', 0, new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false), [], new TaskLogCapture()),
            self::createStub(ProcessState::class),
        );
    }
}
