<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Files\FileTransfer;
use App\Core\Files\TitleCutRules;
use App\Core\Files\TitleFolderCut;
use App\Core\Files\WholeWordFit;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarFolderListing;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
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
 * by its name, and a shorter name can match another work. {@see KeptTitleFolderMove} has the media
 * manager move the folder and keeps the shorter name on purpose, so Rename Title Folders to Match
 * Media Manager never gives the long name back.
 */
class TitleFolderShortening
{
    /** @var array<string, TitleFolderPlan> Each title's plan this run, by the on-disk key of its folder. */
    private array $plans = [];

    /** @var array<string, string> Each folder this run moved, by its normalized old path, with its new path. */
    private array $moved = [];

    /** @var array<string, string> The folder each media manager had not finished moving when the run stopped waiting, by the media manager's name. */
    private array $unfinished = [];

    public function __construct(
        private readonly TitlePathResolver $titlePaths,
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly KeptTitleFolderMove $folderMove,
        private readonly ShortenedFileNameRepository $shortenedNames,
        private readonly RenamedNameFitter $fitter,
        private readonly SidecarFiles $sidecarFiles,
        private readonly ResultHandler $resultHandler,
        private readonly ShorterFolderNameId $shorterNameId,
    ) {}

    /** Forgets the plans and moves of the last run, because the task object outlives a run. */
    public function reset(): void
    {
        $this->plans = [];
        $this->moved = [];
        $this->unfinished = [];
    }

    /**
     * The folder of this run that the media manager did not finish moving in time, or null when it
     * finished every one. It makes one move at a time, so a request for another would only wait
     * behind that one.
     */
    public function unfinishedMove(string $manager): ?string
    {
        return $this->unfinished[$manager] ?? null;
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
     * holds the title, through {@see KeptTitleFolderMove}. The media servers are told of a moved
     * folder when `$askMediaServers` says so. The plan says afterwards whether the folder moved,
     * and why not.
     */
    public function move(TitleFolderPlan $plan, bool $dryRun, bool $askMediaServers): TitleFolderPlan
    {
        if (!$plan->changes() || $plan->state !== TitleFolderPlan::PLANNED || $plan->newName === null || $plan->asked) {
            return $plan;
        }
        $plan->asked = true;
        $result = $this->folderMove->move($plan->titlePath, $plan->newName, MediaTitleFolderChoice::REASON_SHORTENED, $plan->manager, $dryRun, $askMediaServers);
        if ($result->isUnfinished) {
            $this->unfinished[$plan->manager] = $plan->oldName();
        }
        if ($result->keepsName()) {
            return $plan->keptBecause($result->keptReason);
        }
        $plan->newTitlePath = $result->newTitlePath;
        if ($result->moved) {
            $plan->state = TitleFolderPlan::MOVED;
            $this->moved[$plan->titlePath] = $plan->newTitlePath;
        }

        return $plan;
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
        if ($context === null || $this->folderMove->renamerFor($titlePath) === null) {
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
     * The folder itself in another letter case is no other folder.
     */
    private function takenBy(string $titlePath, string $newTitlePath, string $manager): ?string
    {
        $newName = basename($newTitlePath);
        if (FileTransfer::isTakenByAnother($titlePath, $newTitlePath)) {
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
     * or null when it carries one.
     */
    private function withoutAnId(string $titlePath, string $managerType, string $manager): ?string
    {
        $reason = $this->shorterNameId->missing($titlePath, ConnectionTypes::find($managerType)?->libraryKind);
        if ($reason === null) {
            return null;
        }
        $advice = $this->shorterNameId->adviceFor($titlePath, $managerType, $manager);

        return $advice === null ? $reason : $reason . '. ' . $advice . ', and give the folder its new name with Rename Title Folders to Match Media Manager';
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
