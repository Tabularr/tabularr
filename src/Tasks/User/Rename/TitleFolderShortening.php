<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Files\FileTransfer;
use App\Core\Files\RemoteRenameWait;
use App\Core\Files\TitleCutRules;
use App\Core\Files\TitleFolderCut;
use App\Core\Files\WholeWordFit;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarFolderListing;
use App\Library\Scanner\FolderIdParser;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaServer\MediaServerFolderIds;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\User\Manage\MovedAlong;

/**
 * The Shorten the Title Folder option of Shorten Long Paths for Windows: it shortens the title in a
 * title folder's name, through Sonarr or Radarr, for the files that cannot fit with their own names
 * cut to their floors.
 *
 * A title is planned once per run. Every video below its folder is measured, and the folder loses
 * the most characters any of them needs, cut by {@see TitleFolderCut}, so the year and the tags in
 * brackets or braces stay and no season folder, library root, or other folder changes. A title no
 * Sonarr or Radarr holds keeps its folder, and so does a folder whose name carries no ID tag that
 * every media server showing its library reads, because a media server matches a folder with no ID
 * by its name, and a shorter name can match another work. The media manager moves the folder with `moveFiles`, as
 * Rename Title Folders to Match Media Manager has it move one, so it holds the new path. The new
 * name is kept on purpose before the request is sent, so a run stopped at any point leaves the
 * folder either moved with its name kept or not moved at all, and Rename Title Folders to Match
 * Media Manager never gives the long name back. The run then waits until this host sees the folder
 * at its new path, moves the stored paths of the title and its files to it, so each keeps its ID
 * and its history, and tells the media servers, which keep each file's watch state and added date.
 */
class TitleFolderShortening
{
    /** @var array<string, TitleFolderPlan> Each title's plan this run, by the on-disk key of its folder. */
    private array $plans = [];

    /** @var array<string, string> Each folder this run moved, by its normalized old path, with its new path. */
    private array $moved = [];

    public function __construct(
        private readonly TitlePathResolver $titlePaths,
        private readonly MediaManagerPathRouter $router,
        private readonly MediaManagerFolderRenamers $folderRenamers,
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly RemoteRenameWait $remoteRenameWait,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly MediaTitleFolderChoiceRepository $folderChoices,
        private readonly ShortenedFileNameRepository $shortenedNames,
        private readonly MediaLocationMoveRepository $storedPaths,
        private readonly MediaWriteTransaction $writeTransaction,
        private readonly RenamedNameFitter $fitter,
        private readonly SidecarFiles $sidecarFiles,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MediaServerFolderIds $folderIds,
    ) {}

    /** Forgets the plans and moves of the last run, because the task object outlives a run. */
    public function reset(): void
    {
        $this->plans = [];
        $this->moved = [];
    }

    /** @return list<TitleFolderPlan> Each title planned this run, in the order it was planned. */
    public function plans(): array
    {
        return array_values($this->plans);
    }

    /** The plan of the title whose folder holds `$path`, or null when none was made this run. */
    public function planOf(string $path): ?TitleFolderPlan
    {
        $titlePath = $this->titlePaths->getTitlePath($path);

        return $titlePath === '' ? null : ($this->plans[PathNormalizer::onDiskKey($titlePath)] ?? null);
    }

