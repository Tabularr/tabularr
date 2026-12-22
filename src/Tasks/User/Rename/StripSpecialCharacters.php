<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNameMode;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\ShortenedNameReport;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Manage\MovedAlong;

#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : 'd40f1014',
    label        : 'Replace Special Characters in Filenames',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    renamesOnly  : true,
    description  : 'Symbols in filenames are replaced, and invisible characters are removed.',
    changeVerb   : 'renamed',
    icon         : 'fa-spell-check',
    category     : 'rename',
    defaults     : [
        SpecialCharacterOptions::REPLACEMENT => StringUtils::DEFAULT_REPLACEMENT_CHARACTER,
        SpecialCharacterOptions::ACCENTS     => SpecialCharacterOptions::DEFAULT_ACCENTS,
        SpecialCharacterOptions::EXTRA       => SpecialCharacterOptions::DEFAULT_EXTRA,
        LongNamesTaskOption::KEY => LongNamesTaskOption::APP_SETTING,
    ],
    optionsSchema: [
        [
            'key'         => SpecialCharacterOptions::REPLACEMENT,
            'type'        => 'text',
            'label'       => SpecialCharacterOptions::REPLACEMENT_LABEL,
            'description' => 'Each symbol such as ★ or ♪ becomes this. Blank deletes symbols, and a value no file name can hold becomes an underscore.',
        ],
        [
            'key'         => SpecialCharacterOptions::ACCENTS,
            'type'        => 'checkbox',
            'label'       => SpecialCharacterOptions::ACCENTS_LABEL,
            'description' => SpecialCharacterOptions::ACCENTS_DESCRIPTION,
            'folded'      => true,
        ],
        [
            'key'         => SpecialCharacterOptions::EXTRA,
            'type'        => 'tag-input',
            'label'       => SpecialCharacterOptions::EXTRA_LABEL,
            'description' => 'These characters are replaced too, on top of the built-in set. A path separator is ignored.',
        ],
        LongNamesTaskOption::FIELD,
    ],
    mutatesFiles : true,
    offersUndo   : true,
    hiddenSharedOptions: ['update_version_tag'],
    leavesDiscTreesWhole: true,
    searchTerms: ['illegal characters', 'accents'],
)]
class StripSpecialCharacters extends AbstractBatchProcessor implements CarriesSidecarsInterface, RecordsMovesForUndoInterface
{
    #[SkipReason(when: 'The name holds no character the options replace or remove.')]
    private const string NOTHING_TO_REPLACE = 'The name has no character to replace';

    #[SkipReason(when: 'The new name is longer than the folder allows, and *Long Name Handling* is set to refuse it or its title cannot be cut short enough. The limit follows the reason.', blocked: true)]
    private const string TOO_LONG = 'The new name is too long';

    #[SkipReason(when: 'The new name is longer than the folder allows, and once shortened it is the name the file already has.')]
    private const string ALREADY_SHORTENED = 'The file already has the shortened new name';

    private readonly BatchLogPresenter $presenter;

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly SidecarFiles      $sidecarFiles,
        private readonly SpecialCharacterOptions $characters,
        BatchLogPresenter $presenter,
        private readonly FileTransfer $fileTransfer,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly RenamedNameFitter $renamedNameFitter,
        private readonly KeptFileRecords $fileRecords,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->presenter = $presenter;
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $replaced = '';
        // The file's name alone is cleaned. A folder keeps its name, so the new path never
        // names a folder that does not exist.
        $path = $taskRunFile->getRealPath();
        $name = basename($path);
        $clean = $this->characters->cleaner();
        $newName = $clean($name, $replaced);
        $override = LongNamesTaskOption::override($this->taskRunOptions);
        // A sidecar is no file of its own in this run, so the video's item cleans the ending
        // each sidecar has after the video's name, such as `.en.srt`, whatever its own name needs.
        $ownEnding = static fn(string $ending): string => $clean($ending);
        if ($newName === $name || trim($newName) === '') {
            return $this->sidecarEndingsOutcome($taskRunFile, $override, $ownEnding)
                ?? ItemResult::unchanged(TaskSkip::of(self::NOTHING_TO_REPLACE));
        }
        $new_file = substr($path, 0, strlen($path) - strlen($name)) . $newName;

