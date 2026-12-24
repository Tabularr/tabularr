<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileTransfer;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Every FileTransfer caller has a reviewed name policy or an explicit exemption. */
final class FileTransferNamePolicyTest extends TestCase
{
    /** @var array<string, string> Caller method to the service that fits its destination. */
    private const array FITTED = [
        'App\Library\Artwork\ArtworkExporter::install' => 'exportKind fits the exact artwork name with LongNamePolicy first. The write goes through the output temp directory under the same name.',
        'App\Library\Rename\SidecarFiles::move' => 'RenamedNameFitter and renameWith check the paired names. Undo supplies exact original names.',
        'App\MediaProcessing\Extraction\ExtractionPublisher::publish' => 'LongNamePolicy fits the output set. A replaced file goes to the trash or through OutputTempPathProvider.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::installBeside' => 'The caller passes a destination it fitted. Cover Burned-in Subtitles fits it as a paired sidecar.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::install' => 'planNewVersionPath and fitNewVersionPath fit the install name before the transfer.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::keepBeside' => 'The unique destination derives from the fitted new-version path.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::renameInPlace' => 'planNewVersionPath fits the version name. An unchanged name stays unchanged.',
        'App\Tasks\Batch\Processors\StoppedSidecarMoves::transfer' => 'Makes the sidecar moves a task wrote down through SidecarFiles::writeDown, whose names the task fitted before the video moved.',
        'App\Tasks\Batch\Processors\StoppedRunLists::finishCaseRenames' => 'Gives a file that a stopped case-only rename left at its temporary name the new name the run fitted, which differs from the old one only in letter case.',
        'App\Tasks\Staging\StagedOutputInstaller::placePart' => 'fitPartNames fits every part through LongNamePolicy before placement.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::placeJoined' => 'joinedPath fits the joined name through fitNewVersionPath before the joined file is placed.',
        'App\Tasks\User\Manage\CopyFiles::processItem' => 'FileOperationNamePlanner fits the destination. Folder names only receive the 255-byte check.',
        'App\Tasks\User\Manage\FollowingSidecars::transfer' => 'plan checks each sidecar name through LongNamePolicy as a paired sidecar and leaves one it refuses.',
        'App\Tasks\User\Manage\ImportFiles::refuseUnlessSafe' => 'Compares the source with the file at the destination FileOperationNamePlanner fitted, and names nothing.',
        'App\Tasks\User\Manage\ImportFiles::processItem' => 'FileOperationNamePlanner fits the destination. Folder names only receive the 255-byte check.',
        'App\Tasks\User\Manage\MoveEpisodesIntoSeasonFolders::move' => 'processItem checks the path in the season folder with LongNamePolicy, which refuses rather than cuts, because the file keeps its name.',
        'App\Tasks\User\Manage\MoveFiles::moveLink' => 'processItem passes the destination fitted by FileOperationNamePlanner.',
        'App\Tasks\User\Manage\MoveFiles::renameWholeFolder' => 'The rename dialog names the folder. Folder names only receive the 255-byte check.',
        'App\Tasks\User\Manage\MoveFiles::processItem' => 'FileOperationNamePlanner fits the destination. Folder names only receive the 255-byte check.',
        'App\Tasks\User\Manage\RenameFiles::processPlanItem' => 'RenamedNameFitter fits the plan. An undo plan checks the exact original name instead.',
        'App\Tasks\User\Manage\RenameFiles::renameLanded' => 'processPlanItem supplies the fitted name or the exact name from an undo plan.',
        'App\Tasks\User\Manage\RenameFiles::landTrade' => 'NameTrades moves the files under the names processPlanItem fitted, and this asks where each one is.',
        'App\Tasks\User\Manage\RenameFiles::renamed' => 'processPlanItem supplies the fitted name or the exact name from an undo plan, and an undo\'s season folder is the one the file came from.',
        'App\Tasks\User\Manage\UploadFiles::moveIntoPlace' => 'FileOperationNamePlanner fits the upload destination before the conflict check.',
        'App\Tasks\User\Rename\AbstractMediaManagerRename::giveNamesBack' => 'Gives a sidecar the name the trade or the rename gave it before, which was fitted then.',
        'App\Tasks\User\Rename\AbstractMediaManagerRename::renameInApp' => 'processItem fits the suggestion through RenamedNameFitter.',
        'App\Tasks\User\Rename\RenameFromMediaInfo::processItem' => 'RenamedNameFitter fits the resolved template name.',
        'App\Tasks\User\Rename\RenameToEpisodeOrder::move' => 'EpisodeRenamePlanner fits the name through RenamedNameFitter. Folder names only receive the 255-byte check.',
        'App\Tasks\User\Rename\RenameToEpisodeOrder::renamed' => 'EpisodeRenamePlanner fits the name through RenamedNameFitter, and NameTrades moves the files of a ring under it.',
        'App\Tasks\User\Rename\ShortenFilenames::processItem' => 'RenamedNameFitter shortens to the task target and reserves sidecar room.',
        'App\Tasks\User\Rename\StripSpecialCharacters::processItem' => 'RenamedNameFitter fits the stripped name.',
        'App\Tasks\User\Rename\TitleFolderTemplateRename::move' => 'plan renders the folder name from a Naming Format and refuses one with a separator. Folder names only receive the 255-byte check.',
        'App\Tasks\User\Subtitles\ConvertSubtitles::processItem' => 'LongNamePolicy checks the kept sidecar destination without cutting its stem.',
        'App\Tasks\User\Subtitles\CoverBurnedInSubtitles::install' => 'processItem checks the cover destination through LongNamePolicy without cutting its stem. The script is written to a temp path first.',
        'App\Tasks\User\Subtitles\RenameSubtitles::processItem' => 'LongNamePolicy checks the paired name without cutting its stem.',
        'App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleFiles::processItem' => 'LongNamePolicy checks the paired name without cutting its stem.',
        'App\Tasks\User\Subtitles\UploadSubtitles::installClaimed' => 'install checks the final sidecar through LongNamePolicy. Temp hops stay internal and rollback restores the checked target.',
    ];

