<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\SettingsRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Rename\NameTradeAside;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\OwedNameTrade;
use App\Library\Rename\OwedNameTradeRepository;
use App\Library\Rename\OwedRenameRun;
use App\Library\Rename\OwedRenameRunRepository;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\OwedSidecarMoves;
use App\Library\Rename\OwedTitleFolderMove;
use App\Library\Rename\OwedTitleFolderMoveRepository;
use App\MediaManager\UnfinishedManagerRenames;
use Override;

/**
 * Names each file that has no name of its own because a run was stopped in the middle of a rename and
 * Tabularr could not finish it yet: the hidden folder the file waits in, why, and what a person can do.
 *
 * Tabularr tries again by itself, and the row goes once the file has its name. A rename that was not
 * tried yet is no fault, because its first attempt comes seconds after the run ended.
 */
final class StoppedRenamesHealthCheck implements HealthCheck
{
    public const string KEY = 'library.stopped_renames';

    /** The title of a trade of names that waits. */
    private const string TRADE_TITLE = 'A file waits in a hidden folder for its file name';

    /** The title of a video whose subtitles and other files wait. */
    private const string SIDECAR_TITLE = 'Subtitles and other files do not have the file name of their video yet';

    /** The title of a stopped run whose renamed files the library still lists by their old file names. */
    private const string RUN_TITLE = 'The library still lists renamed files by their old file names';

    /** The title of a renamed title folder whose title the library still lists at the old folder. */
    private const string TITLE_FOLDER_TITLE = 'The library still lists a title by its old folder name';

    /** What to do while the library folder of a stopped run's files does not answer or is not there. */
    private const string WHAT_TO_DO_FOR_THE_LIBRARY = 'Connect the disk or the network share that holds the library folder. Tabularr tries again by itself, at most 15 minutes after the last attempt.';

    private const string WHAT_TO_DO = 'Connect the disk or the network share, close any program that holds the file open, and check that Tabularr can write to the folder. Tabularr tries again by itself, at most 15 minutes after the last attempt.';

    /** What to do while a title folder is at both its old and its new path. */
    private const string WHAT_TO_DO_FOR_BOTH_FOLDERS = 'If Sonarr or Radarr no longer moves the files of this title, run a library scan. Tabularr tries again by itself, at most 15 minutes after the last attempt.';

    /** What to say where only another attempt helps. */
    private const string TRIES_AGAIN = 'Tabularr tries again by itself, at most 15 minutes after the last attempt.';

    /** What to do while the media manager the `%s` names may still make the rename itself. */
    private const string WHAT_TO_DO_FOR_THE_MANAGER = 'Check that %s is running and that Tabularr can reach it. Tabularr tries again by itself, at most 15 minutes after the last attempt.';

    public function __construct(
        private readonly OwedNameTradeRepository   $trades,
        private readonly OwedSidecarMoveRepository $sidecarMoves,
        private readonly OwedRenameRunRepository   $renameRuns,
        private readonly OwedTitleFolderMoveRepository $titleFolderMoves,
        private readonly ResultHandler             $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        // Most of the time no rename waits, so one statement asks which kinds do, and only those are read.
        $waiting = $this->titleFolderMoves->rows->reasonsThatWait()->log($this->resultHandler, __METHOD__);
        $reasons = $waiting->isSuccess() ? $waiting->getValue() : [];
        $trades = (in_array(OwedWorkLedger::NAME_TRADE, $reasons, true) ? $this->trades->all() : self::noneWait())->log($this->resultHandler, __METHOD__);
        $sidecarMoves = (in_array(OwedWorkLedger::SIDECAR_MOVE, $reasons, true) ? $this->sidecarMoves->all() : self::noneWait())->log($this->resultHandler, __METHOD__);
        $renameRuns = (in_array(OwedWorkLedger::RENAME_RUN, $reasons, true) ? $this->renameRuns->all() : self::noneWait())->log($this->resultHandler, __METHOD__);
        $titleFolderMoves = (in_array(OwedWorkLedger::TITLE_FOLDER_MOVE, $reasons, true) ? $this->titleFolderMoves->all() : self::noneWait())->log($this->resultHandler, __METHOD__);
        if ($waiting->isFailure() || $trades->isFailure() || $sidecarMoves->isFailure() || $renameRuns->isFailure() || $titleFolderMoves->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check for files that a stopped task left without their file names', 'the renames in its database', 'any file waits for its file name')];
        }
        $issues = [
            ...array_map(self::trade(...), array_values(array_filter($trades->getValue(), static fn(OwedNameTrade $trade): bool => $trade->note->why !== ''))),
            ...array_map(self::sidecars(...), array_values(array_filter($sidecarMoves->getValue(), static fn(OwedSidecarMoves $owed): bool => $owed->note->why !== ''))),
            ...array_map(self::run(...), array_values(array_filter($renameRuns->getValue(), static fn(OwedRenameRun $run): bool => $run->note->why !== ''))),
            ...array_map(self::titleFolder(...), array_values(array_filter($titleFolderMoves->getValue(), static fn(OwedTitleFolderMove $move): bool => $move->note->why !== ''))),
        ];
        $more = count($issues) - SettingsRegistry::STOPPED_RENAME_HEALTH_LIMIT;
        if ($more < 1) {
            return $issues;
        }

        return [
            ...array_slice($issues, 0, SettingsRegistry::STOPPED_RENAME_HEALTH_LIMIT),
            new HealthIssue(self::KEY . '.more', HealthSeverity::Warning, 'More files wait for their file names', sprintf('Tabularr could not finish %s that stopped tasks left either.', CountFormatter::withNoun($more, 'more rename', 'more renames'))),
        ];
    }

