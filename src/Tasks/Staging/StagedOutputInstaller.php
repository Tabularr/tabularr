<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileExtension;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Cleanup\TrashFailure;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Splitting\SplitSubtitleCutter;
use App\MediaProcessing\Splitting\SplitSubtitleFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;

/**
 * Moves verified outputs from their temp paths into the library and archives the original,
 * and returns the outcome that declares them.
 *
 * A live run that installs its output calls it at once and Accept calls it later, so a held
 * output installs exactly as an unheld one would. Parts are safe to repeat: a part whose
 * temp is gone and whose final path exists, or an original already at its archive, was
 * placed by an earlier attempt and counts as done. The original moves only once every part
 * is in place, so a failed install never leaves the library without the episodes it held.
 * An output that replaces the original goes back to its temp path when one of its moves fails.
 *
 * A replacement or in-place rewrite installs through {@see FileInstaller}, which archives
 * the original and records the transition. The outcome declares no output for it. The subtitle
 * files a replacement embedded go to the trash after it, except one that changed since. A part
 * installs under its name fitted through {@see LongNamePolicy}, and the outcome declares
 * that fitted path.
 *
 * A join puts the joined file beside part 1, sends the later parts and every part's subtitles to
 * the trash, gives the files named after part 1 the joined name, and sends part 1 to the trash
 * last, in the order docs/FILE_RESTORE.md "A join stopped while it installs" gives, so its row
 * can finish or put back a run stopped at any move. A part that changed since the join refuses
 * it, and so does a trash that cannot take every part. A trash on another disk gets its copies
 * before the joined file is in. A failure before part 1 has gone puts every move back through
 * {@see JoinedInstallUndo}.
 *
 * A split sends the subtitle files beside its original to the trash with it. A subtitle file
 * beside the original that the split did not cut refuses the install, because no part would get
 * it, and the subtitle files stay beside an original that the trash could not take.
 */
class StagedOutputInstaller
{
    public function __construct(
        private readonly FileTransfer           $fileTransfer,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly FileInstaller          $fileInstaller,
        private readonly LongNamePolicy         $longNamePolicy,
        private readonly JoinedInstallUndo      $joinUndo,
        private readonly UniquePathBuilder      $uniquePathBuilder = new UniquePathBuilder(),
    ) {}

