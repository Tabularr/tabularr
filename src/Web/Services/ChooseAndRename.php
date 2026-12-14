<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement;
use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Rename\ChosenEpisodes;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Presenters\ChooseAndRenameDialog;
use App\Web\Presenters\ChooseAndRenameFile;
use App\Web\Presenters\ChooseAndRenameQueued;
use App\Web\Presenters\EpisodeOrderUser;

/**
 * Choose Episodes and Rename, which an Episode Matching card opens: a person chooses the episode each
 * file of a series holds, and one button moves and renames the files.
 *
 * For a series Sonarr manages, each file starts on the episode whose title its name gives, where one
 * episode's title agrees with it, because after TVDB reorders a season the old names, shuffled, are
 * the right titles. The button starts Rename Files in Media Manager on the files with the episodes
 * chosen, which has Sonarr move them all in one Manual Import, as its Manage Episodes does, and then
 * rename them, so Sonarr stays the check. For any other series, the choices are kept where Choose
 * Episodes keeps them and Rename Files to Episode Order renames the series by them.
 *
 * Two files chosen for one episode are kept as its parts, or joined into one file, only with the
 * person's answer, for both kinds of series: they are named ` - part1` and ` - part2`, and Join Video
 * Parts is queued after the rename for a join.
 *
 * Opening the dialog reads the database, and for a series Sonarr manages asks Sonarr once whether it
 * renames files at all.
 */
