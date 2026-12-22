<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNameChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Names the language of a subtitle file whose name carries none, from the language its text
 * reads as.
 *
 * The text is read by {@see LanguageTagChecker}, the reader Check Actual Subtitle Language uses,
 * and only a reliable reading renames the file. A reading Tabularr is not sure of leaves the file
 * as it is and lists it with the reason, so a person chooses the language in Edit Subtitles. The
 * new name is built by {@see SubtitleFileNamer}, the rule Edit Subtitles and Upload Subtitles name
 * files by, so `Show - S01E04.forced.srt` that reads as English becomes `Show - S01E04.en.forced.srt`.
 *
 * The rename happens where the file stands, so the run stages nothing: there is no second copy
 * for a person to accept, and a language Tabularr is not sure of is never written.
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key                 : 'f9075c79',
    label               : 'Set Languages of Undetermined Subtitle Files',
    writesFiles         : true,
    schedulable         : Schedulable::Yes,
    triggerable         : Triggerable::Yes,
    renamesOnly         : true,
    description         : 'A subtitle file whose name names no language is renamed with the language its text reads as.',
    changeVerb          : 'renamed',
    icon                : 'fa-file-signature',
    category            : 'subtitles',
    defaults            : [
        'include_extensions' => self::DEFAULT_INCLUDE_EXTS,
        'languages'          => self::DEFAULT_LANGUAGES,
    ],
    optionsSchema       : [
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Languages to Set',
            'description' => 'A subtitle file is renamed only when its text reads as one of these languages. Leave it blank to set whichever language the text reads as.',
        ],
    ],
    mutatesFiles        : true,
    offersUndo          : true,
    leavesDiscTreesWhole: true,
    hiddenSharedOptions : ['update_version_tag'],
    searchTerms: ['detect language'],
)]
class SetLanguagesOfUndeterminedSubtitleFiles extends AbstractBatchProcessor implements RunStartProcessorInterface, RunCompletionProcessorInterface, RecordsMovesForUndoInterface
{
    use StartsRunFromTitles;

    /** @var list<string> The text subtitle formats the language reader takes. A picture format such as sup has no text. */
    public const array DEFAULT_INCLUDE_EXTS = ['srt', 'ass', 'ssa', 'vtt'];

    /** @var list<string> Blank, so the run writes whichever language the text reads as. */
    public const array DEFAULT_LANGUAGES = [];

    private const string CATEGORY = self::class;

    #[SkipReason(when: 'The name of the subtitle file already carries a language, such as en in Show.en.srt, so the run leaves it.')]
    private const string NAMES_A_LANGUAGE = 'The file name already names a language';

    #[SkipReason(when: 'The text is too short, holds two languages, reads alike in two close languages, or holds too few words of a language Tabularr knows, so the run writes no language and lists the file. The reason follows, and Edit Subtitles sets the language by hand.', blocked: true)]
    private const string NOT_SURE = 'Tabularr is not sure which language the text is in, because {reason}';

    #[SkipReason(when: 'The text reads as a language that *Languages to Set* leaves out.')]
    private const string NOT_CHOSEN = 'The text reads as {language}, which is not in *Languages to Set*';

    #[SkipReason(when: 'The text reads as one language, and another file in the folder already has the name the subtitle file would take. *Edit Subtitles* can keep both files or replace the other one.', blocked: true)]
    private const string NAME_TAKEN = 'A file named {name} exists';

    /**
     * The renames of the run in hand, which {@see afterRun()} tells the connections about. The
     * list starts empty at each run, because this processor is a singleton and a run must never
     * announce an earlier run's renames.
     *
     * @var list<array{kind: string, oldPath: string, newPath: string}>
     */
    private array $renamed = [];

    public function __construct(
        Config                                    $config,
        LoggerInterface                           $logger,
        ResultHandler                             $resultHandler,
        private readonly CueListLoader            $cueListLoader,
        private readonly LanguageTagChecker       $languageTagChecker,
        private readonly SubtitleNameParser       $nameParser,
        private readonly SubtitleFileNamer        $fileNamer,
        private readonly FileTransfer             $fileTransfer,
        private readonly LongNamePolicy           $longNamePolicy,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly LanguageUtils            $languageUtils,
        private readonly LanguageMatcher          $languageMatcher,
        private readonly TaskRunOptions           $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->renamed = [];
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $name = basename($realPath);
        if ($this->nameParser->parse($name)->languageCode !== '') {
            return ItemResult::skipped(TaskSkip::of(self::NAMES_A_LANGUAGE), 'Its name already names a language.', LogLevel::Verbose);
        }

        $cues = $this->cueListLoader->fromPath($realPath)->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            return Result::parsingFailure("Could not read the subtitle file\n" . LogText::name($name))->withCause($cues);
        }
        $check = $this->languageTagChecker->check(LanguageTagChecker::cueText($cues->getValue()), LanguageTagChecker::UNDETERMINED_TAG);
        $detection = $check->detection;
        if ($check->verdict !== LanguageTagVerdict::Untagged || $detection === null || $detection->language === null) {
            return $this->notSure($detection);
        }