    /** @var array<string, string> Caller method to the original name it restores. */
    private const array EXEMPT_RESTORE = [
        'App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper::putBack' => 'Gives a file that an edit failed on the bytes it held before, at its own path, and names nothing.',
        'App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper::settle' => 'Gives a file whose edit was stopped the bytes it held before, at its own path, and names nothing.',
        'App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper::cutOff' => 'Cuts the bytes a failed edit left off the end of a file, at its own path, and names nothing.',
        'App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper::edit' => 'Waits until the edited file is on its disk, at its own path, and names nothing.',
        'App\Library\Artwork\ArtworkExporter::putBack' => 'Returns trashed images to their exact original paths after a failed install.',
        'App\Library\Cleanup\TrashFileMover::putBack' => 'Restores the exact original name after exactNameRefusal checks 255 bytes.',
        'App\Library\Restore\RestoredNfoFiles::putBackWith' => 'Puts an NFO file back at its recorded name after exactNameRefusal checks 255 bytes, only where no file stands.',
        'App\Library\Restore\BackupCopyRestorer::restore' => 'Restores a recorded name or a planned sidecar name after exactNameRefusal checks 255 bytes, and displaces an occupant into the internal trash.',
        'App\Library\Restore\FileRestoreService::restoreVersion' => 'Restores the exact recorded name after exactNameRefusal checks 255 bytes.',
        'App\Library\Restore\FileRestoreService::undoDisplacement' => 'Rolls a failed restore back to the displaced original path.',
        'App\Library\Restore\FileRestoreService::takeRecordedTime' => 'Sets the time of the file at its exact recorded name.',
        'App\MediaProcessing\Extraction\ExtractionPublisher::undo' => 'Returns outputs to temp paths and restores the exact destinations from their backups and the trash.',
        'App\Tasks\User\Manage\UploadFiles::restoreFromTrash' => 'Returns the overwritten occupant to its exact original path after a failed upload.',
        'App\Tasks\User\Manage\MoveFiles::restorePlannedSources' => 'Gives a source that a stopped move set aside its exact name back, and names nothing new.',
        'App\Tasks\User\Manage\ImportFiles::restorePlannedSources' => 'Gives a source that a stopped move set aside its exact name back, and names nothing new.',
        'App\Core\Files\EndedOutputTemps::settleSetAsideSource' => 'Removes a source that a stopped move set aside or gives it its exact name back, and names nothing new.',
        'App\Tasks\Staging\JoinedInstallUndo::backFromTrash' => 'Returns a part of a join from its trash path to the exact library path it left.',
        'App\Tasks\Staging\JoinedInstallUndo::undo' => 'Gives a file named after part 1 the exact name it had before the join.',
        'App\Tasks\Staging\SplitInstallUndo::undo' => 'Forgets the former names a share still shows before the split original goes back to its exact path.',
        'App\Tasks\Staging\SplitInstallUndo::backFromTrash' => 'Returns a file of a split original from its trash path to the exact library path it left.',
    ];