        $requestedName = basename($new_file);
        $fitted = $this->renamedNameFitter->fit($taskRunFile->getRealPath(), $new_file, true, $override)->log($this->resultHandler, __METHOD__);
        if ($fitted->isFailure()) {
            return ItemResult::skipped(TaskSkip::of(self::TOO_LONG)->withDetail(FileReportDetail::text($fitted->getMessage())), 'Skipped: ' . $fitted->getMessage());
        }
        $new_file = $fitted->getValue();
        if ($new_file === $taskRunFile->getRealPath()) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_SHORTENED));
        }

        $this->presenter->setShowItemPath(false);

        $this->logger->info('Old Name: ' . LogText::path($taskRunFile->getRealPath()));
        $this->logger->info('New Name: ' . LogText::path($new_file));
        $this->logger->verbose(NameMark::fromStars('Special *Characters*: ') . $replaced);

        if ($this->runOptions->isDryRun()) {
            $sidecars = $this->sidecarFiles->wouldRenameWith($taskRunFile->getRealPath(), $new_file, $override, ownEnding: $ownEnding)->log($this->resultHandler, __METHOD__);

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(RenameReport::withSidecars(
                        ShortenedNameReport::withShortened($this->strippedReport($replaced, $new_file, true), $requestedName, basename($new_file), $override),
                        $sidecars->isSuccess() ? $sidecars->getValue() : [],
                    ))
                    ->build(),
                'Dry run.',
                LogLevel::Verbose,
            );
        }

        // The rename happens from here, so the file is claimed now rather than during the
        // check above.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // The directory is not created here. Renaming from Radarr and Sonarr preserves
        // the ability to re-add the new folder name.

        // Written down before the video moves, so a run stopped in between leaves the sidecars
        // for the next run to move rather than at a name no video has.
        $owed = $this->sidecarFiles->writeDown($taskRunFile->getRealPath(), $new_file, $override, ownEnding: $ownEnding)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return Result::fileSystemFailure('Could not rename the file')->withCause($owed);
        }
        // The moves for Undo, the sidecars' with them, and what the media manager records for the file,
        // so it has it again under the new name.
        $noted = $this->writeMovesForUndo([$taskRunFile->getRealPath() => $new_file], $this->sidecarFiles->movesWrittenDown($owed->getValue()))->log($this->resultHandler, __METHOD__);
        $kept = $noted->isFailure() ? $noted : $this->fileRecords->keep([$taskRunFile->getRealPath() => $new_file], RenamedFilePlace::Named)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            $this->sidecarFiles->settle($owed->getValue());

            return Result::fileSystemFailure('Could not rename the file')->withCause($kept);
        }
        try {
            $renamed = $this->fileTransfer->rename($taskRunFile->getRealPath(), $new_file)
                ->log($this->resultHandler, __METHOD__);
            if ($renamed->isFailure()) {
                $this->sidecarFiles->settle($owed->getValue());

                return Result::fileSystemFailure('Could not rename the file')->withCause($renamed);
            }

            $sidecars = $this->sidecarFiles->renameWith($taskRunFile->getRealPath(), $new_file, $override, ownEnding: $ownEnding)->log($this->resultHandler, __METHOD__);
            $this->sidecarFiles->followed($owed->getValue());
            $moved = $sidecars->isSuccess() ? $sidecars->getValue() : [];

            $this->logger->verbose('The file is renamed.');
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markChanged()
                    ->markNeedsUpdate()
                    ->withOutputs([
                        new OutputFile($new_file, OutputKind::Move),
                        ...OutputFile::movedSidecars($moved),
                    ])
                    ->report(RenameReport::withSidecars(
                        ShortenedNameReport::withShortened($this->strippedReport($replaced, $new_file, false), $requestedName, basename($new_file), $override),
                        $moved,
                    ))
                    ->build(),
            );
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->sidecarFiles->release($owed->getValue());
        }
    }

    /**
     * The outcome of a video whose own name needs no change but some of whose sidecars have an
     * ending to clean, or null when none has. The sidecars are renamed in place beside the
     * video, which keeps its name, and a dry run names them and renames nothing.
     *
     * @param \Closure(string): string $ownEnding
     * @return Result<ProcessOutcome>|null
     */
    private function sidecarEndingsOutcome(TaskRunFile $taskRunFile, ?LongNameMode $override, \Closure $ownEnding): ?Result
    {
        $path = $taskRunFile->getRealPath();
        if (!SidecarFiles::isVideo(basename($path))) {
            return null;
        }
        $planned = $this->sidecarFiles->wouldRenameWith($path, $path, $override, ownEnding: $ownEnding)->log($this->resultHandler, __METHOD__);
        $moves = $planned->isSuccess() ? $planned->getValue() : [];
        if ($moves === []) {
            return null;
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(RenameReport::withSidecars(self::sidecarEndingsReport(count($moves), true), $moves))
                    ->build(),
                'Dry run.',
                LogLevel::Verbose,
            );
        }

        $claim = $this->claimFileForMutation($taskRunFile, MovedAlong::ofSidecars($moves));
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $renamed = $this->sidecarFiles->renameWith($path, $path, $override, ownEnding: $ownEnding)->log($this->resultHandler, __METHOD__);
        $moved = $renamed->isSuccess() ? $renamed->getValue() : [];
        if ($moved === []) {
            return null;
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->withOutputs(OutputFile::movedSidecars($moved))
                ->report(RenameReport::withSidecars(self::sidecarEndingsReport(count($moved), false), $moved))
                ->build(),
        );
    }

    /** "Replaced special characters in the name of 1 sidecar", or what a dry run would do. */
    private static function sidecarEndingsReport(int $count, bool $dryRun): FileReport
    {
        return FileReport::summary(sprintf(
            '%s special characters in the %s of %s',
            $dryRun ? 'Would replace' : 'Replaced',
            CountFormatter::noun($count, 'name', 'names'),
            CountFormatter::withNoun($count, 'sidecar', 'sidecars'),
        ));
    }

    /**
     * The characters replaced, for the task monitor: one tag per distinct character with its
     * code point on hover.
     *
     * `$replaced` lists only the characters StringUtils maps one by one. A name changed by
     * its other steps alone, such as control characters or repeated spaces, has no tags.
     */
    private function strippedReport(string $replaced, string $newPath, bool $dryRun): FileReport
    {
        $invalidUtf8 = str_starts_with($replaced, StringUtils::INVALID_UTF8_MARKER);
        $characters = preg_split('//u', substr($replaced, $invalidUtf8 ? strlen(StringUtils::INVALID_UTF8_MARKER) : 0), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = count($characters);

        $replacedVerb = $dryRun ? 'Would replace' : 'Replaced';
        $invalidLine = ($dryRun ? 'Would remove' : 'Removed') . ' invalid UTF-8 bytes';
        $report = FileReport::summary(match (true) {
            $count > 0   => sprintf('%s %s', $replacedVerb, CountFormatter::withNoun($count, 'special character', 'special characters')),
            $invalidUtf8 => $invalidLine,
            default      => ($dryRun ? 'Would normalize' : 'Normalized') . ' the characters and spacing',
        });
        if ($count === 0) {
            return RenameReport::withNewName($report, $dryRun, basename($newPath));
        }

        $tags = [];
        foreach (array_unique($characters) as $character) {
            $codePoint = sprintf('U+%04X', mb_ord($character));
            // A space-like character would be an empty tag, so its code point stands in.
            $tags[] = [
                'text'  => preg_match('/^\p{Z}$/u', $character) === 1 ? $codePoint : $character,
                'title' => $codePoint,
            ];
        }
        $report = $report->withDetail(FileReportDetail::tags($replacedVerb, $tags, FileReportTagTone::Changed));
        if ($invalidUtf8) {
            $report = $report->withDetail(FileReportDetail::text($invalidLine . '.'));
        }

        return RenameReport::withNewName($report, $dryRun, basename($newPath));
    }
}