        $code = strtolower($detection->language);
        $languageName = $this->languageName($code);
        $chosen = $this->taskRunOptions->getList('languages', self::DEFAULT_LANGUAGES);
        if ($chosen !== [] && !$this->languageMatcher->matches($code, $chosen)) {
            return ItemResult::skipped(TaskSkip::of(self::NOT_CHOSEN, language: $languageName), 'The language is not one the run sets.', LogLevel::Verbose);
        }

        $newName = $this->fileNamer->rename($name, '', new SubtitleNameChange(language: $code, fileName: SubtitleFileNameChoice::Keep));
        $newPath = dirname($realPath) . '/' . $newName;
        if ($this->holdsAnotherFile($realPath, $newPath)) {
            return ItemResult::skipped(TaskSkip::of(self::NAME_TAKEN, name: $newName), 'The new name is taken.', LogLevel::Info);
        }

        // A subtitle pairs with its video by name, so a name past the Long Name Handling limit is
        // refused rather than cut, and the batch processor skips the file with the refusal it
        // finds in the cause.
        $fits = $this->longNamePolicy->fit($newPath, pairedSidecar: true)->log($this->resultHandler, __METHOD__);
        if ($fits->isFailure()) {
            return Result::fileSystemFailure('Could not rename the subtitle')->withCause($fits);
        }

        $readsAs = 'The text reads as ' . $languageName . '.';
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()
                    ->report(FileReport::summary('Would rename to ' . $newName)->withDetail(FileReportDetail::text($readsAs)))
                    ->build(),
                'Dry run: would rename to ' . LogText::name($newName),
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        // The new name sits in the file's own folder, so this is a rename, and a cross-device
        // answer is a defect to report rather than a copy to fall back on.
        $noted = $this->writeMovesForUndo([$realPath => $newPath])->log($this->resultHandler, __METHOD__);
        $renamed = $noted->isFailure() ? $noted : $this->fileTransfer->rename($realPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($renamed->isFailure()) {
            return Result::fileSystemFailure('Could not rename the subtitle')->withCause($renamed)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $this->logger->info('Renamed ' . LogText::path($realPath) . ' to ' . LogText::name($newName) . ', because its text reads as ' . LogText::name($languageName) . '.', LogCategory::forClass(self::CATEGORY));
        $this->renamed[] = ['kind' => 'file', 'oldPath' => $realPath, 'newPath' => $newPath];

        // A file the library records moves its row. One it does not record is registered under
        // the new name, as Rename Subtitle Files registers it.
        $kind = $taskRunFile->getMediaFileId() !== null ? OutputKind::Move : OutputKind::AddIndependent;

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->withOutput(new OutputFile($newPath, $kind))
                ->report(FileReport::summary('Renamed to ' . $newName)->withDetail(FileReportDetail::text($readsAs)))
                ->build(),
        );
    }

    /**
     * Tells the media managers and the media servers about the renames once the run's rows are
     * written: a media server that takes Tabularr's changes gets its folder times set and a
     * library scan of each title folder, never a metadata refresh.
     */
    #[\Override]
    public function afterRun(): void
    {
        $renamed = $this->renamed;
        $this->renamed = [];
        if ($renamed === [] || $this->runOptions->isDryRun()) {
            return;
        }

        $this->broadcaster->afterMoveOrRename(
            $renamed,
            $this->runOptions->isAskConnectionsToRescan(),
            array_column($renamed, 'newPath'),
        );
    }

    /**
     * A run a person starts on Automatic reads its files from the library database, as the other
     * subtitle tasks do, rather than walk the disk before it starts.
     */
    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::DATABASE;
    }

    /**
     * The skip of a file whose language Tabularr is not sure of, with the language it reads most
     * like when it reads like one, and where a person sets it.
     *
     * @return Result<\App\Tasks\Batch\Results\ProcessOutcome>
     */
    private function notSure(?LanguageDetection $detection): Result
    {
        $reason = $detection === null ? 'there is no text to read' : $detection->evidence->whyUnsure();
        $skip = TaskSkip::of(self::NOT_SURE, reason: $reason);
        $likely = $detection?->nameableLanguage();
        if ($likely !== null) {
            $skip = $skip->withDetail(FileReportDetail::text('It reads most like ' . $this->languageName(strtolower($likely)) . '.'));
        }
        $skip = $skip->withDetail(FileReportDetail::text(NameMark::fromStars('To choose its language, select the file and open *Edit Subtitles*.')));

        return ItemResult::skipped($skip, 'The language of the text is not sure.', LogLevel::Info);
    }

    /** Whether the new name is taken by a file other than the one being renamed, in any letter case. */
    private function holdsAnotherFile(string $realPath, string $newPath): bool
    {
        return (file_exists(WindowsLongPath::forPhp($newPath)) || is_link(WindowsLongPath::forPhp($newPath)))
            && !$this->fileTransfer->sameFileUnderAnotherCase($realPath, $newPath);
    }

    /** The name of a two-letter language, such as English for en, or the code when Tabularr knows no name. */
    private function languageName(string $code): string
    {
        return $this->languageUtils->getNameFromIso2($code) ?? $code;
    }
}
