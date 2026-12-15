<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Model\MediaKind;
use App\Config\Model\NamingFormat;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\FilenameTemplate;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\NamingFormats;
use App\Library\Rename\RepeatedYear;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextSource;
use App\Library\Scanner\FolderIdParser;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaServer\MediaServerFolderIds;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MetadataProvider\SearchMatchHolds;

/**
 * Renames a title folder that no Sonarr or Radarr root folder holds with the Naming Formats on the
 * File Naming page: a series folder with the Series Folder Format, a movie folder with the Movie
 * Folder Format, and, when asked, each numbered season folder inside a series folder with the
 * Season Folder Format. Rename Title Folders from Template and the folder option of Rename from
 * Template both use it.
 *
 * A title a Sonarr or Radarr root folder holds keeps its folder, because that media manager would
 * lose the title, and Rename Title Folders to Match Media Manager renames it through the media
 * manager. A folder that still has a name kept on purpose, or a name that Shorten Long Paths for
 * Windows or one of the {@see TitleFolderNameOptions} gave it, keeps it unless the run renames kept
 * names or works an option's name out again. A year that stands twice in the new name is kept once,
 * as {@see RepeatedYear} says. A new name that loses an ID tag a
 * media server matches the folder by is refused, because the server would match the folder by its
 * name and could match another work, while a folder that had no ID tag loses nothing by a better
 * name. A folder or file already at the new name fails the title, and a `Specials` folder keeps
 * its name, because the Season Folder Format names numbered seasons.
 *
 * Every file below the folder is checked for use before the folder moves, when the run checks
 * file use, so a folder never moves while another program writes one of its files. The folder
 * moves through {@see FileTransfer::renameFolder()}, the stored paths of the title and its files
 * follow it in one transaction, as a media location move does, so each keeps its ID and history,
 * and then the media servers that show the library are asked to scan the new folder.
 */
class TitleFolderTemplateRename
{
    /** The season number of a numbered season folder, as in `Season 01` or `S1`. */
    private const string NUMBERED_SEASON = '/^[A-Za-z]+\s*(\d+)$/';

    public function __construct(
        private readonly TitlePathResolver $titlePaths,
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly MediaTitleFolderChoiceRepository $folderChoices,
        private readonly NamingFormats $namingFormats,
        private readonly TemplateContextSource $contexts,
        private readonly MediaServerFolderIds $folderIds,
        private readonly ShorterFolderNameId $shorterNameId,
        private readonly FileTransfer $fileTransfer,
        private readonly TitleFolderFileUse $fileUse,
        private readonly MediaLocationMoveRepository $storedPaths,
        private readonly MediaWriteTransaction $writeTransaction,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly SearchMatchHolds $searchMatchHolds,
    ) {}

    /** The title folder of the file at `$path`, or '' when it sits in a library root or outside every library. */
    public function titlePathOf(string $path): string
    {
        return $this->titlePaths->getTitlePath($path);
    }