    /**
     * Where `$path` is now, when this run moved its title folder or it is that folder, or null
     * when the run did not move it.
     */
    public function relocated(string $path): ?string
    {
        $normalized = PathNormalizer::normalize($path);
        foreach ($this->moved as $old => $new) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($old, $normalized)) {
                return $new . substr($normalized, strlen($old));
            }
        }

        return null;
    }

    /**
     * Where the file at `$path` is, or in a dry run would be, once its title folder has the plan's
     * new name.
     */
    public static function pathUnder(TitleFolderPlan $plan, string $path): string
    {
        $old = PathNormalizer::normalize($plan->titlePath);

        return $plan->newTitlePath . substr(PathNormalizer::normalize($path), strlen($old));
    }

    /**
     * The plan of the title whose folder holds `$path`, made now when the run has none: the name
     * that makes room for every video of the title, and the media manager that would move it, or
     * why the folder keeps its name. Nothing is sent, even in a real run.
     */
    public function plan(string $path, int $pathLimit, TitleCutRules $rules, int $folderFloor): TitleFolderPlan
    {
        $titlePath = $this->titlePaths->getTitlePath($path);
        if ($titlePath === '') {
            return TitleFolderPlan::kept(dirname($path), 'the file is not inside a title folder');
        }
        $key = PathNormalizer::onDiskKey($titlePath);
        if (isset($this->plans[$key])) {
            return $this->plans[$key];
        }

        $plan = $this->planTitle(PathNormalizer::normalize($titlePath), $pathLimit, $rules, $folderFloor);
        $this->plans[$key] = $plan;

        return $plan;
    }

    /**
     * Asks the media manager to move the planned folder, or in a dry run asks it only whether it
     * holds the title. In a real run the new name is kept on purpose first, and once the media
     * manager has moved the folder and this host sees it, the stored paths of the title and its
     * files follow it, and then the media servers are told when `$askMediaServers` says so. The
     * plan says afterwards whether the folder moved, and why not.
     */
    public function move(TitleFolderPlan $plan, bool $dryRun, bool $askMediaServers): TitleFolderPlan
    {
        if (!$plan->changes() || $plan->state !== TitleFolderPlan::PLANNED || $plan->newName === null || $plan->asked) {
            return $plan;
        }
        $plan->asked = true;
        $renamer = $this->renamerFor($plan->titlePath);
        if ($renamer === null) {
            return $plan->keptBecause('no Sonarr or Radarr holds its title');
        }
        $before = null;
        if (!$dryRun) {
            // The name is kept before the request, so a run stopped after it leaves the folder
            // moved with its name kept. The mark the title had is read first, so a request the
            // media manager answers without moving anything gives it back.
            $found = $this->folderChoices->findForTitlePath($plan->titlePath)->log($this->resultHandler, __METHOD__);
            $kept = $found->isFailure() ? $found : $this->folderChoices->keepShortened($plan->titlePath, $plan->newName, '', DbClock::now())->log($this->resultHandler, __METHOD__);
            if ($kept->isFailure()) {
                return $plan->keptBecause('Tabularr could not record its new name as one kept on purpose, so it did not ask ' . $plan->manager . ' to move it');
            }
            $before = $found->getValue();
        }

        $requested = $renamer->moveTitleFolder($plan->titlePath, $plan->newName)->log($this->resultHandler, __METHOD__);
        if ($requested->isFailure()) {
            $this->giveBackChoice($plan, $dryRun, $before);

            return $plan->keptBecause($plan->manager . ' did not move it: ' . $requested->getMessage());
        }
        // getStatus() rather than isNoOp(): the isFailure() guard above narrows the Result past a
        // no-op for PHPStan, which then deems the check impossible.
        if ($requested->getStatus() === ResultStatus::NoOp) {
            $this->giveBackChoice($plan, $dryRun, $before);

            return $plan->keptBecause($plan->manager . ' holds its title at another folder');
        }
        $rename = $requested->getValue();
        if ($rename->newTitlePath !== '') {
            $plan->newTitlePath = PathNormalizer::normalize($rename->newTitlePath);
        }
        if ($dryRun) {
            return $plan;
        }
        if ($rename->managerId !== '') {
            $this->folderChoices->keepShortened($plan->titlePath, $plan->newName, $rename->managerId, DbClock::now())->log($this->resultHandler, __METHOD__);
        }

        return $this->awaitMove($plan, $renamer, $rename, $askMediaServers);
    }

    /**
     * Gives the title back the mark it had before a real run kept the shortened name, or no mark
     * when it had none, once the media manager answered without moving the folder. A request it
     * accepted keeps the shortened name even when the move does not finish in time, because the
     * media manager can still move the folder after the run gives up waiting.
     */
    private function giveBackChoice(TitleFolderPlan $plan, bool $dryRun, ?MediaTitleFolderChoice $before): void
    {
        if ($dryRun || $plan->newName === null) {
            return;
        }
        $restored = $before === null
            ? $this->folderChoices->forgetShortened($plan->titlePath, $plan->newName)
            : $this->folderChoices->keep($before->mediaTitleId, $before->folderName, $before->managerId, $before->keptAt, $before->reason);
        $restored->log($this->resultHandler, __METHOD__);
    }

    /** The folder's plan once the media manager answered a request that moves it. */
    private function awaitMove(TitleFolderPlan $plan, MediaManagerFolderRenamer $renamer, MediaManagerFolderRename $rename, bool $askMediaServers): TitleFolderPlan
    {
        $sameFolder = FileTransfer::isCaseOnlyRename($plan->titlePath, $plan->newTitlePath);
        if ($rename->state === MediaManagerFolderRenameState::Requested) {
            $done = $renamer->awaitTitleFolderMove($rename)->log($this->resultHandler, __METHOD__);
            // A media manager that took the request and could not be asked whether the move
            // finished may have moved the folder all the same, so the disk decides, because a
            // folder already at its new path is a title whose rows have to follow it. A change of
            // letter case alone shows no difference on a file system that ignores case, so it
            // is kept.
            if (!$done->isSuccess() && ($sameFolder || !$this->remoteRenameWait->seenNow($plan->titlePath, $plan->newTitlePath))) {
                return $plan->keptBecause($plan->manager . ' was asked to move it, and did not finish: ' . $done->getMessage());
            }
        }
        $seen = $sameFolder ? is_dir(WindowsLongPath::forPhp($plan->newTitlePath)) : $this->remoteRenameWait->untilSeen($plan->titlePath, $plan->newTitlePath);
        if (!$seen) {
            return $plan->keptBecause($plan->manager . ' finished, and the folder is not at its new path');
        }
        $plan->state = TitleFolderPlan::MOVED;
        $this->moved[$plan->titlePath] = $plan->newTitlePath;
        $this->moveStoredPaths($plan->titlePath, $plan->newTitlePath);
        if ($askMediaServers && $this->broadcaster->mediaServerTakesChanges($plan->titlePath)) {
            $this->broadcaster->afterMediaManagerMovedFolder($plan->titlePath, $plan->newTitlePath);
        }

        return $plan;
    }

    /**
     * Moves every stored path at or under the old title folder to the new one in one transaction,
     * as a media location move does, so the title, its files, their kept names and their history
     * keep their IDs. It runs before the media servers are told, because a media server's answer
     * about a folder the library does not hold yet would add a second title there. A title that
     * already stands at the new folder, which a scan the folder watcher started can add, keeps the
     * rows where they are, because two titles cannot share one folder, and a warning says so.
     */
    private function moveStoredPaths(string $oldTitlePath, string $newTitlePath): void
    {
        $category = LogCategory::forClass(self::class);
        $move = MediaLocationMove::fromInput($oldTitlePath, $newTitlePath)->log($this->resultHandler, __METHOD__);
        if ($move->isFailure()) {
            return;
        }
        $conflicts = $this->storedPaths->conflictsUnder($newTitlePath)->log($this->resultHandler, __METHOD__);
        if ($conflicts->isFailure()) {
            return;
        }
        $standing = $conflicts->getValue();
        if ($standing['titles'] > 0 || $standing['live_files'] > 0 || $standing['library_paths'] > 0) {
            $this->logger->warning(sprintf(
                'The library already holds a title at "%s", so the title at "%s" keeps its stored paths. Scan & Update the library, or merge the two titles, to bring its files and history together.',
                LogText::path($newTitlePath),
                LogText::path($oldTitlePath),
            ), $category);
            return;
        }

        $location = $move->getValue();
        $rewritten = $this->writeTransaction->run(fn(): Result => $this->storedPaths->rewrite($location));
        if (!$rewritten instanceof Result) {
            $this->logger->error(sprintf('The stored paths under "%s" were not moved to "%s", because the write did not commit.', LogText::path($oldTitlePath), LogText::path($newTitlePath)), $category);
            return;
        }
        $rewritten->log($this->resultHandler, __METHOD__);
    }

    /** The plan of one title, measured over every video below its folder. */
    private function planTitle(string $titlePath, int $pathLimit, TitleCutRules $rules, int $folderFloor): TitleFolderPlan
    {
        $context = $this->pathContexts->contextFor($titlePath);
        $manager = $context?->displayName() ?? '';
        [$loss, $helped] = $this->roomNeeded($titlePath, $pathLimit, $rules);
        if ($helped === []) {
            return TitleFolderPlan::kept($titlePath, 'a shorter folder does not help any of its files', $manager);
        }
        $newName = TitleFolderCut::cut(basename($titlePath), $loss, $folderFloor);
        if ($newName === null) {
            return TitleFolderPlan::kept($titlePath, TitleFolderCut::split(basename($titlePath))[1] === ''
                ? 'its name has no year or tag after its title, so a cut would end the name in a dot, which Windows keeps in no folder name'
                : sprintf(
                    'its files need it to lose %s, and its title would then keep fewer characters than the %d of Fewest Characters Kept in the Folder\'s Title',
                    CountFormatter::withNoun($loss, 'character', 'characters'),
                    $folderFloor,
                ), $manager);
        }
        if ($context === null || $this->renamerFor($titlePath) === null) {
            return TitleFolderPlan::kept($titlePath, 'no Sonarr or Radarr holds its title');
        }
        $noId = $this->withoutAnId($titlePath, $context->type, $manager);
        if ($noId !== null) {
            return TitleFolderPlan::kept($titlePath, $noId, $manager);
        }
        $newTitlePath = PathNormalizer::join(dirname($titlePath), $newName);
        $taken = $this->takenBy($titlePath, $newTitlePath, $manager);
        if ($taken !== null) {
            return TitleFolderPlan::kept($titlePath, $taken, $manager);
        }

        return new TitleFolderPlan(
            titlePath   : $titlePath,
            state       : TitleFolderPlan::PLANNED,
            newName     : $newName,
            manager     : $manager,
            helped      : $helped,
            newTitlePath: $newTitlePath,
        );
    }

    /**
     * Why the folder keeps its name when its shorter name is taken, by a folder or file already
     * beside it or by the shorter name of another title folder this run plans, or null when the
     * name is free. Sonarr and Radarr move a folder onto one that is already there by moving its
     * files into it and replacing any file of the same name, and two titles cannot share a folder.
     * A name that differs from the folder's own only in letter case is the folder itself.
     */
    private function takenBy(string $titlePath, string $newTitlePath, string $manager): ?string
    {
        $newName = basename($newTitlePath);
        if (!FileTransfer::isCaseOnlyRename($titlePath, $newTitlePath) && file_exists(WindowsLongPath::forPhp($newTitlePath))) {
            return sprintf('a folder or file named "%s" is already beside it, and %s would move the files into that folder and replace any file of the same name', $newName, $manager);
        }
        $key = PathNormalizer::onDiskKey($newTitlePath);
        foreach ($this->plans as $other) {
            if ($other->state === TitleFolderPlan::PLANNED && PathNormalizer::onDiskKey($other->newTitlePath) === $key) {
                return sprintf('the title folder "%s" of this run would take the same shorter name "%s", and two titles cannot share a folder', $other->oldName(), $newName);
            }
        }

        return null;
    }

    /**
     * Why the folder keeps its name when its name carries no ID tag that every media server
     * showing its library reads, with how to add one through the media manager's folder format,
     * or null when it carries one. A library no media server shows needs any ID tag
     * {@see FolderIdParser} reads, because the next media server added, and Tabularr's own scan,
     * would otherwise match the shorter name by its words.
     */
    private function withoutAnId(string $titlePath, string $managerType, string $manager): ?string
    {
        $descriptor = ConnectionTypes::find($managerType);
        $kind = $descriptor?->libraryKind;
        $servers = $kind === null ? [] : $this->folderIds->serversWithoutAnId($titlePath, $kind);
        if ($servers === [] && FolderIdParser::carriesId($titlePath)) {
            return null;
        }
        if ($servers === []) {
            $reason = 'its folder name holds no ID, so a media server could match the shorter folder name to another work';
            $servers = [['name' => '', 'tags' => ['{tvdb-', '{tmdb-', '{imdb-']]];
        } else {
            $names = array_column($servers, 'name');
            $reason = sprintf(
                'its folder name holds no ID that %s %s, so %s could match the shorter folder name to another work',
                ListWords::bounded($names),
                count($names) === 1 ? 'reads' : 'read',
                match (count($names)) {
                    1       => $names[0],
                    2       => 'either',
                    default => 'any of them',
                },
            );
        }
        if ($descriptor?->folderFormatName === null) {
            return $reason;
        }
        $examples = [];
        foreach ($servers as $server) {
            $example = self::idTagExample($server['tags'], $descriptor->folderIdTokens);
            if ($example !== null) {
                $examples[$example][] = $server['name'];
            }
        }
        if ($examples === []) {
            return $reason;
        }
        $shown = [];
        foreach ($examples as $example => $names) {
            $shown[] = count($examples) === 1 || $names === [''] ? $example : $example . ' for ' . ListWords::bounded($names);
        }

        return sprintf(
            '%s. Add the ID to the %s in %s\'s Media Management settings, such as %s, and give the folder its new name with Rename Title Folders to Match Media Manager',
            $reason,
            $descriptor->folderFormatName,
            $manager,
            ListWords::bounded($shown),
        );
    }

    /**
     * The ID tag a media server reads, in the first of its spellings that the media manager has a
     * token for, as the folder format writes it, such as `{tvdb-{TvdbId}}`, or null when the media
     * manager has no token for any ID the server reads. The manager's tokens come in the order a
     * folder's name best carries them.
     *
     * @param list<string> $tags
     * @param array<string, string> $tokens
     */
    private static function idTagExample(array $tags, array $tokens): ?string
    {
        foreach ($tokens as $provider => $token) {
            foreach ($tags as $tag) {
                if (preg_match('/^[\[{]' . preg_quote($provider, '/') . '(id)?[-=]$/', $tag) === 1) {
                    return $tag . $token . ($tag[0] === '{' ? '}' : ']');
                }
            }
        }

        return null;
    }

    /**
     * The most characters any video below the title folder needs the folder to lose to fit, with
     * its name cut to its floors, and the on-disk key of each video a folder that much shorter lets
     * fit. A video that fits already, a name past the name limit, and a name never cut need nothing
     * a folder gives.
     *
     * @return array{int, array<string, true>}
     */
    private function roomNeeded(string $titlePath, int $pathLimit, TitleCutRules $rules): array
    {
        $loss = 0;
        $helped = [];
        $listing = new SidecarFolderListing();
        $videos = array_values(array_filter(
            SidecarFiles::withoutSidecars(MovedAlong::filesBelow($titlePath)),
            static fn(string $path): bool => SidecarFiles::isVideo(basename($path)),
        ));
        foreach ($videos as $path) {
            $fit = $this->fitter->shorten($path, $pathLimit, $rules, $listing);
            if ($fit->fits() || !self::folderCanHelp($fit)) {
                continue;
            }
            $loss = max($loss, $fit->titleCanBeCut() || $fit->showTitleCut() ? $fit->lossAtFloors() : $fit->lossForWholeName());
            $helped[PathNormalizer::onDiskKey($path)] = true;
        }

        return [$loss, $helped];
    }

    /** Whether a shorter folder can let a name fit that cannot fit now, which it cannot for a sidecar, a name that is not UTF-8, or a name past the name limit. */
    public static function folderCanHelp(WholeWordFit $fit): bool
    {
        return !$fit->neverCut && !$fit->notUtf8 && !$fit->pastNameLimit();
    }

    private function renamerFor(string $titlePath): ?MediaManagerFolderRenamer
    {
        $renamer = $this->router->serviceFor($this->folderRenamers, $titlePath, 'moveTitleFolder');

        return $renamer instanceof MediaManagerFolderRenamer ? $renamer : null;
    }

    /**
     * The fit of the file at `$path` once its title folder has the plan's new name, measured with
     * the sidecars it has now, for a dry run, where the folder does not move.
     */
    public function fitUnder(TitleFolderPlan $plan, string $path, int $pathLimit, TitleCutRules $rules): WholeWordFit
    {
        $newPath = self::pathUnder($plan, $path);
        $listing = new SidecarFolderListing();
        $names = $this->sidecarFiles->folderNames(dirname($path))->log($this->resultHandler, __METHOD__);
        $listing->remember(dirname($newPath), $names->isSuccess() ? $names->getValue() : []);

        return $this->fitter->shorten($newPath, $pathLimit, $rules, $listing);
    }

    /**
     * Records that the file now at `$path`, which was at `$previousPath`, got its name from the
     * task, so Rename Files in Media Manager does not give it the long name back.
     *
     * @return Result<int>
     */
    public function recordShortened(string $path, string $previousPath): Result
    {
        return $this->shortenedNames->record($path, $previousPath, DbClock::now());
    }
}