    /** @var array<string, string> Caller method to its internal destination or unchanged name. */
    private const array EXEMPT_INTERNAL = [
        'App\Library\Services\ReturningFiles::takeBack' => 'Puts back the modified time of a file that came back to a library, and names nothing.',
        'App\Tasks\User\Manage\MoveFiles::wholeRenamesOf' => 'Asks whether the new folder name is the old one in other letter case, and writes nothing.',
        'App\Tasks\User\Manage\MoveFiles::announceMovesAhead' => 'Writes the title folders of the files a batch is about to move down for the media servers, and moves and names nothing.',
        'App\Tasks\User\Manage\ImportFiles::announceMovesAhead' => 'Writes the title folders of the files a batch is about to move down for the media servers, and moves and names nothing.',
        'App\Tasks\User\Rename\AbstractMediaManagerRename::announceMovesAhead' => 'Writes the title folders of the files a batch is about to rename down for the media servers, and moves and names nothing.',
        'App\Tasks\User\Subtitles\RenameSubtitles::announceMovesAhead' => 'Writes the title folders of the files a batch is about to rename down for the media servers, and moves and names nothing.',
        'App\Library\Artwork\ArtworkExporter::trash' => 'Moves a replaced image to the internal trash name from TrashPathProvider.',
        'App\Tasks\Execution\Support\WebhookUpgradeCleanup::move' => 'TrashPathProvider supplies the internal trash name. A failed ledger write returns the file to its exact original path.',
        'App\Core\Files\OutputTempPathProvider::issuePath' => 'Creates the internal output temp directory. Folder names are never shortened.',
        'App\Core\Files\UploadStaging::create' => 'Creates the upload staging directory under the data root.',
        'App\Core\Files\UploadStaging::discard' => 'Removes the emptied upload staging folder with its .ignore file, and produces no name.',
        'App\Core\Files\EndedOutputTemps::remove' => 'Removes an emptied output temp folder with its .ignore file, and produces no name.',
        'App\Core\Files\OrphanedOutputTempSweeper::sweep' => 'Removes an emptied output temp folder with its .ignore file, or writes that file into one that stays, a fixed name that is never shortened.',
        'App\Core\Files\OutputTempPathProvider::release' => 'Removes an emptied output temp folder with its .ignore file, and produces no name.',
        'App\Core\Files\OutputTempPathProvider::removeAbandonedOutputs' => 'Removes an emptied output temp folder with its .ignore file, and produces no name.',
        'App\Tasks\System\WaitingFolderIgnoreDuty::tick' => 'Writes the .ignore file into a folder a file waits in, a fixed name that is never shortened.',
        'App\Backup\BackupService::placeInBackupFolder' => 'Moves a whole backup under the name its run chose, a short app-made name, into the backup folder.',
        'App\Library\Cleanup\TrashFileMover::moveToTrash' => 'Moves to the internal trash name from TrashPathProvider.',
        'App\Library\Cleanup\TrashFileMover::removeFolders' => 'Removes empty folders and produces no destination name.',
        'App\Library\Cleanup\TrashPathProvider::createTrashFolder' => 'Creates internal trash folders and prunes failed folder creations.',
        'App\Library\Cleanup\TrashPathProvider::prepareFolder' => 'Creates internal trash folders. Folder names are never shortened.',
        'App\Library\Cleanup\TrashPathProvider::withFolder' => 'Creates the internal trash root. Folder names are never shortened.',
        'App\Library\Cleanup\TrashPathProvider::variantDestination' => 'Asks for the room of a copy kept in the trash before its folder is made. It names no file.',
        'App\Tasks\User\Manage\FollowingSidecars::planHolding' => 'Asks whether a folder may be renamed into another folder on the same drive, and produces no name.',
        'App\Library\Rename\NameTrades::finish' => 'Removes the hidden folder files waited in once it is empty, and produces no name.',
        'App\Library\Rename\NameTrades::putAside' => 'Asks whether a file written down earlier is still at its own name or waits already, and produces no name.',
        'App\Library\Rename\NameTrades::isGoneFrom' => 'Asks whether a file is still where the trade put it, and produces no name.',
        'App\Library\Rename\NameTrades::isMade' => 'Asks whether a file that goes along with its video is at its new path, and produces no name.',
        'App\Library\Rename\NameTrades::settleCopies' => 'Removes the source of a finished copy to another disk, and produces no name.',
        'App\Library\Rename\NameTrades::freeName' => 'Fits the numbered name a sidecar gets through FittedFileName and asks whether it is free.',
        'App\Library\Rename\NameTrades::move' => 'Moves a file into the hidden folder under its own name, gives it back, or writes the fitted name of the trade.',
        'App\Library\Rename\NameTrades::release' => 'Asks whether a file waits and whether its name is free, and gives it back under that name or the fitted numbered one freeName gives.',
        'App\Library\Rename\NameTrades::waiting' => 'Asks whether a file waits, and produces no name.',
        'App\Tasks\Batch\Processors\StoppedSidecarMoves::carryOn' => 'Asks whether a sidecar that a stopped run wrote down is at its new path, and produces no name.',
        'App\Tasks\Batch\Processors\StoppedSidecarMoves::isAt' => 'Asks whether the video is at a path a stopped run wrote down, and produces no name.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::finishJoined' => 'Forgets the former names a share still shows before a stopped join goes on, and produces no name.',
        'App\Tasks\Staging\StagedOutputInstaller::forgetFormerNames' => 'Forgets the former names a share still shows before a stopped install goes on, and produces no name.',
        'App\Tasks\Staging\StagedOutputInstaller::isCopiedAhead' => 'Asks whether a joined part is in the internal trash already, and produces no name.',
        'App\Tasks\User\Rename\RecordedTrades::isTaken' => 'Checks file identity at a collision and produces no name.',
        'App\Tasks\User\Rename\RecordedTrades::problem' => 'Asks whether the files of an undo are where the run left them, and produces no name.',
        'App\Tasks\User\Rename\AbstractMediaManagerRename::renameInMediaManager' => 'Announces the rename Sonarr or Radarr makes, whose name is theirs.',
        'App\Tasks\User\Rename\AbstractMediaManagerRename::isNameTaken' => 'Asks whether the suggested name is taken, and produces no name.',
        'App\Library\Rename\SidecarFiles::isTaken' => 'Checks file identity at a collision and produces no name.',
        'App\Library\Restore\FileRestoreService::moveAside' => 'Displaces an occupant into the internal trash before restore.',
        'App\Library\Restore\FileRestoreService::readOnlyRefusal' => 'Asks every file a restore moves about the read-only attribute before any moves, and moves and names nothing.',
        'App\Library\Restore\BackupCopyRestorer::readOnlyRefusal' => 'Asks the copy and the file it displaces about the read-only attribute before either moves, and moves and names nothing.',
        'App\MediaProcessing\Audio\Processors\AudioProcessor::extractFixDelayEmbed' => 'Archives extracted audio under an internal trash name.',
        'App\Tasks\User\Subtitles\CoverBurnedInSubtitles::trashSource' => 'Moves the source subtitle to the internal trash name from TrashPathProvider.',
        'App\MediaServer\Plexmatch\PlexmatchDisk::deleteEmptied' => 'Deletes an empty file and produces no name.',
        'App\MediaServer\Plexmatch\PlexmatchDisk::makeFolder' => 'Makes the folder a planned move puts its files into, and the move fits its own names.',
        'App\MediaServer\Plexmatch\PlexmatchDisk::write' => 'Writes the .plexmatch file, whose name Plex fixes.',
        'App\Nfo\Writing\NfoDisk::copyToTrash' => 'Copies a replaced NFO file to the internal trash name from TrashPathProvider.',
        'App\Nfo\Writing\NfoDisk::write' => 'Writes an NFO file, whose name a player fixes: the stem of its video, tvshow.nfo, or movie.nfo.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::hold' => 'OutputTempPathProvider supplies the internal held-output name.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::installInPlaceEdit' => 'Archives the original and rewrites its unchanged library path.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::breakHardLink' => 'Copies a linked file to a temp path and back over its unchanged library path.',
        'App\MediaProcessing\Joining\PartJoiner::writeChapters' => 'Writes the chapter file beside the internal output temp.',
        'App\MediaProcessing\Joining\PartJoiner::withChapters' => 'Writes the chapter file beside the internal output temp of the trimmed join.',
        'App\MediaProcessing\Splitting\ExactCutter::writeVideo' => 'Writes the list of the video pieces of an exact cut beside the internal output temp of the part.',
        'App\MediaProcessing\Splitting\Hdr10PlusFrames::write' => 'Writes the HDR10+ metadata of re-encoded frames under a random name in the temp folder of the process.',
        'App\MediaProcessing\Subtitles\SubtitlesWorkflow::cleanSubtitleCopy' => 'Copies the subtitle to the internal output temp the task names.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::trashOriginal' => 'Moves the original to the internal trash name a staged output chose from TrashPathProvider.',
        'App\Tasks\User\Subtitles\CoverBurnedInSubtitles::stage' => 'OutputTempPathProvider supplies the internal output temp name of the staged cover.',
        'App\Tasks\Staging\StagedOutputInstaller::copyJoinedPartsAhead' => 'Makes the internal trash folder of a joined part and copies the part there before anything moves.',
        'App\Tasks\Staging\JoinedInstallUndo::backToTemp' => 'Returns a placed joined output to the internal output temp it came from.',
        'App\Tasks\Staging\SplitInstallUndo::backToTemp' => 'Returns a placed part of a split to the internal output temp it came from.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller::moveFirstPartAside' => 'Moves part 1 of a join to the internal trash name from TrashPathProvider.',
        'App\Tasks\Staging\StagedOutputInstaller::removeEmptyOwnFolders' => 'Removes the emptied .trickplay folder and Subs folders of a split original, and names nothing.',
        'App\Tasks\Staging\SplitInstallUndo::removePartFolders' => 'Removes the Subs folders of the parts that a rejected split emptied, and names nothing.',
        'App\Tasks\User\Manage\JoinVideoParts::joinedSubtitle' => 'OutputTempPathProvider supplies the internal output temp name.',
        'App\MediaProcessing\Splitting\MediaSplitter::segmentTempFor' => 'Renames a split segment within the internal output temp directory.',
        'App\MediaProcessing\Subtitles\Editing\EditedTrackWriter::writeFile' => 'OutputTempPathProvider supplies the internal output temp name the mux reads the edited track from.',
        'App\MediaProcessing\Splitting\SplitSubtitleCutter::writePiece' => 'OutputTempPathProvider supplies the internal output temp name. The part names were fitted with room for each subtitle suffix.',
        'App\MediaProcessing\Subtitles\Conversion\SubtitleConversionPipeline::convertSubtitle' => 'Converts internal working subtitles before their final names are checked for installation.',
        'App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner::cleanSubtitle' => 'Rewrites the subtitle at its unchanged path.',
        'App\MediaProcessing\Subtitles\SubtitleFileInstall::install' => 'Archives the original subtitle and rewrites its unchanged library path.',
        'App\MediaProcessing\Subtitles\SubtitlesWorkflow::keepCleanedCopy' => 'Archives the cleaned subtitle in an internal trash path.',
        'App\MediaProcessing\Subtitles\SubtitlesWorkflow::cleanSubtitle' => 'Archives working subtitles in internal trash paths.',
        'App\MediaProcessing\Subtitles\SubtitlesWorkflow::convertCleanEmbed' => 'Archives extracted and converted working subtitles in internal trash paths.',
        'App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingPipeline::trimToDuration' => 'Trims internal working subtitles before their final names are checked for installation.',
        'App\Tasks\Staging\StagedOutputReturner::returnToStaged' => 'Moves a rejected output from the internal trash into a planned output temp.',
        'App\Tasks\Staging\StagedOutputReturner::putBack' => 'Rolls a failed return back to the internal trash path it came from.',
        'App\Tasks\Staging\StagedOutputDecisions::moveToTrash' => 'Rejects a held output into the internal trash.',
        'App\Tasks\Staging\StagedOutputDecisions::removePartMadeTrashCopies' => 'Removes the staging copies a stopped run left in the internal trash, and names nothing.',
        'App\Library\Files\OwedTrashRecordSettler::settle' => 'Removes the staging copy a stopped move left in the internal trash, and names nothing.',
        'App\Tasks\Staging\StagedOutputInstaller::archive' => 'Archives the original under its internal staged archive name.',
        'App\Tasks\User\Audio\FixAudioDelay::processItem' => 'The direct transfer archives rejected output. FileInstaller owns the final library name.',
        'App\Tasks\User\Check\CheckSubtitleLanguages::backUp' => 'Copies the original subtitle into the internal trash.',
        'App\Tasks\User\Subtitles\EditSubtitleFiles::install' => 'Archives the original subtitle and rewrites its unchanged library path.',
        'App\Tasks\User\Subtitles\EditSubtitleFiles::stage' => 'OutputTempPathProvider supplies the internal staged name.',
        'App\Tasks\User\Subtitles\EditSubtitleFiles::writeWaiting' => 'Rewrites the waiting file at the internal staged name OutputTempPathProvider issued to Add SRT Files from Image-Based Subtitles.',
        'App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles::stage' => 'OutputTempPathProvider supplies the internal staged name of the SRT file.',
        'App\Tasks\User\Subtitles\AddSrtTrackFromImageBasedSubtitles::processItem' => 'Writes the text Tesseract read beside the track copy in the extraction temp folder, under the copy\'s own name with .srt added.',
        'App\Tasks\User\Subtitles\EmbedSubtitles::trashSidecar' => 'Moves a consumed sidecar into the internal trash.',
        'App\Tasks\User\Subtitles\FixSubtitleFiles::fixWorkingCopy' => 'Copies the subtitle to an internal working path.',
        'App\Tasks\User\Subtitles\FixSubtitleFiles::install' => 'Archives the original subtitle and rewrites its unchanged library path.',
        'App\Tasks\User\Subtitles\RemoveAssTagsFromSrtFiles::processItem' => 'OutputTempPathProvider supplies the internal staged name.',
        'App\Tasks\User\Subtitles\SyncSubtitleFiles::processItem' => 'OutputTempPathProvider supplies the internal staged name.',
        'App\Tasks\User\Rename\MovedTitleFolder::awaitMove' => 'Compares the old and new folder names in any letter case and produces no name.',
        'App\Tasks\User\Rename\TitleFolderTemplateRename::plan' => 'Compares the folder with the name beside it in any letter case to tell a taken name from its own, and produces no name.',
        'App\Tasks\User\Rename\TitleFolderTemplateRename::seasonRenames' => 'Compares a season folder with the name beside it in any letter case to tell a taken name from its own, and produces no name.',
        'App\Tasks\User\Rename\TitleFolderShortening::takenBy' => 'Compares the folder with the name beside it in any letter case to tell a taken name from its own, and produces no name.',
        'App\Connections\Servarr\Updates\ServarrFolderRenameProcessor::requestMove' => 'Compares the folder with the name beside it in any letter case to tell a taken name from its own, and produces no name. Sonarr or Radarr moves the folder.',
        'App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner::isTaken' => 'Checks file identity at a collision and produces no name.',
        'App\Tasks\User\Rename\RenameToEpisodeOrder::afterBatch' => 'Removes the season folders the run emptied and produces no name.',
        'App\Tasks\User\Rename\RenameToEpisodeOrder::rename' => 'Checks file identity at a collision and produces no name.',
        'App\Tasks\User\Subtitles\RenameSubtitles::holdsAnotherFile' => 'Checks file identity at a collision and produces no name.',
        'App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleFiles::holdsAnotherFile' => 'Checks file identity at a collision and produces no name.',
        'App\Web\Controllers\SettingsDirectoryController::createDirectory' => 'Creates a user-selected folder. Only the 255-byte component check applies.',
    ];