    /**
     * What the title folder at `$titlePath` needs, with the library records of `$mediaFileIds`, its
     * files in the run, filling the format in. `$nameOptions` are the options of the run that
     * change the name the format gives, or null for a task that has none. Nothing changes on the
     * disk.
     *
     * @param list<int> $mediaFileIds
     */
    public function plan(string $titlePath, array $mediaFileIds, bool $renameKept, bool $renameSeasons, ?TitleFolderNameOptions $nameOptions = null): TitleFolderTemplatePlan
    {
        if ($titlePath === '') {
            return TitleFolderTemplatePlan::keeps('', TitleFolderTemplateState::NoTitleFolder);
        }
        $titlePath = PathNormalizer::normalize($titlePath);
        $context = $this->pathContexts->contextFor($titlePath);
        if ($context !== null) {
            return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::Managed, manager: $context->displayName());
        }
        if (!$renameKept) {
            $found = $this->folderChoices->findForTitlePath($titlePath)->log($this->resultHandler, __METHOD__);
            $keep = $found->isSuccess() ? $found->getValue() : null;
            if ($keep !== null && $keep->folderName === basename($titlePath) && $nameOptions?->workOutAgain($keep) !== true) {
                $option = $keep->givenByOptions();

                return match (true) {
                    $option !== null     => TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::GivenByOption, $option),
                    $keep->isShortened() => TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::Shortened),
                    default              => TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::Kept),
                };
            }
        }

        $ids = array_values(array_filter($mediaFileIds, static fn(int $id): bool => $id > 0));
        $context = $ids === [] ? null : $this->contextOf($ids[0], [NamingFormat::SeriesFolder, NamingFormat::MovieFolder, NamingFormat::SeasonFolder]);
        if ($context === null) {
            return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::NotInLibrary);
        }
        $held = $this->searchMatchHolds->heldByFile($ids[0])->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::LibraryUnread, $held->getMessage());
        }
        if ($held->getValue() !== []) {
            return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::MatchNotConfirmed, SearchMatchHolds::namesText($held->getValue()));
        }
        $titleFormat = $this->namingFormats->titleFolderFormatFor($context->scope);
        if ($titleFormat === null) {
            return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::NoFormat);
        }

        $newName = $this->render($this->namingFormats->format($titleFormat), $context);
        if ($newName['name'] === null) {
            return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::FormatGivesNoName, $titleFormat->label() . ': ' . $newName['reason']);
        }
        $given = RepeatedYear::keptOnce($newName['name']);
        $name = $nameOptions === null ? $given : $nameOptions->nameFor($given);
        $reason = $nameOptions === null ? '' : $nameOptions->reasonFor($given);
        $seasons = [];
        if ($renameSeasons && $context->scope === MediaKind::Series) {
            $seasons = $this->seasonRenames($titlePath, $context);
            if ($seasons instanceof TitleFolderTemplatePlan) {
                return $seasons;
            }
        }
        $plan = new TitleFolderTemplatePlan($titlePath, TitleFolderTemplateState::Changes, $name, $seasons, keepReason: $reason);
        if (!$plan->renamesTitleFolder() && $seasons === []) {
            return new TitleFolderTemplatePlan($titlePath, TitleFolderTemplateState::AlreadyNamed, keepReason: $reason);
        }
        if ($plan->renamesTitleFolder()) {
            $newTitlePath = $plan->newTitlePath();
            if (!FileTransfer::isCaseOnlyRename($titlePath, $newTitlePath) && file_exists(WindowsLongPath::forPhp($newTitlePath))) {
                return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::TargetExists, 'A folder or file named ' . LogText::name($plan->newName ?? '') . ' is already beside the title folder.');
            }
            $standing = $this->libraryHoldsAt($titlePath, $newTitlePath, 'title folder');
            if ($standing !== null) {
                return $standing;
            }
            $noId = MediaTitleFolderChoice::cutsTheTitle($reason) ? $this->shorterNameId->missing($newTitlePath, $context->scope) : null;
            if ($noId !== null) {
                return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::NoIdToShorten, sprintf(
                    'The title folder keeps its name, because %s. The %s on the File Naming settings page writes the ID, such as %s, once the library knows it.',
                    $noId,
                    $titleFormat->label(),
                    self::idExample($context->scope),
                ));
            }
            $dropped = $this->droppedId($titlePath, $newTitlePath, $context->scope, $titleFormat);
            if ($dropped !== null) {
                return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::DropsId, $dropped);
            }
        }

        return $plan;
    }

    /**
     * Marks the plan InUse when a file below its title folder is in use, naming the first one
     * found, and says whether one was. A free folder leaves the plan as it is.
     */
    public function holdIfInUse(TitleFolderTemplatePlan $plan): bool
    {
        if ($plan->state !== TitleFolderTemplateState::Changes) {
            return false;
        }
        $found = $this->fileUse->firstInUse($plan->titlePath);
        if ($found === null) {
            return false;
        }
        $plan->state = TitleFolderTemplateState::InUse;
        $plan->inUsePath = $found['path'];
        $plan->inUseVerdict = $found['verdict'];
        $this->logger->info('Deferred the title folder ' . LogText::path($plan->titlePath) . ': ' . TitleFolderFileUse::sentence($found['path'], $found['verdict']), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Keeps the name the folder has or is about to get on purpose, when an option gave it, so a
     * later run that has the option off does not give the format's name back, and takes such a mark
     * off a folder whose name no option changes any more. It writes to the library, so a dry run
     * never calls it.
     *
     * @return Result<int>
     */
    public function keepName(TitleFolderTemplatePlan $plan): Result
    {
        $name = $plan->newName ?? basename($plan->titlePath);
        if ($plan->keepReason !== '') {
            return $this->folderChoices->keepGivenName($plan->titlePath, $name, '', $plan->keepReason, DbClock::now());
        }
        $found = $this->folderChoices->findForTitlePath($plan->titlePath)->log($this->resultHandler, __METHOD__);
        $keep = $found->isSuccess() ? $found->getValue() : null;
        if ($keep === null || $keep->givenByOptions() === null || $keep->folderName !== $name) {
            return Result::successWithInt(0, 'No option gave the folder its name.', LogLevel::Debug);
        }

        return $this->folderChoices->forgetGivenName($plan->titlePath, $name, $keep->reason);
    }

    /** Gives the title back the mark it had before {@see keepName()}, or none, once its folder did not move. */
    private function giveBackChoice(TitleFolderTemplatePlan $plan, ?MediaTitleFolderChoice $before): void
    {
        if ($plan->keepReason === '' || $plan->newName === null) {
            return;
        }
        $restored = $before === null
            ? $this->folderChoices->forgetGivenName($plan->titlePath, $plan->newName, $plan->keepReason)
            : $this->folderChoices->keep($before->mediaTitleId, $before->folderName, $before->managerId, $before->keptAt, $before->reason);
        $restored->log($this->resultHandler, __METHOD__);
    }

    /**
     * Renames the planned folders on the disk: the title folder first, then each season folder in
     * it, and moves the stored paths after each, then asks the media servers about the new title
     * folder when `$askMediaServers` says so. A move that fails leaves the folders that already
     * moved where they are, with their stored paths.
     *
     * @return Result<TitleFolderTemplatePlan>
     */
    public function move(TitleFolderTemplatePlan $plan, bool $askMediaServers): Result
    {
        if ($plan->state !== TitleFolderTemplateState::Changes) {
            return Result::noOp('The title folder keeps its name.')->withCategory(LogCategory::forClass(self::class));
        }
        $titlePath = $plan->titlePath;
        $newTitlePath = $plan->newTitlePath();
        // An option's name is kept before the folder moves, so a run stopped in between leaves the
        // folder with a mark that matches no folder, or moved with its name kept.
        $before = $this->folderChoices->findForTitlePath($titlePath)->log($this->resultHandler, __METHOD__);
        $kept = $before->isFailure() ? $before : $this->keepName($plan)->log($this->resultHandler, __METHOD__);
        if ($plan->keepReason !== '' && $kept->isFailure()) {
            return Result::databaseFailure('The new folder name could not be recorded as one kept on purpose.')->withCause($kept)->withCategory(LogCategory::forClass(self::class));
        }
        if ($plan->renamesTitleFolder()) {
            $renamed = $this->fileTransfer->renameFolder($titlePath, $newTitlePath)->log($this->resultHandler, __METHOD__);
            if ($renamed->isFailure()) {
                $this->giveBackChoice($plan, $before->isSuccess() ? $before->getValue() : null);

                return Result::fileSystemFailure('The title folder ' . LogText::path($titlePath) . ' was not renamed.')->withCause($renamed)->withCategory(LogCategory::forClass(self::class));
            }
            $plan->moved = true;
            $this->moveStoredPaths($titlePath, $newTitlePath);
        }
        foreach ($plan->seasons as $season) {
            $old = $newTitlePath . substr($season['old'], strlen($titlePath));
            $new = dirname($old) . '/' . $season['new'];
            $renamed = $this->fileTransfer->renameFolder($old, $new)->log($this->resultHandler, __METHOD__);
            if ($renamed->isFailure()) {
                return Result::fileSystemFailure('The season folder ' . LogText::path($old) . ' was not renamed.')->withCause($renamed)->withCategory(LogCategory::forClass(self::class));
            }
            $plan->moved = true;
            $this->moveStoredPaths($old, $new);
        }
        if ($askMediaServers && $this->broadcaster->mediaServerTakesChanges($newTitlePath)) {
            $this->broadcaster->afterTitleFolderRenamed($titlePath, $newTitlePath);
        }

        return Result::successWithObject($plan, $plan->summary(false) . '.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The new names of the numbered season folders inside the title folder, or the plan that keeps
     * the title when a season folder's new name is taken.
     *
     * @return list<array{old: string, new: string}>|TitleFolderTemplatePlan
     */
    private function seasonRenames(string $titlePath, TemplateContext $context): array|TitleFolderTemplatePlan
    {
        $format = $this->namingFormats->format(NamingFormat::SeasonFolder);
        $seasons = [];
        $names = [];
        foreach (@FolderListing::scan(WindowsLongPath::forPhp($titlePath)) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !is_dir(WindowsLongPath::forPhp($titlePath . '/' . $entry)) || !TitlePathResolver::isSeasonFolder($entry)
                || preg_match(self::NUMBERED_SEASON, $entry, $match) !== 1) {
                continue;
            }
            $rendered = $this->render($format, TemplateContext::fromArray(['season' => (int) $match[1]] + $context->values, $context->scope));
            if ($rendered['name'] === null) {
                return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::FormatGivesNoName, NamingFormat::SeasonFolder->label() . ': ' . $rendered['reason']);
            }
            $names[$entry] = $rendered['name'];
        }
        foreach ($names as $entry => $name) {
            if ($name === $entry) {
                continue;
            }
            $taken = isset($names[$name]) || (!FileTransfer::isCaseOnlyRename($titlePath . '/' . $entry, $titlePath . '/' . $name) && file_exists(WindowsLongPath::forPhp($titlePath . '/' . $name)));
            if ($taken) {
                return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::TargetExists, 'The season folder ' . LogText::name($entry) . ' would take the name ' . LogText::name($name) . ', which a folder or file in the title folder already has.');
            }
            $standing = FileTransfer::isCaseOnlyRename($titlePath . '/' . $entry, $titlePath . '/' . $name) ? null : $this->libraryHoldsAt($titlePath, $titlePath . '/' . $name, 'season folder');
            if ($standing !== null) {
                return $standing;
            }
            $seasons[] = ['old' => $titlePath . '/' . $entry, 'new' => $name];
        }

        return $seasons;
    }

    /**
     * The plan that keeps the title when the library still holds a title, a file, or a library
     * path at `$newPath`, or null when it holds none there. The folder must not move then, because
     * its stored paths could not follow it, and the next library scan would find its files missing
     * at the old folder and new at the new one. Such rows stand where a folder was once and is gone
     * from the disk, because a scan never deletes a title. `$what` names the folder, as "title folder".
     */
    private function libraryHoldsAt(string $titlePath, string $newPath, string $what): ?TitleFolderTemplatePlan
    {
        $conflicts = $this->storedPaths->conflictsUnder($newPath)->log($this->resultHandler, __METHOD__);
        if ($conflicts->isFailure()) {
            return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::LibraryUnread, 'The library could not be read to check that it holds nothing at the new ' . $what . ' name ' . LogText::name(basename($newPath)) . '.');
        }
        $standing = $conflicts->getValue();
        if ($standing['titles'] === 0 && $standing['live_files'] === 0 && $standing['library_paths'] === 0) {
            return null;
        }

        return TitleFolderTemplatePlan::keeps($titlePath, TitleFolderTemplateState::TargetExists, sprintf(
            'The library already holds a title at the folder name %s from a folder that is gone from the disk, so the folder keeps its name, because the library could not follow the move.',
            LogText::name(basename($newPath)),
        ));
    }

    /**
     * The library record of one file, loaded with the fields the formats read, or null when the
     * library has none.
     *
     * @param list<NamingFormat> $formats
     */
    private function contextOf(int $mediaFileId, array $formats): ?TemplateContext
    {
        $keys = FilenameTemplate::parse(implode(' ', array_map(fn(NamingFormat $format): string => $this->namingFormats->format($format), $formats)))->fieldKeys();
        $loaded = $this->contexts->load([$mediaFileId], $keys)->log($this->resultHandler, __METHOD__);

        return $loaded->isSuccess() ? ($loaded->getValue()[$mediaFileId] ?? null) : null;
    }

    /**
     * The folder name a format gives, or null with the reason when it gives none a folder can have.
     *
     * @return array{name: ?string, reason: string}
     */
    private function render(string $format, TemplateContext $context): array
    {
        $render = FilenameTemplateEngine::render($format, $context);
        if ($render->isSkip()) {
            return ['name' => null, 'reason' => $render->skipReason ?? 'the format gives no name'];
        }
        $name = rtrim(FilenameTemplateEngine::cleanFileName($render->stem ?? ''), ' .');
        if ($name === '' || $name === '.' || $name === '..' || PathNormalizer::holdsASeparator($name)) {
            return ['name' => null, 'reason' => 'the format gives an empty name'];
        }

        return ['name' => $name, 'reason' => ''];
    }

    /**
     * Why the new name may not be given, when it loses an ID tag that a media server showing the
     * library matches the folder by, or that Tabularr's scan reads where no media server shows it,
     * with how to add one to the format, or null when it loses none.
     */
    private function droppedId(string $titlePath, string $newTitlePath, ?MediaKind $kind, NamingFormat $format): ?string
    {
        if ($kind === null) {
            return null;
        }
        $before = array_column($this->folderIds->serversWithoutAnId($titlePath, $kind), 'tags', 'name');
        $after = array_column($this->folderIds->serversWithoutAnId($newTitlePath, $kind), 'tags', 'name');
        $lost = array_values(array_diff(array_keys($after), array_keys($before)));
        $example = self::idExample($kind);
        if ($lost !== []) {
            return sprintf(
                'The new folder name holds no ID that %s %s, and the folder name now holds one, so %s could match the new folder name to another work. Add the ID to the %s on the File Naming settings page, such as %s.',
                ListWords::bounded($lost),
                count($lost) === 1 ? 'reads' : 'read',
                count($lost) === 1 ? $lost[0] : 'they',
                $format->label(),
                $example,
            );
        }
        if ($before === [] && $after === [] && FolderIdParser::carriesId($titlePath) && !FolderIdParser::carriesId($newTitlePath)) {
            return sprintf(
                'The new folder name holds no ID, and the folder name now holds one, so a library scan could match the new folder name to another work. Add the ID to the %s on the File Naming settings page, such as %s.',
                $format->label(),
                $example,
            );
        }

        return null;
    }

    /** An ID tag a folder format can hold, as the format writes it. */
    private static function idExample(?MediaKind $kind): string
    {
        return $kind === MediaKind::Series ? '{tvdb-{TvdbId}}' : '{imdb-{ImdbId}}';
    }

    /**
     * Moves every stored path at or under the old folder to the new one in one transaction, as a
     * media location move does, so the title, its files, and their history keep their IDs. A folder
     * the library already holds a title at keeps the rows where they are, and a warning says so.
     */
    private function moveStoredPaths(string $oldPath, string $newPath): void
    {
        $category = LogCategory::forClass(self::class);
        $move = MediaLocationMove::fromInput($oldPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($move->isFailure()) {
            return;
        }
        $conflicts = $this->storedPaths->conflictsUnder($newPath)->log($this->resultHandler, __METHOD__);
        if ($conflicts->isFailure()) {
            return;
        }
        $standing = $conflicts->getValue();
        if ($standing['titles'] > 0 || $standing['live_files'] > 0 || $standing['library_paths'] > 0) {
            $this->logger->warning(sprintf(
                'The library already holds a title at "%s", so the folder renamed from "%s" keeps its stored paths. Scan & Update the library, or merge the two titles, to bring its files and history together.',
                LogText::path($newPath),
                LogText::path($oldPath),
            ), $category);
            return;
        }
        $location = $move->getValue();
        $rewritten = $this->writeTransaction->run(fn(): Result => $this->storedPaths->rewrite($location));
        if (!$rewritten instanceof Result) {
            $this->logger->error(sprintf('The stored paths under "%s" were not moved to "%s", because the write did not commit.', LogText::path($oldPath), LogText::path($newPath)), $category);
            return;
        }
        $rewritten->log($this->resultHandler, __METHOD__);
    }
}