    /**
     * @param list<StagedFile> $files
     * @param TaskRunFile $original The file the outputs were made from, which a replacement
     *                            is installed over.
     * @return Result<ProcessOutcome>
     */
    public function install(array $files, TaskRunFile $original): Result
    {
        $builder = (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markNeedsUpdate();
        // Run history writes the event a Restore follows from the original to the file that
        // replaced it. A split's original has no one file in its place.
        if (!array_any($files, static fn(StagedFile $file): bool => $file->role->replaces())) {
            $builder->disableRunHistory();
        }

        // Every part's name is fitted and checked before any part moves. Accept can come days
        // after the cut, and a file that took an episode's name since then would otherwise stop
        // the install after the parts before it were already in the library.
        $fitted = $this->fitPartNames($files);
        if ($fitted->isFailure()) {
            return Result::fileSystemFailure(
                'The output was not installed, and the original stays where it is. ' . ReaderMessage::of($fitted),
            )->withCause($fitted)->withCategory(LogCategory::forClass(self::class));
        }
        $files = $fitted->getValue();
        $this->forgetFormerNames($files);
        [$files, $kept] = self::withoutChangedSubtitles($files);
        $changed = self::changedSource($files);
        if ($changed !== null) {
            $made = array_any($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Joined)
                ? 'the parts were joined'
                : 'the file was split';
            $there = is_file(WindowsLongPath::forPhp($changed));
            $what = $there ? ' changed after ' . $made . '.' : ' is no longer there.';
            return Result::logicFailure(
                'The output was not installed, and the original stays where it is. ' . basename($changed) . $what . ' Reject the output and run the task again.',
            )->withFailureReason($there ? StagedInstallRefusal::FileChanged : StagedInstallRefusal::FileGone)->withCategory(LogCategory::forClass(self::class));
        }
        $uncut = self::uncutSubtitles($files);
        if ($uncut !== []) {
            return Result::logicFailure(sprintf(
                'The output was not installed, and the original stays where it is. %s of the original %s not cut with it, so no part would get %s. Reject the output and run the task again.',
                CountFormatter::noun(count($uncut), 'The subtitle file ', 'The subtitle files ') . ListWords::joined($uncut),
                count($uncut) === 1 ? 'was' : 'were',
                count($uncut) === 1 ? 'it' : 'them',
            ))->withFailureReason(StagedInstallRefusal::SubtitlesNotCut)->withCategory(LogCategory::forClass(self::class));
        }
        $taken = $this->takenPartNames($files);
        if ($taken !== []) {
            return Result::fileSystemFailure(
                'The output was not installed, and the original stays where it is. A file already has the name of '
                . implode(', ', $taken) . '.',
            )->withFailureReason(StagedInstallRefusal::NameTaken)->withCategory(LogCategory::forClass(self::class));
        }

        if (array_any($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Beside)) {
            return $this->installBeside($files, $original, $builder);
        }

        $ahead = $this->copyJoinedPartsAhead($files);
        if ($ahead->isFailure()) {
            return $ahead;
        }
        [$files, $copies] = $ahead->getValue();
        if (array_any($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Joined)) {
            return $this->installJoin($files, $copies, $original, $builder);
        }

        $failures = [];
        $trashRefused = false;
        $archives = array_values(array_filter($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Archive));
        $archived = array_map(static fn(StagedFile $file): string => $file->tempPath, $archives);
        foreach ($files as $file) {
            if (!$file->role->holdsTemp()) {
                continue;
            }
            if ($file->role === StagedFileRole::Replacement) {
                $replaced = $this->installReplacement($file, $original, $archived)->log($this->resultHandler, __METHOD__);
                if ($replaced->isFailure()) {
                    $failures[] = ReaderMessage::of($replaced);
                }
                continue;
            }

            if ($file->role === StagedFileRole::InPlace) {
                $installed = $this->fileInstaller->installInPlaceEdit($original, $file->tempPath)
                    ->log($this->resultHandler, __METHOD__);
                if ($installed->isFailure()) {
                    $failures[] = basename($file->finalPath) . ': ' . ReaderMessage::of($installed);
                    $trashRefused = $trashRefused || $installed->getFailureReason() === TrashFailure::CopyRefused;
                }
                continue;
            }

            $placed = $this->placePart($file)->log($this->resultHandler, __METHOD__);
            if ($placed->isFailure()) {
                $failures[] = ReaderMessage::of($placed);
                continue;
            }
            $builder->withOutput(new OutputFile($file->finalPath, $file->kind ?? OutputKind::AddIndependent, fromPath: $file->fromPath));
        }

        if ($failures !== []) {
            // Nothing was moved when the trash refused the original, so the trash's refusal is the reason.
            return Result::fileSystemFailure(
                'The output was not installed, and the original stays where it is. ' . implode(' ', $failures),
            )->withFailureReason($trashRefused ? StagedInstallRefusal::TrashRefused : StagedInstallRefusal::NotMoved)->withCategory(LogCategory::forClass(self::class));
        }

        $this->archiveAll($archives, $copies, $builder, $kept);
        $this->removeEmptyOwnFolders($archives);

        return Result::successWithObject($builder->build());
    }

    /**
     * Installs the files staged beside the original under names of their own, such as a cover
     * script beside its subtitle, each over the file at its name, which goes to the trash, and then
     * sends the original to its trash path when the row archives it. A name whose file changed
     * since the output was staged, that a file took since, or whose file is gone since refuses the
     * whole install before anything moves, and the refusal says which of the three happened.
     *
     * A new version of the original staged with them, as Convert Image-Based Subtitles to SRT Files
     * stages the video without the tracks its SRT files were read from, takes the original's place
     * last, with the original in the trash, once every file beside it is in place, so an install that
     * stops or fails between the two leaves the original whole beside the files it placed. The next
     * Accept passes over a file an earlier attempt placed, which is one whose temp is gone and whose
     * name holds another file than the one there at staging, and puts the new version in place.
     *
     * @param list<StagedFile> $files
     * @return Result<ProcessOutcome>
     */
    private function installBeside(array $files, TaskRunFile $original, ProcessOutcomeBuilder $builder): Result
    {
        foreach ($files as $file) {
            $changed = $file->role === StagedFileRole::Beside && !self::placedBeside($file) ? self::nameChange($file) : null;
            if ($changed !== null) {
                return Result::logicFailure(
                    'The output was not installed, and the original stays where it is. ' . $changed[0] . ' Reject the output and run the task again.',
                )->withFailureReason($changed[1])->withCategory(LogCategory::forClass(self::class));
            }
        }
        foreach ($files as $file) {
            if ($file->role !== StagedFileRole::Beside) {
                continue;
            }
            if (!self::placedBeside($file)) {
                // A file that cannot be placed stays at its temp, where the next Accept finds it.
                $installed = $this->fileInstaller->installBeside($original, $file->tempPath, $file->finalPath, keepOutput: true)->log($this->resultHandler, __METHOD__);
                if ($installed->isFailure()) {
                    return Result::fileSystemFailure('The output was not installed, and the original stays where it is. ' . ReaderMessage::of($installed))
                        ->withCause($installed)->withFailureReason(StagedInstallRefusal::NotMoved)->withCategory(LogCategory::forClass(self::class));
                }
            }
            $builder->withOutput(new OutputFile($file->finalPath, $file->kind ?? OutputKind::AddIndependent));
        }
        foreach ($files as $file) {
            if ($file->role !== StagedFileRole::Replacement) {
                continue;
            }
            $installed = $this->installReplacement($file, $original)->log($this->resultHandler, __METHOD__);
            if ($installed->isFailure()) {
                return Result::fileSystemFailure('The files beside the original are in place, and the original stays where it is. ' . ReaderMessage::of($installed))
                    ->withCause($installed)->withFailureReason(StagedInstallRefusal::NotMoved)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        foreach ($files as $file) {
            if ($file->role !== StagedFileRole::Archive || !PathNormalizer::equalsOnDisk($file->tempPath, $original->getRealPath())) {
                continue;
            }
            $trashed = $this->fileInstaller->trashOriginal($original, $file->finalPath)->log($this->resultHandler, __METHOD__);
            if ($trashed->isFailure()) {
                // The new file is in place either way, and the original stays where it is.
                $builder->report(FileReport::summary('Installed')->withDetail(FileReportDetail::text('Not moved to the trash: ' . basename($file->tempPath))));
                continue;
            }
            $builder->withOutput(new OutputFile($trashed->getValue(), OutputKind::Trash));
        }

        return Result::successWithObject($builder->build());
    }

    /**
     * Whether an earlier attempt placed a beside entry, which leaves its temp gone and its name
     * holding another file than the one there at staging, or a file where the name was free. A temp
     * that is gone while the name still holds the file it held at staging was never placed.
     */
    private static function placedBeside(StagedFile $file): bool
    {
        if (file_exists(WindowsLongPath::forPhp($file->tempPath))) {
            return false;
        }
        $now = FileStamp::of($file->finalPath);
        $recorded = $file->sourceStamp();

        return $now !== null && ($recorded === null || !$recorded->matches($now));
    }

    /**
     * What happened at a beside entry's name since the output was staged, as a sentence with its
     * kind, or null when the file there is the one that was there then, or the name is still free:
     * a file took a name that was free, the file that was there is gone, or the file there is
     * another one.
     *
     * @return array{string, StagedInstallRefusal}|null
     */
    private static function nameChange(StagedFile $file): ?array
    {
        $recorded = $file->sourceStamp();
        $now = FileStamp::of($file->finalPath);
        $name = LogText::name(basename($file->finalPath));

        return match (true) {
            $recorded === null => $now === null ? null : ['A file took the name ' . $name . ' after the output was staged.', StagedInstallRefusal::NameTaken],
            $now === null => [$name . ' is no longer there.', StagedInstallRefusal::FileGone],
            $recorded->matches($now) => null,
            default => [$name . ' changed after the output was staged.', StagedInstallRefusal::FileChanged],
        };
    }

    /**
     * Installs a join in the order docs/FILE_RESTORE.md "A join stopped while it installs" gives,
     * so a run stopped at any move leaves a folder its row can finish or put back: the joined
     * subtitles and the joined file take their names beside part 1, the later parts and every
     * part's subtitles go to the trash, the files named after part 1 take the joined name, and
     * part 1 goes to the trash last, when {@see FileInstaller::finishJoined()} records the joined
     * file as its new version. Every move passes over what an earlier attempt already did.
     *
     * A failure before part 1 has gone puts back every move this attempt or an earlier one made,
     * through {@see JoinedInstallUndo}, so the original stays where it is and the output waits.
     *
     * @param list<StagedFile> $files
     * @param list<string> $copies The copies already in a trash on another disk.
     * @return Result<ProcessOutcome>
     */
    private function installJoin(array $files, array $copies, TaskRunFile $original, ProcessOutcomeBuilder $builder): Result
    {
        $joined = array_find($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Joined);
        $partOne = array_find($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::ReplacedPart);
        $partOneStamp = $partOne?->sourceStamp();
        if ($joined === null || $partOne === null || $partOneStamp === null) {
            $this->removeCopies($copies);
            return Result::logicFailure(NameMark::fromStars('The output was not installed, and the original stays where it is. The *Staged Files* row does not say where the first part goes. Reject the output and run the task again.'))
                ->withFailureReason(StagedInstallRefusal::RowIncomplete)->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        foreach ($files as $file) {
            if ($file->role !== StagedFileRole::JoinedSidecar) {
                continue;
            }
            $placed = $this->placePart($file)->log($this->resultHandler, __METHOD__);
            if ($placed->isFailure()) {
                $failure = $placed;
                break;
            }
            $builder->withOutput(new OutputFile($file->finalPath, $file->kind ?? OutputKind::Add));
        }
        $joinedPath = null;
        if ($failure === null) {
            $placedJoined = $this->fileInstaller->placeJoined($original, $joined->tempPath, $joined->finalPath)->log($this->resultHandler, __METHOD__);
            $failure = $placedJoined->isFailure() ? $placedJoined : null;
            $joinedPath = $placedJoined->isSuccess() ? $placedJoined->getValue() : null;
        }
        if ($failure !== null || $joinedPath === null) {
            return $this->undoJoin($files, $copies, basename($joined->finalPath) . ': ' . ($failure === null ? 'it was not placed.' : ReaderMessage::of($failure)));
        }

        $archives = array_values(array_filter($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Archive));
        $this->archiveAll($archives, $copies, $builder);

        $following = array_map(
            static fn(StagedFile $file): SidecarMove => new SidecarMove($file->tempPath, $file->finalPath),
            array_values(array_filter($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::FollowingSidecar)),
        );
        $landed = $this->fileInstaller->followJoined($following);

        $finished = $this->fileInstaller->finishJoined(
            $original,
            $joinedPath,
            $joined->finalPath,
            $partOne->finalPath,
            $partOneStamp,
            in_array($partOne->finalPath, $copies, true),
            $landed,
        )->log($this->resultHandler, __METHOD__);
        if ($finished->isFailure()) {
            return $this->undoJoin($files, $copies, ReaderMessage::of($finished));
        }

        return Result::successWithObject($builder->build());
    }

    /**
     * Puts back what a join's install moved and says why it stopped, or, when something could not
     * go back, says where it is, so the row stays for Accept or Reject.
     *
     * @param list<StagedFile> $files
     * @param list<string> $copies
     * @return Result<never>
     */
    private function undoJoin(array $files, array $copies, string $why): Result
    {
        $this->removeCopies(array_values(array_filter($copies, static fn(string $copy): bool => array_any(
            $files,
            static fn(StagedFile $file): bool => $file->finalPath === $copy && is_file(WindowsLongPath::forPhp($file->tempPath)),
        ))));
        $left = $this->joinUndo->undo($files);
        if ($left === []) {
            return Result::fileSystemFailure('The output was not installed, and the original stays where it is. ' . $why)
                ->withFailureReason(StagedInstallRefusal::NotMoved)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::fileSystemFailure(sprintf(
            NameMark::fromStars('The output was not installed, and part of it could not be put back: %s %s *Accept* puts the rest in place, and *Reject* tries again to put it back.'),
            implode(' ', $left),
            $why,
        ))->withFailureReason(StagedInstallRefusal::PartlyPutBack)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves each archived file to the trash. A file that cannot go stays in the folder and is
     * named in the report, because the outputs are in place either way, and a file that goes to the
     * trash with a split's original stays with an original the trash could not take.
     *
     * @param list<StagedFile> $archives
     * @param list<string> $copies
     * @param list<string> $changed The names of the embedded files that stay because they changed.
     */
    private function archiveAll(array $archives, array $copies, ProcessOutcomeBuilder $builder, array $changed = []): void
    {
        $stayed = [];
        $originalStayed = false;
        foreach ($archives as $archive) {
            // A split's subtitle files go to the trash with its original and never without it,
            // because nothing would bring them back to a video that stayed in its folder.
            if ($originalStayed && $archive->kind === OutputKind::TrashConsumed) {
                $stayed[] = basename($archive->tempPath);
                continue;
            }
            if (self::goneSinceStaged($archive)) {
                continue;
            }
            $archived = $this->archive($archive, in_array($archive->finalPath, $copies, true))->log($this->resultHandler, __METHOD__);
            if ($archived->isFailure()) {
                // The parts are in place either way. Declaring no Trash output keeps the
                // reconciler from retiring a file that still sits at its live path.
                $this->logger->warning('Original was not archived: ' . $archived->getMessage(), LogCategory::forClass(self::class));
                $stayed[] = basename($archive->tempPath);
                $originalStayed = $originalStayed || ($archive->kind ?? OutputKind::Trash) === OutputKind::Trash;
                continue;
            }
            $this->logger->info('Archived original: ' . LogText::path($archive->finalPath), LogCategory::forClass(self::class));
            // A joined file's or a cut subtitle's row is found by the path it left, and an archived
            // original's by the item.
            $builder->withOutput(in_array($archive->kind, [OutputKind::TrashJoined, OutputKind::TrashConsumed], true)
                ? new OutputFile($archive->tempPath, $archive->kind, trashPath: $archive->finalPath)
                : new OutputFile($archive->finalPath, $archive->kind ?? OutputKind::Trash));
        }

        $notes = [];
        if ($stayed !== []) {
            $notes[] = FileReportDetail::text('Not moved to the trash: ' . implode(', ', $stayed));
        }
        if ($changed !== []) {
            $notes[] = FileReportDetail::text(ListWords::joined($changed) . ' changed after the output was staged, so ' . (count($changed) === 1 ? 'it stays' : 'they stay') . ' beside the video');
        }
        if ($notes !== []) {
            $builder->report(array_reduce($notes, static fn(FileReport $report, FileReportDetail $note): FileReport => $report->withDetail($note), FileReport::summary('Installed')));
        }
    }

    /**
     * The files without the embedded subtitle files that another program changed or removed while a
     * new version of the video waited, and the names of the changed ones. The video holds the words
     * it was given, so the install goes on, while the trash would take newer words that no video
     * holds. A split's subtitle files refuse the install instead, through {@see changedSource()},
     * because its parts were cut from them.
     *
     * @param list<StagedFile> $files
     * @return array{list<StagedFile>, list<string>}
     */
    private static function withoutChangedSubtitles(array $files): array
    {
        if (!array_any($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Replacement)) {
            return [$files, []];
        }
        $same = [];
        $changed = [];
        foreach ($files as $file) {
            $recorded = $file->role === StagedFileRole::Archive && $file->kind === OutputKind::TrashConsumed ? $file->sourceStamp() : null;
            $now = $recorded === null ? null : FileStamp::of($file->tempPath);
            if ($recorded === null || $recorded->matches($now)) {
                $same[] = $file;
            } elseif ($now !== null) {
                $changed[] = basename($file->tempPath);
            }
        }

        return [$same, $changed];
    }

    /**
     * Removes the folders of a split's original that its files left, such as a Jellyfin
     * `.trickplay` folder whose images went to the trash with it, and the original's own folder
     * in a `Subs` folder, and the `Subs` folder too, once its subtitles went to the trash with it.
     * A folder that still holds anything stays, because only an empty folder is removed.
     *
     * @param list<StagedFile> $archives
     */
    private function removeEmptyOwnFolders(array $archives): void
    {
        $original = array_find($archives, static fn(StagedFile $file): bool => ($file->kind ?? OutputKind::Trash) === OutputKind::Trash);
        if ($original === null || is_file(WindowsLongPath::forPhp($original->tempPath))) {
            return;
        }
        $folder = PathNormalizer::join(dirname($original->tempPath), SidecarFiles::stem(basename($original->tempPath)) . SidecarFiles::TRICKPLAY);
        $inside = [];
        foreach ($archives as $archive) {
            for ($parent = dirname($archive->tempPath); str_starts_with($parent, $folder . '/'); $parent = dirname($parent)) {
                $inside[] = $parent;
            }
            if (str_starts_with($archive->tempPath, $folder . '/')) {
                $inside[] = $folder;
            }
        }
        $inside = [...$inside, ...self::subsFoldersLeft($archives, dirname($original->tempPath))];
        if ($inside !== []) {
            $this->fileTransfer->removeCreatedFolders($inside);
        }
    }

    /**
     * The folders below the original's folder that a subtitle of the original went to the trash
     * from, such as `Subs/<stem>` and `Subs`, each with the folders between it and the original's.
     *
     * @param list<StagedFile> $archives
     * @return list<string>
     */
    public static function subsFoldersLeft(array $archives, string $originalFolder): array
    {
        $originalFolder = PathNormalizer::normalize($originalFolder);
        $folders = [];
        foreach ($archives as $archive) {
            if ($archive->kind !== OutputKind::TrashConsumed) {
                continue;
            }
            for ($parent = PathNormalizer::normalize(dirname($archive->tempPath)); str_starts_with($parent, $originalFolder . '/'); $parent = dirname($parent)) {
                $folders[] = $parent;
            }
        }

        return $folders;
    }

    /**
     * Has a share forget each name an install that stopped moved one of these files from, before an
     * install, an Accept, or a Reject reads from the names how far that install came.
     *
     * @param list<StagedFile> $files
     */
    public function forgetFormerNames(array $files): void
    {
        foreach ($files as $file) {
            if ($file->finalPath !== '') {
                $this->fileTransfer->forgetFormerName($file->tempPath, $file->finalPath);
            }
        }
    }

    /** Whether the file is a join's part that goes to the trash: a later part, a part's subtitle, or part 1. */
    private static function goesWithTheJoin(StagedFile $file): bool
    {
        return $file->kind === OutputKind::TrashJoined || $file->role === StagedFileRole::ReplacedPart;
    }

    /**
     * Makes each joined part's trash folder, and copies the part into it when that is on another
     * disk. A part that could not leave would be in the library twice, so this comes before the
     * joined file is in. The trash path was chosen when the parts were joined, and one another
     * file took since then is chosen again.
     *
     * @param list<StagedFile> $files
     * @return Result<array{list<StagedFile>, list<string>}> The files, and the copies in the trash.
     */
    private function copyJoinedPartsAhead(array $files): Result
    {
        $copies = [];
        foreach ($files as $index => $file) {
            if (!self::goesWithTheJoin($file) || !is_file(WindowsLongPath::forPhp($file->tempPath))) {
                continue;
            }
            if (self::isCopiedAhead($file)) {
                $copies[] = $file->finalPath;
                continue;
            }
            if (file_exists(WindowsLongPath::forPhp($file->finalPath))) {
                $file = $file->withFinalPath($this->uniquePathBuilder->buildUniquePathWithSuffix($file->finalPath, ''));
                $files[$index] = $file;
            }
            $done = $this->fileTransfer->createDirectory(dirname($file->finalPath))->log($this->resultHandler, __METHOD__);
            if (!$done->isFailure()) {
                $done = $this->fileTransfer->copyAhead($file->tempPath, $file->finalPath, TransferOptions::labeled('archive-original'))
                    ->log($this->resultHandler, __METHOD__);
                if ($done->isSuccess() && $done->getValue() === true) {
                    $copies[] = $file->finalPath;
                }
            }
            if ($done->isFailure()) {
                $this->removeCopies($copies);

                return Result::fileSystemFailure(
                    'The output was not installed, and the original stays where it is. The trash cannot take ' . LogText::name(basename($file->tempPath)) . '.',
                )->withCause($done)->withFailureReason(StagedInstallRefusal::TrashRefused);
            }
        }

        return Result::successWithArray([array_values($files), $copies], '', LogLevel::Debug);
    }

    /**
     * Whether a joined part that is still in its folder also has a copy at its trash path, which
     * a run that was cut off left there. The copy keeps the part's time until the part is gone.
     * A share can show a part at both paths after its rename to the trash was cut off, and that one
     * file is no copy, because a caller deletes the copy.
     */
    public static function isCopiedAhead(StagedFile $file): bool
    {
        if (!self::goesWithTheJoin($file) || $file->sourceSize === null) {
            return false;
        }
        // A copy is another file, so its size and time are compared and its identity is not.
        return is_file(WindowsLongPath::forPhp($file->tempPath))
            && !FileTransfer::isSameInode($file->tempPath, $file->finalPath)
            && (new FileStamp($file->sourceSize, $file->sourceMtime ?? -1))->matches(FileStamp::ofWithoutEdges($file->finalPath));
    }

    /** @param list<string> $copies */
    private function removeCopies(array $copies): void
    {
        foreach ($copies as $copy) {
            if (!@unlink(WindowsLongPath::forPhp($copy))) {
                $this->logger->warning('Could not remove a copy from the trash: ' . $copy, LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Install a held new version over the original. The container comes from the path the
     * output was held for, and the version tag is computed again from the original.
     *
     * @param list<string> $consumed The files beside the original that go to the trash after it.
     * @return Result<null>
     */
    private function installReplacement(StagedFile $file, TaskRunFile $original, array $consumed = []): Result
    {
        $extension = strtolower(FileExtension::of($file->finalPath));
        $forcedExtension = $extension !== '' && $extension !== strtolower($original->getExtension()) ? $extension : null;

        $installed = $this->fileInstaller->installHeldVersion($original, $file->tempPath, $forcedExtension, $consumed)
            ->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            return Result::fileSystemFailure(LogText::name(basename($file->finalPath)) . ': ' . ReaderMessage::of($installed))->withCause($installed);
        }

        return Result::success();
    }

    /**
     * The files with each part's final path fitted through {@see LongNamePolicy}, or the first
     * refusal. The fitted name is the same on every attempt, so a part an earlier attempt
     * placed is found again.
     *
     * @param list<StagedFile> $files
     * @return Result<list<StagedFile>>
     */
    private function fitPartNames(array $files): Result
    {
        $fitted = [];
        foreach ($files as $file) {
            if (!self::isPlaced($file)) {
                $fitted[] = $file;
                continue;
            }
            $path = $this->longNamePolicy->fit($file->finalPath, SidecarFiles::isVideo(basename($file->finalPath)) ? [] : null)
                ->log($this->resultHandler, __METHOD__);
            if ($path->isFailure()) {
                return $path;
            }
            $fitted[] = $file->withFinalPath($path->getValue());
        }

        return Result::successWithArray($fitted);
    }

    /**
     * The names of the parts whose final path holds another file. A part whose temp is gone
     * and whose final path exists was placed by an earlier attempt, so it is not listed.
     *
     * @param list<StagedFile> $files
     * @return list<string>
     */
    private function takenPartNames(array $files): array
    {
        $taken = [];
        foreach ($files as $file) {
            if (self::isPlaced($file) && is_file(WindowsLongPath::forPhp($file->tempPath)) && file_exists(WindowsLongPath::forPhp($file->finalPath))) {
                $taken[] = basename($file->finalPath);
            }
        }

        return $taken;
    }

    /**
     * Whether an attempt placed any of these files, so the library holds part of the output: a
     * file moved to its own final path whose temp is gone and whose final path holds a file, as
     * {@see placePart()} counts one as already in place. A join's move that its undo could not
     * put back counts the same way, because the row is then what says where the file is.
     *
     * @param list<StagedFile> $files
     */
    public static function placedAny(array $files): bool
    {
        return array_any($files, static fn(StagedFile $file): bool => (self::isPlaced($file) || self::movesWithAJoin($file))
            && !file_exists(WindowsLongPath::forPhp($file->tempPath))
            && is_file(WindowsLongPath::forPhp($file->finalPath)));
    }

    /** Whether the file is one of a join's moves that {@see JoinedInstallUndo} puts back. */
    private static function movesWithAJoin(StagedFile $file): bool
    {
        return self::goesWithTheJoin($file) || in_array($file->role, [StagedFileRole::Joined, StagedFileRole::FollowingSidecar], true);
    }

    /** Whether the file is moved to its own final path rather than installed over the original. */
    public static function isPlaced(StagedFile $file): bool
    {
        return in_array($file->role, [StagedFileRole::Part, StagedFileRole::JoinedSidecar, StagedFileRole::PartSidecar], true);
    }

    /**
     * The path of an archived file that is not the one it was when it was staged, by its
     * {@see FileStamp}, or null when each one is the same. One already at its archive is the same.
     *
     * @param list<StagedFile> $files
     */
    private static function changedSource(array $files): ?string
    {
        foreach ($files as $file) {
            // A beside entry's stamp is the file at its name, which the install asks itself.
            if ($file->role === StagedFileRole::Beside) {
                continue;
            }
            $recorded = $file->sourceStamp();
            if ($recorded === null) {
                continue;
            }
            $now = FileStamp::of($file->tempPath);
            if ($now === null && is_file(WindowsLongPath::forPhp($file->finalPath))) {
                continue;
            }
            if (!$recorded->matches($now)) {
                return $file->tempPath;
            }
        }

        return null;
    }

    /**
     * Whether a file that goes to the trash with a split's original as it is, such as its NFO file
     * or its thumbnail, was removed by something else while the split waited, so there is nothing
     * of it to move and nothing to say. A file the split cut carries a stamp, and one gone from
     * under it refuses the install through {@see changedSource()} instead.
     */
    private static function goneSinceStaged(StagedFile $file): bool
    {
        return $file->kind === OutputKind::TrashConsumed
            && $file->sourceStamp() === null
            && !file_exists(WindowsLongPath::forPhp($file->tempPath))
            && !file_exists(WindowsLongPath::forPhp($file->finalPath));
    }

    /**
     * The names of the subtitle files of a split's original that the split did not cut, such as
     * one a download put beside it or in its `Subs` folder while the split waited in Staged Files,
     * each by its path from the original's folder. A split's original is
     * the archived file that goes to the trash as itself, and the subtitle files the split cut or
     * sends to the trash whole are archived with it. An original that already left its folder was
     * archived by an earlier attempt, which asked this then.
     *
     * @param list<StagedFile> $files
     * @return list<string>
     */
    private static function uncutSubtitles(array $files): array
    {
        if (!array_any($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Part)) {
            return [];
        }
        $original = null;
        $archived = [];
        foreach ($files as $file) {
            if ($file->role !== StagedFileRole::Archive) {
                continue;
            }
            if (($file->kind ?? OutputKind::Trash) === OutputKind::Trash) {
                $original = $file->tempPath;
            } else {
                $archived[PathNormalizer::onDiskKey($file->tempPath)] = true;
            }
        }
        if ($original === null || !is_file(WindowsLongPath::forPhp($original))) {
            return [];
        }
        $names = SplitSubtitleCutter::fileNames(dirname($original));
        $folder = PathNormalizer::normalize(dirname($original));

        return array_values(array_map(
            static fn(SplitSubtitleFile $subtitle): string => substr(PathNormalizer::normalize($subtitle->path), strlen($folder) + 1),
            array_filter(
                [...SplitSubtitleCutter::filesBeside($original, $names), ...SplitSubtitleCutter::filesInSubs($original, $names)],
                static fn(SplitSubtitleFile $subtitle): bool => !isset($archived[PathNormalizer::onDiskKey($subtitle->path)]),
            ),
        ));
    }

    /** @return Result<null> */
    private function placePart(StagedFile $file): Result
    {
        if (!is_file(WindowsLongPath::forPhp($file->tempPath)) && is_file(WindowsLongPath::forPhp($file->finalPath))) {
            return Result::success('Already in place: ' . LogText::path($file->finalPath), LogLevel::Debug);
        }

        // A part's subtitle in a Subs folder goes to the part's own folder there, which the
        // install makes, because no file holds it before the split.
        $folder = $this->fileTransfer->createDirectory(dirname($file->finalPath))->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure(LogText::name(basename($file->finalPath)) . ': ' . ReaderMessage::of($folder))->withCause($folder);
        }
        $moved = $this->fileTransfer->move($file->tempPath, $file->finalPath, TransferOptions::labeled('staged-install'))
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return Result::fileSystemFailure(LogText::name(basename($file->finalPath)) . ': ' . ReaderMessage::of($moved))->withCause($moved);
        }

        $this->outputTemps->release($file->tempPath);
        $this->logger->info(' - Output: ' . LogText::path($file->finalPath), LogCategory::forClass(self::class));

        return Result::success();
    }

    /**
     * Move the original to its archive. move() rather than rename(), because the archive can
     * be the trash directory on another disk. A joined part already copied there is removed.
     *
     * @return Result<null>
     */
    private function archive(StagedFile $file, bool $copied): Result
    {
        if ($copied) {
            $finished = $this->fileTransfer->finishMove(
                $file->tempPath,
                $file->finalPath,
                $file->sourceStamp() ?? new FileStamp(-1, -1),
                TransferOptions::labeled('archive-original'),
            );
            // The copy goes only while the part it was made from is still there.
            if ($finished->isFailure() && is_file(WindowsLongPath::forPhp($file->tempPath))) {
                $this->removeCopies([$file->finalPath]);
            }

            return $finished;
        }
        if (!is_file(WindowsLongPath::forPhp($file->tempPath)) && is_file(WindowsLongPath::forPhp($file->finalPath))) {
            return Result::success('Already archived: ' . LogText::path($file->finalPath), LogLevel::Debug);
        }

        $archiveDir = dirname($file->finalPath);
        $folder = $this->fileTransfer->createDirectory($archiveDir)->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure('Folder "' . LogText::path($archiveDir) . '" was not created.')->withCause($folder);
        }

        // The time goes with the file, because a file that goes to the trash with a split's
        // original, such as its NFO file, has no row that records its time, and Reject brings it
        // back as it was.
        $moved = $this->fileTransfer->move($file->tempPath, $file->finalPath, TransferOptions::labeled('archive-original')->preservingMtime())
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return Result::fileSystemFailure(LogText::path($file->tempPath) . ': ' . ReaderMessage::of($moved))->withCause($moved);
        }

        return Result::success();
    }
}
