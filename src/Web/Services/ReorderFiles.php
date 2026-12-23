<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\MediaPartParser;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\EpisodeRename\OwedReorder;
use App\MetadataProvider\EpisodeRename\OwedReorderRepository;
use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Rename\ChosenEpisodes;
use App\Tasks\User\Rename\JoinAfterRename;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeRenameStopWords;
use App\Web\Presenters\ReorderFilesDialog;
use App\Web\Presenters\ReorderFilesFile;
use App\Web\Presenters\ReorderFilesQueued;
use App\Web\Presenters\SeriesRun;

/**
 * Reorder Files, which an Episode Matching card opens: a person sets each file of a series to the
 * episode it really is, and one button moves and renames the files.
 *
 * Every file starts on the episode it is on now, for both kinds of series, because the dialog never
 * chooses for the person. Auto Match by Title sets each file to the episode whose title its name
 * gives, which after TVDB reorders a season is the right one, because the old names, shuffled, are
 * the right titles, and leaves a file blank where no one episode's title is the one its name gives.
 * Nothing starts while a file is blank.
 *
 * For a series Sonarr manages, the button starts Rename Files in Media Manager on the files with the
 * episodes they are set to, which has Sonarr move them all in one Manual Import, as its Manage
 * Episodes does, and then rename them, so Sonarr stays the check. For any other series, the choices
 * are kept where Choose Episodes keeps them and Rename Files to Episode Order renames the series by
 * them.
 *
 * Two files set to one episode are kept as its parts, or joined into one file, only with the person's
 * answer, for both kinds of series: they are named ` - part1` and ` - part2`, and Join Video Parts is
 * queued after the rename for a join.
 *
 * Opening the dialog reads the database, and for a series Sonarr manages asks Sonarr once whether it
 * renames files at all.
 */