    /** @return Result<array{}> */
    private static function noneWait(): Result
    {
        return Result::successWithArray([], 'None waits.', LogLevel::Debug);
    }

    private static function trade(OwedNameTrade $trade): HealthIssue
    {
        $waiting = array_values(array_filter($trade->asides, static fn(NameTradeAside $aside): bool => $aside->isVideo()));
        $aside = $waiting[0] ?? $trade->asides[0] ?? null;
        $names = array_map(static fn(NameTradeMember $member): string => basename($member->oldPath), $trade->members);
        $what = $aside === null
            ? 'A task was stopped while ' . self::listed($names) . ' traded file names, and the trade is not finished yet'
            : sprintf('A task was stopped in the middle of a rename, and %s waits in the hidden folder %s', basename($aside->home), PathNormalizer::forDisplay(dirname($aside->aside)));

        return self::issue('trade.' . $trade->id, self::TRADE_TITLE, $what, $trade->note->why);
    }

    private static function sidecars(OwedSidecarMoves $owed): HealthIssue
    {
        $count = count($owed->moves);
        // The media manager that has the rename of the video in its queue may not have made it yet.
        $manager = UnfinishedManagerRenames::managerIn($owed->note->why);

        return self::issue('sidecars.' . $owed->id, self::SIDECAR_TITLE, sprintf(
            $manager === null
                ? 'A task was stopped after it renamed %s to %s, and %s beside it in %s still %s the old file name'
                : 'A task was stopped while it waited for ' . $manager . ' to rename %s to %s, and %s beside it in %s still %s the old file name',
            basename($owed->videoPath),
            basename($owed->newVideoPath),
            CountFormatter::withNoun($count, 'file', 'files'),
            PathNormalizer::forDisplay(dirname($owed->videoPath)),
            $count === 1 ? 'has' : 'have',
        ), $owed->note->why);
    }

    private static function run(OwedRenameRun $run): HealthIssue
    {
        return new HealthIssue(
            self::KEY . '.run.' . $run->id,
            HealthSeverity::Warning,
            self::RUN_TITLE,
            'A task was stopped after it renamed files, and the library still lists them by their old file names, because ' . rtrim($run->note->why, '.') . '. ' . self::WHAT_TO_DO_FOR_THE_LIBRARY,
        );
    }

    private static function titleFolder(OwedTitleFolderMove $move): HealthIssue
    {
        return new HealthIssue(
            self::KEY . '.title-folder.' . $move->id,
            HealthSeverity::Warning,
            self::TITLE_FOLDER_TITLE,
            sprintf('A task was stopped while the title folder %s was renamed to %s, and the library still lists it by its old folder name, because %s. ', basename($move->oldPath), basename($move->newPath), rtrim($move->note->why, '.')) . match ($move->note->why) {
                OwedTitleFolderMove::WHY_DATABASE   => self::TRIES_AGAIN,
                OwedTitleFolderMove::WHY_BOTH_THERE => self::WHAT_TO_DO_FOR_BOTH_FOLDERS,
                default                             => self::WHAT_TO_DO_FOR_THE_LIBRARY,
            },
        );
    }

    /**
     * The file names of a trade, two of them by name and the rest counted, as "A.mkv, B.mkv, and 3 more files".
     *
     * @param list<string> $names
     */
    private static function listed(array $names): string
    {
        $more = count($names) - 2;

        return $more < 1 ? implode(' and ', $names) : $names[0] . ', ' . $names[1] . ', and ' . CountFormatter::withNoun($more, 'more file', 'more files');
    }

    private static function issue(string $key, string $title, string $what, string $why): HealthIssue
    {
        $manager = UnfinishedManagerRenames::managerIn($why);
        $whatToDo = $manager === null ? self::WHAT_TO_DO : sprintf(self::WHAT_TO_DO_FOR_THE_MANAGER, $manager);

        return new HealthIssue(self::KEY . '.' . $key, HealthSeverity::Warning, $title, $what . ', because ' . rtrim($why, '.') . '. ' . $whatToDo);
    }
}