    /** The live source inventory requires a classification for each caller and rejects stale entries. */
    public function testEveryFileTransferCallerHasANamePolicyClassification(): void
    {
        $sources = [];
        $root = dirname(__DIR__, 4) . '/src';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertNotFalse($source, $file->getPathname());
            $sources[] = $source;
        }
        self::assertGreaterThan(1000, count($sources));

        $callers = self::callersIn(...$sources);
        self::assertGreaterThan(40, count($callers));
        self::assertClassified($callers);

        $classified = array_merge(self::FITTED, self::EXEMPT_RESTORE, self::EXEMPT_INTERNAL);
        self::assertCount(count(self::FITTED) + count(self::EXEMPT_RESTORE) + count(self::EXEMPT_INTERNAL), $classified);
        foreach ($classified as $caller => $reason) {
            self::assertNotSame('', trim($reason), $caller);
        }
        self::assertSame([], array_values(array_diff(array_keys($classified), $callers)), 'Remove stale caller classifications.');
    }

    /** The classification assertion rejects a discovered fixture caller. */
    public function testAnUnclassifiedFixtureCallerFailsTheGuard(): void
    {
        $source = file_get_contents(__DIR__ . '/data/file-transfer-name-policy.php.fixture');
        self::assertNotFalse($source);
        $callers = self::callersIn($source);
        self::assertSame(['App\\NamePolicyFixture\\UnclassifiedWriter::write'], $callers);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('App\\NamePolicyFixture\\UnclassifiedWriter::write');
        self::assertClassified($callers);
    }

    /** Import aliases and receiver names cannot hide a transfer call. */
    public function testDetectorResolvesAliasesAndFindsCallsWithoutDependingOnReceiverNames(): void
    {
        $source = <<<'PHP'
            <?php
            namespace App\NamePolicyFixture;
            use App\Core\Files\{FileTransfer as Transport};
            class Writer {
                public function __construct(private Transport $arbitrary) {}
                public function write() { $alias = $this->arbitrary; $alias
                    ->copy('source', 'destination'); }
                public function local(\App\Core\Files\FileTransfer $another) { $another?->writeFile('path', 'text'); }
                public function check() { return Transport::isCaseOnlyRename('a', 'A'); }
            }
            PHP;

        self::assertSame([
            'App\\NamePolicyFixture\\Writer::check',
            'App\\NamePolicyFixture\\Writer::local',
            'App\\NamePolicyFixture\\Writer::write',
        ], self::callersIn($source));
    }

    /** Source text and dependency wiring do not create transfer calls. */
    public function testImportsCommentsStringsAndDependencyWiringAreNotCalls(): void
    {
        $source = <<<'PHP'
            <?php
            namespace App\NamePolicyFixture;
            use App\Core\Files\FileTransfer;
            class Factory {
                public function __construct(private FileTransfer $arbitrary) {}
                public function wire() { return new Worker($this->arbitrary); }
                public function unrelated($other) { $other->copy('a', 'b'); }
                // $this->arbitrary->copy('source', 'destination');
                public function text() { return 'FileTransfer::isCaseOnlyRename("a", "A")'; }
            }
            class Unrelated { public function copy($other) { $other->copy('a', 'b'); } }
            PHP;

        self::assertSame([], self::callersIn($source));
    }

    /** Explicit properties, assigned dependencies and direct instances retain their transfer type. */
    public function testDetectorFindsExplicitPropertiesConstructorAssignmentsAndNewInstances(): void
    {
        $source = <<<'PHP'
            <?php
            namespace App\NamePolicyFixture;
            use App\Core\Files\FileTransfer as Transport;
            class Writer {
                private ?Transport $target;
                private $assigned;
                public function __construct(Transport $bridge) { $this->assigned = $bridge; }
                public function assigned() { $this->assigned->rename('a', 'b'); }
                public function property() { $this->target?->writeFile('a', 'b'); }
                public function union(Transport|\stdClass $candidate) { $candidate->copy('a', 'b'); }
                public function direct() { (new Transport())->move('a', 'b'); }
                public function dynamic($method) { $this->target->{$method}('a', 'b'); }
            }
            PHP;

        self::assertSame([
            'App\\NamePolicyFixture\\Writer::assigned',
            'App\\NamePolicyFixture\\Writer::direct',
            'App\\NamePolicyFixture\\Writer::dynamic',
            'App\\NamePolicyFixture\\Writer::property',
            'App\\NamePolicyFixture\\Writer::union',
        ], self::callersIn($source));
    }

    /** A parent's property, a trait's host, a closure parameter and a returned transfer all keep the type. */
    public function testDetectorFollowsInheritanceTraitsClosuresAndReturnedTransfers(): void
    {
        $base = <<<'PHP'
            <?php
            namespace App\NamePolicyFixture;
            use App\Core\Files\FileTransfer;
            abstract class Base {
                public function __construct(protected FileTransfer $transfer) {}
                protected function transport(): FileTransfer { return $this->transfer; }
            }
            trait MovesFiles {
                public function moveAway() { $this->transfer->move('a', 'b'); }
            }
            PHP;
        $child = <<<'PHP'
            <?php
            namespace App\NamePolicyFixture;
            use App\Core\Files\FileTransfer;
            final class Child extends Base {
                use MovesFiles;
                public function inherited() { $this->transfer->rename('a', 'b'); }
                public function returned() { $this->transport()->copy('a', 'b'); }
                public function closure() { return static fn(FileTransfer $any) => $any->writeFile('a', 'b'); }
            }
            PHP;

        self::assertSame([
            'App\\NamePolicyFixture\\Child::closure',
            'App\\NamePolicyFixture\\Child::inherited',
            'App\\NamePolicyFixture\\Child::returned',
            'App\\NamePolicyFixture\\MovesFiles::moveAway',
        ], self::callersIn($base, $child));
    }

    /**
     * Rejects callers outside the three reviewed classifications.
     * @param list<string> $callers
     */
    private static function assertClassified(array $callers): void
    {
        $classified = array_merge(self::FITTED, self::EXEMPT_RESTORE, self::EXEMPT_INTERNAL);
        $missing = array_values(array_diff($callers, array_keys($classified)));
        self::assertSame([], $missing, "Classify each FileTransfer caller as fitted, exempt restore or exempt internal:\n" . implode("\n", $missing));
    }

    /**
     * Resolved types identify transfer receivers across every source given, so a subclass sees
     * its parent's transfer and a trait sees its host's.
     *
     * @return list<string>
     */
    private static function callersIn(string ...$sources): array
    {
        // The first pass keeps each class's own bindings, parent and traits, not its tree, so
        // the whole of src/ fits in memory. The second pass re-reads only the classes that bind.
        $own = [];
        $parents = [];
        $traits = [];
        $isTrait = [];
        $sourceOf = [];
        foreach ($sources as $index => $source) {
            foreach (self::classesIn($source) as [$name, $class]) {
                $own[$name] = self::transferBindings($class, []);
                $parents[$name] = $class instanceof Node\Stmt\Class_ ? $class->extends?->toString() : null;
                $isTrait[$name] = $class instanceof Node\Stmt\Trait_;
                $sourceOf[$name] = $index;
                foreach ($class->getTraitUses() as $use) {
                    foreach ($use->traits as $trait) {
                        $traits[$name][] = $trait->toString();
                    }
                }
            }
        }
        $inherited = [];
        foreach (array_keys($own) as $name) {
            if (!$isTrait[$name]) {
                $inherited[$name] = self::inheritedBindings($name, $own, $parents, $traits);
            }
        }
        foreach (array_keys($own) as $name) {
            if ($isTrait[$name]) {
                $inherited[$name] = [];
                foreach ($traits as $host => $used) {
                    if (in_array($name, $used, true) && isset($inherited[$host])) {
                        $inherited[$name] += self::memberBindings($own[$host] + $inherited[$host]);
                    }
                }
            }
        }

        // A static call or a new instance names the class, so its source names it too.
        $reread = [];
        foreach ($sources as $index => $source) {
            if (str_contains($source, 'FileTransfer')) {
                $reread[$index] = true;
            }
        }
        foreach ($own as $name => $bindings) {
            if ($bindings !== [] || $inherited[$name] !== []) {
                $reread[$sourceOf[$name]] = true;
            }
        }
        $finder = new NodeFinder();
        $callers = [];
        foreach (array_keys($reread) as $index) {
            foreach (self::classesIn($sources[$index]) as [$name, $class]) {
                self::collectCallers($finder, $name, $class, self::transferBindings($class, $inherited[$name] ?? []), $callers);
            }
        }
        sort($callers);

        return $callers;
    }

    /**
     * Parses one source into its named classes, traits and enums, leaving FileTransfer out.
     *
     * @return list<array{string, Node\Stmt\ClassLike}>
     */
    private static function classesIn(string $source): array
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
        self::assertNotNull($nodes);
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($nodes);
        $classes = [];
        foreach ((new NodeFinder())->findInstanceOf($nodes, Node\Stmt\ClassLike::class) as $class) {
            $name = $class->namespacedName?->toString() ?? 'anonymous@' . $class->getStartLine();
            if ($name !== FileTransfer::class) {
                $classes[] = [$name, $class];
            }
        }

        return $classes;
    }

    /**
     * Adds each method of the class that calls a transfer receiver.
     *
     * @param array<string, true> $bindings
     * @param list<string> $callers
     */
    private static function collectCallers(NodeFinder $finder, string $name, Node\Stmt\ClassLike $class, array $bindings, array &$callers): void
    {
        foreach ($class->getMethods() as $method) {
            $call = $finder->findFirst($method->stmts ?? [], static fn(Node $node): bool
                => (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
                    && self::isTransfer($node->var, $bindings))
                || ($node instanceof Node\Expr\StaticCall && self::isTransfer($node->class, $bindings)));
            if ($call !== null) {
                $callers[] = $name . '::' . $method->name->toString();
            }
        }
    }

    /**
     * Collects the members a class reaches through its ancestors and the traits it uses.
     *
     * @param array<string, array<string, true>> $own
     * @param array<string, ?string> $parents
     * @param array<string, list<string>> $traits
     * @return array<string, true>
     */
    private static function inheritedBindings(string $name, array $own, array $parents, array $traits): array
    {
        $inherited = [];
        $pending = array_merge([$parents[$name] ?? null], $traits[$name] ?? []);
        $seen = [$name => true];
        while ($pending !== []) {
            $next = array_shift($pending);
            if ($next === null || isset($seen[$next]) || !isset($own[$next])) {
                continue;
            }
            $seen[$next] = true;
            $inherited += self::memberBindings($own[$next]);
            $pending = array_merge($pending, [$parents[$next] ?? null], $traits[$next] ?? []);
        }

        return $inherited;
    }

    /**
     * Keeps the bindings another class can reach, which are members of `$this`.
     *
     * @param array<string, true> $bindings
     * @return array<string, true>
     */
    private static function memberBindings(array $bindings): array
    {
        return array_filter($bindings, static fn(string $key): bool => str_starts_with($key, '$this->'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Collects typed receivers and follows assignment aliases conservatively across the class.
     *
     * @param array<string, true> $inherited
     * @return array<string, true>
     */
    private static function transferBindings(Node\Stmt\ClassLike $class, array $inherited): array
    {
        $finder = new NodeFinder();
        $bindings = $inherited;
        foreach ($class->getProperties() as $property) {
            if (!self::hasTransferType($property->type)) {
                continue;
            }
            foreach ($property->props as $prop) {
                $bindings['$this->' . $prop->name->toString()] = true;
            }
        }
        foreach ($class->getMethods() as $method) {
            if (self::hasTransferType($method->returnType)) {
                $bindings['$this->' . $method->name->toString() . '()'] = true;
            }
        }
        foreach ($finder->findInstanceOf($class, Node\FunctionLike::class) as $function) {
            foreach ($function->getParams() as $param) {
                if (!self::hasTransferType($param->type) || !$param->var instanceof Node\Expr\Variable || !is_string($param->var->name)) {
                    continue;
                }
                $bindings['$' . $param->var->name] = true;
                if ($param->isPromoted()) {
                    $bindings['$this->' . $param->var->name] = true;
                }
            }
        }
        $assignments = $finder->findInstanceOf($class, Node\Expr\Assign::class);
        do {
            $before = $bindings;
            foreach ($assignments as $assignment) {
                $key = self::bindingKey($assignment->var);
                if ($key !== null && self::isTransfer($assignment->expr, $bindings)) {
                    $bindings[$key] = true;
                }
            }
        } while ($bindings !== $before);

        return $bindings;
    }

    /** Nullable and union types retain the transfer dependency. */
    private static function hasTransferType(?Node $type): bool
    {
        return $type !== null && (new NodeFinder())->findFirst([$type], static fn(Node $node): bool
            => $node instanceof Node\Name && $node->toString() === FileTransfer::class) !== null;
    }

    /**
     * Recognizes the transfer type, a new instance or a known receiver.
     * @param array<string, true> $bindings
     */
    private static function isTransfer(Node $node, array $bindings): bool
    {
        if ($node instanceof Node\Name) {
            return $node->toString() === FileTransfer::class;
        }
        if ($node instanceof Node\Expr\New_) {
            return $node->class instanceof Node\Name && $node->class->toString() === FileTransfer::class;
        }
        $key = self::bindingKey($node);

        return $key !== null && isset($bindings[$key]);
    }

    /** Names identify receivers independently of their spelling at the injection site. */
    private static function bindingKey(Node $node): ?string
    {
        if ($node instanceof Node\Expr\Variable && is_string($node->name)) {
            return '$' . $node->name;
        }
        if ($node instanceof Node\Expr\PropertyFetch && $node->name instanceof Node\Identifier
            && $node->var instanceof Node\Expr\Variable && $node->var->name === 'this') {
            return '$this->' . $node->name->toString();
        }
        if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier
            && $node->var instanceof Node\Expr\Variable && $node->var->name === 'this') {
            return '$this->' . $node->name->toString() . '()';
        }

        return null;
    }
}