readonly class ReorderFiles
{
    public function __construct(
        private EpisodeMapRepository $map,
        private EpisodeOrderReview $orders,
        private EpisodeRenameRepository $renames,
        private TitlePathResolver $titlePaths,
        private MediaManagerTitles $titles,
        private MediaManagerFileRenamers $renamers,
        private TaskHandler $taskHandler,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
        private StagedOutputNote $staged,
        private JoinAfterRename $joins,
        private SearchMatchHolds $searchMatchHolds,
        private OwedReorderRepository $owed,
        private ReorderRename $rename,
    ) {}

    /**
     * The dialog for the series, with these choices, by the file's id, over the episodes the files
     * are on now, or with every file set by its title where `$auto` is Auto Match by Title.
     *
     * @param array<int, string> $chosen
     * @return Result<ReorderFilesDialog>
     */
    public function dialog(int $titleId, array $chosen = [], bool $askSonarr = true, bool $auto = false): Result
    {
        $placement = $this->map->sonarrPlacement($titleId);
        if ($placement->isFailure()) {
            return Result::databaseFailure('The files of the series could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $placed = $placement->getValue();
        $managed = array_any($placed['files'], static fn(array $file): bool => $file['listed']);
        $dialog = $managed ? $this->ofSonarr($placed, $askSonarr) : $this->ofTabularr($titleId);
        if ($dialog->isFailure()) {
            return $dialog;
        }

        return Result::successWithObject($auto ? $dialog->getValue()->autoMatched() : $dialog->getValue()->withChoices($chosen), NameMark::fromStars('*Reorder Files* read.'), LogLevel::Debug);
    }

    /**
     * Starts the moves and renames of the files set to other episodes. Nothing starts while a list is
     * blank, and two files set to one episode start nothing unless `$two` is the person's answer, keep
     * both as parts or join them.
     *
     * A press whose dialog showed the files otherwise than they are now, because a scan, a Sonarr
     * refresh, or another tab changed them since, starts nothing, because every list sends its
     * episode, also one the person never touched, and a file moved since would be sent back.
     *
     * @param array<int, string> $chosen
     * @param bool|null $renames Whether Sonarr renames files, as it answered when the dialog opened, null where it did not.
     * @param array<int, string> $seen What the dialog showed of each file, {@see ReorderFilesDialog::seen()}, none to check nothing.
     * @return Result<ReorderFilesQueued> What is queued.
     */
    public function start(int $titleId, array $chosen, string $two, ?bool $renames = null, array $seen = []): Result
    {
        $read = $this->dialog($titleId, $chosen, askSonarr: false);
        if ($read->isFailure()) {
            return $read;
        }
        $read = $read->getValue();
        if ($read->changedSince($seen)) {
            return Result::invalidArgumentFailure(ReorderFilesDialog::CHANGED, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if ($read->empty !== '') {
            return Result::invalidArgumentFailure($read->empty . ' Nothing was reordered.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $dialog = new ReorderFilesDialog($read->mode, $read->files, $read->episodes, $renames, $read->orderLabel, $read->empty);
        if (!$dialog->ready()) {
            return Result::invalidArgumentFailure($dialog->waiting() . ' Nothing was reordered.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if ($dialog->moving() === []) {
            return Result::invalidArgumentFailure('No file is set to another episode than the one it is on, so nothing was reordered.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $sharing = $dialog->sharing();
        if ($sharing !== [] && !in_array($two, [ReorderFilesDialog::PARTS, ReorderFilesDialog::JOIN], true)) {
            return Result::invalidArgumentFailure('Two files are set to one episode, so nothing was reordered. Keep them as parts, join them, or choose again.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $parts = array_values(array_map(self::inPartOrder(...), $sharing));

        return $dialog->mode === ReorderFilesDialog::SONARR ? $this->startInSonarr($dialog, $parts, $two) : $this->startInTabularr($titleId, $dialog, $parts, $two);
    }

    /**
     * The address of the series in its media manager, such as Sonarr, which the Rename in Sonarr
     * dialog links to, or '' where Tabularr holds none. It comes from the database alone, as the
     * card's Open in Sonarr does, so opening the dialog asks Sonarr nothing for it.
     */
    public function managerUrl(int $titleId): string
    {
        $row = $this->orders->rowFor($titleId)->log($this->resultHandler, __METHOD__);
        $found = $row->isSuccess() ? $row->getValue() : null;
        $manager = $found === null ? null : array_find($found->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === '' && $user->logo !== EpisodeOrderUser::TABULARR);

        return $manager->url ?? '';
    }

    /**
     * The files chosen for one episode in the order of their parts. Part 1 is the file on the episode
     * already, so Sonarr is never asked to put a file on an episode another file keeps, which would
     * replace that file, and otherwise the first by its file name.
     *
     * @param list<ReorderFilesFile> $files
     * @return list<ReorderFilesFile>
     */
    private static function inPartOrder(array $files): array
    {
        usort($files, static fn(ReorderFilesFile $a, ReorderFilesFile $b): int => [$a->now !== $a->chosen, strnatcasecmp($a->fileName, $b->fileName)] <=> [$b->now !== $b->chosen, 0]);

        return $files;
    }

    /**
     * @param list<list<ReorderFilesFile>> $sharing Each group of files chosen for one episode, part 1 first.
     * @return Result<ReorderFilesQueued>
     */
    private function startInSonarr(ReorderFilesDialog $dialog, array $sharing, string $two): Result
    {
        $followers = [];
        foreach ($dialog->files as $file) {
            if ($file->follows !== 0 && $file->fixed === '') {
                $followers[$file->follows][] = $file;
            }
        }
        foreach (array_merge([], ...$sharing) as $file) {
            if (isset($followers[$file->id])) {
                return Result::invalidArgumentFailure(LogText::name($file->fileName) . ' has a part already, so Tabularr cannot name it as a part of another episode, and nothing was reordered. Choose again.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
        }
        $joined = array_map(static fn(array $files): array => array_map(static fn(ReorderFilesFile $file): int => $file->id, $files), $sharing);
        // A file that moves takes its later parts along as the parts of its new episode, which
        // Sonarr does not manage, so they are named from its new name.
        foreach ($dialog->moving() as $file) {
            if (isset($followers[$file->id])) {
                $sharing[] = [$file, ...$followers[$file->id]];
            }
        }
        $moves = [];
        $parts = [];
        $inGroups = [];
        foreach ($sharing as $files) {
            $parts[] = array_map(static fn(ReorderFilesFile $file): int => $file->id, $files);
            foreach ($files as $file) {
                $inGroups[$file->id] = true;
            }
            // Sonarr manages one file of an episode, so only part 1 moves to it.
            if ($files[0]->moves()) {
                $moves[$files[0]->id] = [(int) $files[0]->chosen];
            }
        }
        foreach ($dialog->moving() as $file) {
            if (!isset($inGroups[$file->id])) {
                $moves[$file->id] = [(int) $file->chosen];
            }
        }
        $fileIds = array_values(array_unique([...array_keys($moves), ...array_keys($inGroups)]));
        // The episode each file goes to in Tabularr: a moved file's and every part's.
        $chosenOf = [];
        foreach ($dialog->files as $file) {
            if (isset($moves[$file->id]) || isset($inGroups[$file->id])) {
                $chosenOf[$file->id] = $file->chosen;
            }
        }
        $numbers = [];
        foreach ($dialog->episodes as $episode) {
            foreach ($chosenOf as $fileId => $key) {
                if ($key === $episode['key']) {
                    $numbers[$fileId] = [$episode['season'] ?? 0, $episode['number'] ?? 0];
                }
            }
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(RenameFilesInMediaManager::class),
            'media_file_ids' => $fileIds,
            'trigger_source' => 'manual',
            'options'        => [RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES => (new ChosenEpisodes($moves, $parts, $numbers))->toText()],
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            return $launched;
        }
        $sentence = NameMark::fromStars('*Rename Files in Media Manager* is queued for ') . CountFormatter::withNoun(count($fileIds), 'file', 'files') . ': Sonarr moves '
            . ($dialog->renames === false ? 'them to the episodes you chose, and they keep their names.' : 'them to the episodes you chose, and then renames them.');

        $run = $this->runOf($launched->getValue(), RenameFilesInMediaManager::class);

        return $two === ReorderFilesDialog::JOIN ? $this->thenJoin($joined, $sentence, $run) : Result::successWithObject(new ReorderFilesQueued($sentence, run: $run), 'Queued.', LogLevel::Debug);
    }

    /**
     * The run a launch queued, which the series' card names until it ends.
     *
     * @param mixed $launch The launch's answer.
     * @param class-string $taskClass
     */
    private function runOf(mixed $launch, string $taskClass): SeriesRun
    {
        return new SeriesRun(Cast::toInt(is_array($launch) ? $launch['job_id'] ?? 0 : 0), $this->taskRegistry->labelFor($this->taskRegistry->keyFor($taskClass)), true);
    }

    /**
     * Keeps the choices where Choose Episodes keeps them and queues Rename Files to Episode Order on
     * the series, which names each group of files chosen for one episode as its parts. Both happen or
     * neither does: every read comes first, a queue that fails takes the choices back, and a process
     * that is killed in between has both finished by the background runner, so the series never keeps
     * choices that no rename follows. A choice is kept for the file's episode,
     * because Tabularr keeps answers by episode, so a file that moves with another is answered with it.
     *
     * @param list<list<ReorderFilesFile>> $sharing Each group of files chosen for one episode, part 1 first.
     * @return Result<ReorderFilesQueued>
     */
    private function startInTabularr(int $titleId, ReorderFilesDialog $dialog, array $sharing, string $two): Result
    {
        $parts = self::partsOf($dialog, $sharing);
        if ($parts->isFailure()) {
            return $parts;
        }
        $title = $this->renames->title($titleId);
        $titlePath = $title->isSuccess() ? $title->getValue()['titlePath'] ?? '' : '';
        if ($titlePath === '') {
            return Result::databaseFailure('The folder of the series could not be read, so nothing was reordered.')->withCategory(LogCategory::forClass(self::class));
        }
        $choices = $this->orders->reorderChoices($titleId);
        if ($choices->isFailure()) {
            return $choices;
        }
        // Every part is answered, also the one on its episode already, because a person's answer for
        // the other part takes the episode from a match that is not a person's, which would leave
        // that file with no episode.
        $answers = [];
        foreach ([...array_merge([], ...$sharing), ...$dialog->moving()] as $file) {
            if ($file->hasList()) {
                $answers[$file->entryId] ??= [$file->chosen];
            }
        }
        // The rename queues the join itself once it has named the parts, so the join finds them, and
        // a join whose tools are missing is said now, while the rename still names the parts.
        $refusal = $two === ReorderFilesDialog::JOIN && $sharing !== [] ? $this->joins->refusal() : null;
        $join = $two === ReorderFilesDialog::JOIN && $sharing !== [] && $refusal === null;
        // The choices are kept in one database and the rename is queued in another, so both are written
        // down first, and a process killed in between leaves them to {@see ReorderRenameDuty}.
        $reorder = new OwedReorder(0, $titleId, $titlePath, $choices->getValue()['service'], $answers, (new ChosenEpisodes(parts: $parts->getValue(), join: $join))->toText(), ProcessIdentity::current(), time());
        $written = $this->owed->write($reorder)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::databaseFailure('The episodes you chose could not be saved, so nothing was reordered.')->withCategory(LogCategory::forClass(self::class));
        }
        $launched = $this->rename->carryOut($reorder);
        $this->owed->delete($written->getValue())->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            return $launched;
        }
        $renamed = array_unique([...array_map(static fn(ReorderFilesFile $file): int => $file->id, $dialog->moving()), ...array_merge([], ...$parts->getValue())]);
        $sentence = NameMark::fromStars('*Rename Files to Episode Order* is queued for this series, and it renames ') . CountFormatter::withNoun(count($renamed), 'file', 'files') . ' to the episodes you chose'
            . ($sharing === [] ? '.' : ', with the files chosen for one episode named as its parts.');
        $run = $this->runOf($launched->getValue(), RenameToEpisodeOrder::class);
        if ($refusal !== null) {
            return Result::successWithObject(new ReorderFilesQueued($sentence . ' ' . self::notJoined($refusal), warns: true, run: $run), 'Queued without the join.', LogLevel::Debug);
        }

        return Result::successWithObject(new ReorderFilesQueued($sentence . ($join ? NameMark::fromStars(' Once it has named them, it queues *Join Video Parts*, which joins the parts into one file') . $this->whereJoined() : ''), run: $run), 'Queued.', LogLevel::Debug);
    }

    /** What a join that was not queued leaves, why, and what to do, after the rename's sentence. */
    private static function notJoined(string $why): string
    {
        return NameMark::fromStars('*Join Video Parts* was not queued, so the parts stay two files, and Plex shows them as one episode. ') . $why . NameMark::fromStars(' Then run *Join Video Parts* on the first part.');
    }

    /** Where the joined file waits, the end of the sentence about the join. */
    private function whereJoined(): string
    {
        return $this->staged->holdsOutputOf($this->taskRegistry->keyFor(JoinVideoParts::class)) ? NameMark::fromStars(', which then waits on the *Staged Files* page until you accept it.') : '.';
    }

    /**
     * The library ids of the files of each group, part 1 first. A group with a file that shares its
     * episode with another file, such as a second version or a part it has already, cannot be named
     * as parts, because Tabularr keeps one answer for the episode of both.
     *
     * @param list<list<ReorderFilesFile>> $sharing
     * @return Result<list<list<int>>>
     */
    private static function partsOf(ReorderFilesDialog $dialog, array $sharing): Result
    {
        $perEntry = array_count_values(array_map(static fn(ReorderFilesFile $file): int => $file->entryId, $dialog->files));
        foreach ($sharing as $group) {
            foreach ($group as $file) {
                if (($perEntry[$file->entryId] ?? 0) !== 1) {
                    return Result::invalidArgumentFailure('Tabularr has more than one file on the episode of ' . LogText::name($file->fileName) . ', so it cannot name the files as parts, and nothing was reordered. Choose again.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        return Result::successWithArray(array_map(static fn(array $group): array => array_map(static fn(ReorderFilesFile $file): int => $file->id, $group), $sharing), 'Parts read.', LogLevel::Debug);
    }

    /**
     * Queues Join Video Parts on part 1 of each group for a series Sonarr manages, which waits for the
     * rename, because the rename works on the same files and two tasks that change one file never
     * run at once. Where the run keeps the joined file in Staged Files for
     * the person to accept, as Join Video Parts does by its own default, the sentence says so. Where it cannot be queued, as when the media tools it
     * needs are missing, the rename still names the files as parts, and the sentence says so, why,
     * and what to do.
     *
     * @param list<list<int>> $parts
     * @return Result<ReorderFilesQueued>
     */
    private function thenJoin(array $parts, string $sentence, SeriesRun $run): Result
    {
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(JoinVideoParts::class),
            'media_file_ids' => array_values(array_map(static fn(array $group): int => $group[0], $parts)),
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);

        return $launched->isFailure()
            ? Result::successWithObject(new ReorderFilesQueued($sentence . ' ' . self::notJoined(ReaderMessage::of($launched)), warns: true, run: $run), 'Queued without the join.', LogLevel::Debug)
            : Result::successWithObject(new ReorderFilesQueued($sentence . NameMark::fromStars(' *Join Video Parts* is queued after it and joins the parts into one file') . $this->whereJoined(), run: $run), 'Queued.', LogLevel::Debug);
    }

    /**
     * The files of a series Sonarr manages, each by its library id. A file Sonarr does not manage
     * that is a later part of an episode Sonarr has a file on, by its part ending, moves with that
     * file, as Keep as Parts names it, and any other file Sonarr does not manage stays where it is.
     *
     * @param array{episodes: list<array{id: int, season: int, number: int, title: string}>, files: list<array{fileId: int, path: string, fileName: string, episodeIds: list<int>, listed: bool}>} $placed
     * @return Result<ReorderFilesDialog>
     */
    private function ofSonarr(array $placed, bool $askSonarr): Result
    {
        $episodes = array_map(static fn(array $episode): array => ['key' => (string) $episode['id'], 'label' => trim(EpisodeCode::episode($episode['season'], $episode['number']) . ' ' . LogText::name($episode['title'])), 'title' => $episode['title'], 'season' => $episode['season'], 'number' => $episode['number']], $placed['episodes']);
        $codes = [];
        foreach ($placed['episodes'] as $episode) {
            $codes[$episode['id']] = EpisodeCode::episode($episode['season'], $episode['number']);
        }
        // The first file Sonarr manages on each single episode, which a later part moves with.
        $leaders = [];
        foreach ($placed['files'] as $file) {
            if ($file['listed'] && count($file['episodeIds']) === 1) {
                $leaders[$file['episodeIds'][0]] ??= $file['fileId'];
            }
        }
        $files = [];
        $managed = null;
        foreach ($placed['files'] as $file) {
            $single = count($file['episodeIds']) === 1;
            $now = $single ? (string) $file['episodeIds'][0] : '';
            if (!$file['listed']) {
                $leader = $single ? $leaders[$file['episodeIds'][0]] ?? 0 : 0;
                $isPart = MediaPartParser::partEnding(pathinfo($file['fileName'], PATHINFO_FILENAME)) !== '';
                $files[] = $leader !== 0 && $isPart
                    ? new ReorderFilesFile($file['fileId'], $file['fileName'], $now, $now, follows: $leader)
                    : new ReorderFilesFile($file['fileId'], $file['fileName'], $now, $now, ReorderFilesFile::NOT_MANAGED);
                continue;
            }
            $managed ??= $file['path'];
            if (!$single) {
                $files[] = new ReorderFilesFile($file['fileId'], $file['fileName'], '', '', implode(', ', array_map(static fn(int $id): string => $codes[$id] ?? '', $file['episodeIds'])) ?: ReorderFilesFile::ON_NO_EPISODE);
                continue;
            }
            $files[] = new ReorderFilesFile($file['fileId'], $file['fileName'], $now, $now);
        }

        return Result::successWithObject(new ReorderFilesDialog(ReorderFilesDialog::SONARR, $files, $episodes, $askSonarr && $managed !== null ? $this->renames($managed) : null), 'Read.', LogLevel::Debug);
    }

    /** @return Result<ReorderFilesDialog> */
    private function ofTabularr(int $titleId): Result
    {
        $choices = $this->orders->reorderChoices($titleId);
        if ($choices->isFailure()) {
            return $choices;
        }
        $read = $choices->getValue();
        // Rename Files to Episode Order renames no file of a series held by a search match nobody
        // confirmed, so the dialog says what to confirm rather than keep answers no rename follows.
        $held = $this->searchMatchHolds->heldBy($titleId);
        if ($held->isFailure()) {
            return $held;
        }
        $onDisk = $read['files'] === [] ? Result::successWithArray([], 'No files.', LogLevel::Debug) : $this->renames->files($titleId);
        if ($onDisk->isFailure()) {
            return Result::databaseFailure('The files of the series could not be read.')->withCause($onDisk)->withCategory(LogCategory::forClass(self::class));
        }
        /** @var list<EpisodeRenameFile> $videos */
        $videos = $onDisk->getValue();
        $files = self::everyFile($read['files'], $videos);

        return Result::successWithObject(new ReorderFilesDialog(
            ReorderFilesDialog::TABULARR,
            $files,
            $read['episodes'],
            null,
            $read['label'],
            match (true) {
                $held->getValue() !== [] => EpisodeRenameStopWords::held($held->getValue()),
                $read['label'] === '' => 'Tabularr numbers this series by no episode order yet, so it has no episodes to choose from. Set an order in Tabularr on the series\' card first.',
                default => '',
            },
        ), 'Read.', LogLevel::Debug);
    }

    /**
     * Every video file of the episodes Tabularr lists for a series no media manager manages, each by
     * its library id, in the order of its episode. The first file of an episode has the list, and
     * every other file of it, such as part 2, moves with it, because the rename moves the files of
     * one episode together. A file on more than one episode stays where it is.
     *
     * @param list<array{entryId: int, fileName: string, now: string, title: string}> $episodes The episodes with a file, each with the one it is on now and the title Tabularr gives it.
     * @param list<EpisodeRenameFile> $videos
     * @return list<ReorderFilesFile>
     */
    private static function everyFile(array $episodes, array $videos): array
    {
        $byEntry = [];
        $spanning = [];
        foreach ($videos as $video) {
            if (count($video->entryIds) === 1) {
                $byEntry[$video->entryIds[0]][] = $video;
            } else {
                $spanning[$video->entryIds[0] ?? 0][] = $video;
            }
        }
        $files = [];
        foreach ($episodes as $episode) {
            $held = $byEntry[$episode['entryId']] ?? [];
            usort($held, static fn(EpisodeRenameFile $a, EpisodeRenameFile $b): int => strnatcasecmp(basename($a->path), basename($b->path)));
            $first = $held[0]->mediaFileId ?? 0;
            foreach ($held as $video) {
                $files[] = new ReorderFilesFile($video->mediaFileId, basename($video->path), $episode['now'], $episode['now'], entryId: $episode['entryId'], follows: $video->mediaFileId === $first ? 0 : $first, title: $episode['title']);
            }
            foreach ($spanning[$episode['entryId']] ?? [] as $video) {
                $codes = implode(', ', array_map(static fn(int $number): string => EpisodeCode::episode($video->season, $number), $video->episodes));
                $files[] = new ReorderFilesFile($video->mediaFileId, basename($video->path), '', '', $codes, $episode['entryId']);
            }
        }

        return $files;
    }

    /** Whether Sonarr renames files, by its Rename Episodes setting, or null where it did not answer. */
    private function renames(string $path): ?bool
    {
        $resolved = $this->titles->resolveTitle($this->titlePaths->getTitlePath($path))->log($this->resultHandler, __METHOD__);
        $renamer = $resolved->isSuccess() ? $this->renamers->forType($resolved->getValue()->type()) : null;

        return $renamer instanceof MediaManagerFileRenamer ? $renamer->renamesFiles($resolved->getValue()) : null;
    }
}