readonly class ChooseAndRename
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
    ) {}

    /**
     * The dialog for the series, with these choices, by the file's id, over the episodes the files
     * start on.
     *
     * @param array<int, string> $chosen
     * @return Result<ChooseAndRenameDialog>
     */
    public function dialog(int $titleId, array $chosen = [], bool $askSonarr = true): Result
    {
        $placement = $this->map->sonarrPlacement($titleId);
        if ($placement->isFailure()) {
            return Result::databaseFailure('The files of the series could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $placed = $placement->getValue();
        $dialog = $placed['files'] !== [] ? $this->ofSonarr($placed, $askSonarr) : $this->ofTabularr($titleId);

        return $dialog->isFailure() ? $dialog : Result::successWithObject($dialog->getValue()->withChoices($chosen), 'Choose Episodes and Rename read.', LogLevel::Debug);
    }

    /**
     * Starts the moves and renames of the files chosen for other episodes. Two files chosen for one
     * episode start nothing unless `$two` is the person's answer, keep both as parts or join them.
     *
     * @param array<int, string> $chosen
     * @param bool|null $renames Whether Sonarr renames files, as it answered when the dialog opened, null where it did not.
     * @return Result<ChooseAndRenameQueued> What is queued.
     */
    public function start(int $titleId, array $chosen, string $two, ?bool $renames = null): Result
    {
        $read = $this->dialog($titleId, $chosen, askSonarr: false);
        if ($read->isFailure()) {
            return $read;
        }
        $read = $read->getValue();
        $dialog = new ChooseAndRenameDialog($read->mode, $read->files, $read->episodes, $renames, $read->orderLabel, $read->empty);
        if ($dialog->moving() === []) {
            return Result::invalidArgumentFailure('No file is chosen for another episode than the one it is on, so nothing was renamed.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $sharing = $dialog->sharing();
        if ($sharing !== [] && !in_array($two, [ChooseAndRenameDialog::PARTS, ChooseAndRenameDialog::JOIN], true)) {
            return Result::invalidArgumentFailure('Two files are chosen for one episode, so nothing was renamed. Keep them as parts, join them, or choose again.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $parts = array_values(array_map(self::inPartOrder(...), $sharing));

        return $dialog->mode === ChooseAndRenameDialog::SONARR ? $this->startInSonarr($dialog, $parts, $two) : $this->startInTabularr($titleId, $dialog, $parts, $two);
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
     * @param list<ChooseAndRenameFile> $files
     * @return list<ChooseAndRenameFile>
     */
    private static function inPartOrder(array $files): array
    {
        usort($files, static fn(ChooseAndRenameFile $a, ChooseAndRenameFile $b): int => [$a->now !== $a->chosen, strnatcasecmp($a->fileName, $b->fileName)] <=> [$b->now !== $b->chosen, 0]);

        return $files;
    }

    /**
     * @param list<list<ChooseAndRenameFile>> $sharing Each group of files chosen for one episode, part 1 first.
     * @return Result<ChooseAndRenameQueued>
     */
    private function startInSonarr(ChooseAndRenameDialog $dialog, array $sharing, string $two): Result
    {
        $moves = [];
        $parts = [];
        $inGroups = [];
        foreach ($sharing as $files) {
            $parts[] = array_map(static fn(ChooseAndRenameFile $file): int => $file->id, $files);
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
        $sentence = 'Rename Files in Media Manager is queued for ' . CountFormatter::withNoun(count($fileIds), 'file', 'files') . ': Sonarr moves '
            . ($dialog->renames === false ? 'them to the episodes you chose, and they keep their names.' : 'them to the episodes you chose, and then renames them.');

        return $two === ChooseAndRenameDialog::JOIN ? $this->thenJoin($parts, $sentence) : Result::successWithObject(new ChooseAndRenameQueued($sentence), 'Queued.', LogLevel::Debug);
    }

    /**
     * Keeps the choices where Choose Episodes keeps them and queues Rename Files to Episode Order on
     * the series, which names each group of files chosen for one episode as its parts. A group is
     * handed to the task by the files' library ids, because a file is listed here by its episode.
     *
     * @param list<list<ChooseAndRenameFile>> $sharing Each group of files chosen for one episode, part 1 first.
     * @return Result<ChooseAndRenameQueued>
     */
    private function startInTabularr(int $titleId, ChooseAndRenameDialog $dialog, array $sharing, string $two): Result
    {
        $parts = $this->libraryIdsOf($titleId, $sharing);
        if ($parts->isFailure()) {
            return $parts;
        }
        $choices = $this->orders->reorderChoices($titleId);
        if ($choices->isFailure()) {
            return $choices;
        }
        $service = $choices->getValue()['service'];
        // Every part is answered, also the one on its episode already, because a person's answer for
        // the other part takes the episode from a match that is not a person's, which would leave
        // that file with no episode.
        $answering = [];
        foreach ([...array_merge([], ...$sharing), ...$dialog->moving()] as $file) {
            $answering[$file->id] ??= $file;
        }
        foreach ($answering as $file) {
            $answered = $this->orders->answer($titleId, $file->id, $service, [$file->chosen])->log($this->resultHandler, __METHOD__);
            if ($answered->isFailure()) {
                return $answered;
            }
        }
        $title = $this->renames->title($titleId);
        $titlePath = $title->isSuccess() ? $title->getValue()['titlePath'] ?? '' : '';
        if ($titlePath === '') {
            return Result::databaseFailure('The folder of the series could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(RenameToEpisodeOrder::class),
            'target_paths'   => [$titlePath],
            'trigger_source' => 'manual',
            'options'        => [RenameToEpisodeOrder::CHOSEN_PARTS => (new ChosenEpisodes(parts: $parts->getValue()))->toText()],
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            return $launched;
        }
        $renamed = array_unique([...array_map(static fn(ChooseAndRenameFile $file): int => $file->id, $dialog->moving()), ...array_merge([], ...array_map(static fn(array $files): array => array_map(static fn(ChooseAndRenameFile $file): int => $file->id, $files), $sharing))]);
        $sentence = 'Rename Files to Episode Order is queued for this series, and it renames ' . CountFormatter::withNoun(count($renamed), 'file', 'files') . ' to the episodes you chose'
            . ($sharing === [] ? '.' : ', with the files chosen for one episode named as its parts.');

        return $two === ChooseAndRenameDialog::JOIN ? $this->thenJoin($parts->getValue(), $sentence) : Result::successWithObject(new ChooseAndRenameQueued($sentence), 'Queued.', LogLevel::Debug);
    }

    /**
     * The library ids of the files of each group, part 1 first. A file is listed by its episode for a
     * series no media manager manages, and a group whose episode holds more than one video, such as
     * two versions, cannot be named as parts.
     *
     * @param list<list<ChooseAndRenameFile>> $sharing
     * @return Result<list<list<int>>>
     */
    private function libraryIdsOf(int $titleId, array $sharing): Result
    {
        if ($sharing === []) {
            return Result::successWithArray([], 'No parts.', LogLevel::Debug);
        }
        $files = $this->renames->files($titleId);
        if ($files->isFailure()) {
            return Result::databaseFailure('The files of the series could not be read.')->withCause($files)->withCategory(LogCategory::forClass(self::class));
        }
        $byEntry = [];
        foreach ($files->getValue() as $file) {
            /** @var EpisodeRenameFile $file */
            if (count($file->entryIds) === 1) {
                $byEntry[$file->entryIds[0]][] = $file->mediaFileId;
            }
        }
        $groups = [];
        foreach ($sharing as $group) {
            $ids = [];
            foreach ($group as $file) {
                if (count($byEntry[$file->id] ?? []) !== 1) {
                    return Result::invalidArgumentFailure('Tabularr has more than one file, or no file, on the episode of ' . LogText::name($file->fileName) . ', so it cannot name the files as parts, and nothing was renamed. Choose again.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
                }
                $ids[] = $byEntry[$file->id][0];
            }
            $groups[] = $ids;
        }

        return Result::successWithArray($groups, 'Parts read.', LogLevel::Debug);
    }

    /**
     * Queues Join Video Parts on part 1 of each group, which waits for the rename, because two tasks
     * that change one file never run at once. Where it cannot be queued, as when the media tools it
     * needs are missing, the rename still names the files as parts, and the sentence says so, why,
     * and what to do.
     *
     * @param list<list<int>> $parts
     * @return Result<ChooseAndRenameQueued>
     */
    private function thenJoin(array $parts, string $sentence): Result
    {
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(JoinVideoParts::class),
            'media_file_ids' => array_values(array_map(static fn(array $group): int => $group[0], $parts)),
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);

        return $launched->isFailure()
            ? Result::successWithObject(new ChooseAndRenameQueued(
                $sentence . ' Join Video Parts was not queued, so the parts stay two files, and Plex shows them as one episode. ' . ReaderMessage::of($launched) . ' Then run Join Video Parts on the first part.',
                warns: true,
            ), 'Queued without the join.', LogLevel::Debug)
            : Result::successWithObject(new ChooseAndRenameQueued($sentence . ' Join Video Parts is queued after it and joins the parts into one file.'), 'Queued.', LogLevel::Debug);
    }

    /**
     * @param array{episodes: list<array{id: int, season: int, number: int, title: string}>, files: list<array{fileId: int, path: string, fileName: string, episodeIds: list<int>}>} $placed
     * @return Result<ChooseAndRenameDialog>
     */
    private function ofSonarr(array $placed, bool $askSonarr): Result
    {
        $episodes = array_map(static fn(array $episode): array => ['key' => (string) $episode['id'], 'label' => trim(EpisodeCode::episode($episode['season'], $episode['number']) . ' ' . LogText::name($episode['title'])), 'season' => $episode['season'], 'number' => $episode['number']], $placed['episodes']);
        $codes = [];
        foreach ($placed['episodes'] as $episode) {
            $codes[$episode['id']] = EpisodeCode::episode($episode['season'], $episode['number']);
        }
        $files = [];
        foreach ($placed['files'] as $file) {
            if (count($file['episodeIds']) !== 1) {
                $files[] = new ChooseAndRenameFile($file['fileId'], $file['fileName'], '', '', implode(', ', array_map(static fn(int $id): string => $codes[$id] ?? '', $file['episodeIds'])) ?: 'no episode');
                continue;
            }
            $now = (string) $file['episodeIds'][0];
            $files[] = new ChooseAndRenameFile($file['fileId'], $file['fileName'], $now, self::named($file['fileName'], $now, $placed['episodes']));
        }

        return Result::successWithObject(new ChooseAndRenameDialog(ChooseAndRenameDialog::SONARR, $files, $episodes, $askSonarr ? $this->renames($placed['files'][0]['path']) : null), 'Read.', LogLevel::Debug);
    }

    /** @return Result<ChooseAndRenameDialog> */
    private function ofTabularr(int $titleId): Result
    {
        $choices = $this->orders->reorderChoices($titleId);
        if ($choices->isFailure()) {
            return $choices;
        }
        $read = $choices->getValue();
        $files = array_map(static fn(array $file): ChooseAndRenameFile => new ChooseAndRenameFile($file['entryId'], $file['fileName'], $file['now'], $file['now']), $read['files']);

        return Result::successWithObject(new ChooseAndRenameDialog(
            ChooseAndRenameDialog::TABULARR,
            $files,
            $read['episodes'],
            null,
            $read['label'],
            $read['label'] === '' ? 'Tabularr numbers this series by no episode order yet, so it has no episodes to choose from. Set an order in Tabularr on the series\' card first.' : '',
        ), 'Read.', LogLevel::Debug);
    }

    /**
     * The episode a file starts on: the one whose title its name gives, where the file's own episode's
     * title does not agree with its name and exactly one episode's whole title does, and otherwise
     * the episode it is on now.
     *
     * @param list<array{id: int, season: int, number: int, title: string}> $episodes
     */
    private static function named(string $fileName, string $now, array $episodes): string
    {
        $title = EpisodeMatchRun::titleText($fileName);
        $current = array_find($episodes, static fn(array $episode): bool => (string) $episode['id'] === $now);
        if ($title === '' || ($current !== null && EpisodeTitleAgreement::agrees($title, [$current['title']]))) {
            return $now;
        }
        $whole = array_values(array_filter($episodes, static fn(array $episode): bool => EpisodeTitleAgreement::shownAgrees($title, [$episode['title']])));
        if (count($whole) === 1) {
            return (string) $whole[0]['id'];
        }
        $agreeing = array_values(array_filter($episodes, static fn(array $episode): bool => EpisodeTitleAgreement::agrees($title, [$episode['title']])));

        return count($agreeing) === 1 ? (string) $agreeing[0]['id'] : $now;
    }

    /** Whether Sonarr renames files, by its Rename Episodes setting, or null where it did not answer. */
    private function renames(string $path): ?bool
    {
        $resolved = $this->titles->resolveTitle($this->titlePaths->getTitlePath($path))->log($this->resultHandler, __METHOD__);
        $renamer = $resolved->isSuccess() ? $this->renamers->forType($resolved->getValue()->type()) : null;

        return $renamer instanceof MediaManagerFileRenamer ? $renamer->renamesFiles($resolved->getValue()) : null;
    }
}
