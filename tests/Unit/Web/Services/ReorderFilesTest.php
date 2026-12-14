<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Rename\ChosenEpisodes;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Presenters\ReorderFilesDialog;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\ReorderFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Reorder Files for a series Sonarr manages and for one no media manager manages. Each
 * file starts on the episode it is on now, Auto Match by Title sets it to the episode its name gives
 * or leaves it blank, nothing starts while a list is blank, two files chosen for one
 * episode are never moved or renamed without the person's answer, because Sonarr's own import keeps
 * one of the two and drops the other with no warning, and part 1 of a pair is the file on the episode
 * already, so no file is put on an episode another file keeps. Both kinds of series offer the same
 * three answers, and a join is queued after the rename.
 */
final class ReorderFilesTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $launched = [];

    /** @var list<array{0: int, 1: list<string>}> */
    private array $answered = [];

    /** Why the join is refused, '' where it is queued. */
    private string $refused = '';

    /**
     * The dialog never chooses for the person when it opens: every file of both kinds of series starts
     * on the episode it is on now, so no file moves until the person sets it or presses Auto Match by
     * Title.
     */
    public function testBothKindsOpenOnTheEpisodeEachFileIsOnNow(): void
    {
        $sonarr = $this->service()->dialog(18, askSonarr: false)->getValue();
        $tabularr = $this->tabularrService()->dialog(30)->getValue();

        self::assertSame(['1228', '1229', '1230', '1231'], array_map(static fn($file): string => $file->chosen, $sonarr->files));
        self::assertSame(['e3', 'e5'], array_map(static fn($file): string => $file->chosen, $tabularr->files));
        self::assertSame([], $sonarr->moving());
        self::assertSame([], $tabularr->moving());
    }

    /**
     * A file whose name gives the title of another episode than the one it is on is marked as it opens,
     * by the comparison the card's warning makes, and a file whose name agrees with its episode, or
     * gives no title, is not. The marks stand for the files the card's notice counts.
     */
    public function testAFileNamedForAnotherEpisodeIsMarked(): void
    {
        $sonarr = $this->service()->dialog(18, askSonarr: false)->getValue();
        $tabularr = $this->tabularrService()->dialog(30)->getValue();

        self::assertSame([true, true, false, true], array_map($sonarr->needsPerson(...), $sonarr->files));
        self::assertSame([1, 2, 4], array_map(static fn($file): int => $file->id, $sonarr->namedOtherwise()));
        self::assertSame([false, true], array_map($tabularr->needsPerson(...), $tabularr->files));
        self::assertSame([52], array_map(static fn($file): int => $file->id, $tabularr->namedOtherwise()));
        self::assertSame('3 files are named for other episodes than the ones they are on. Set each to the episode it really is, or use <span class="option-name">Auto Match by Title</span>.', $sonarr->nothingMovesHtml());
        $set = $this->service()->dialog(18, [4 => '1230'], askSonarr: false)->getValue();
        self::assertFalse($set->needsPerson($set->files[3]), 'a file set to another episode shows its arrow');
    }

    /**
     * Auto Match by Title sets each file to the episode whose title its name gives, for both kinds of
     * series, and leaves a file whose name gives no one episode's title blank, which marks it as the
     * row that needs the person.
     */
    public function testAutoMatchByTitleSetsTheMatchesAndLeavesTheRestBlank(): void
    {
        $sonarr = $this->service()->dialog(18, askSonarr: false, auto: true)->getValue();
        $tabularr = $this->tabularrService()->dialog(30, auto: true)->getValue();

        self::assertSame(['1229', '1228', '1230', ''], array_map(static fn($file): string => $file->chosen, $sonarr->files));
        self::assertSame([false, false, false, true], array_map($sonarr->needsPerson(...), $sonarr->files));
        self::assertSame(['e3', ''], array_map(static fn($file): string => $file->chosen, $tabularr->files));
        self::assertSame([false, true], array_map($tabularr->needsPerson(...), $tabularr->files));
    }

    /**
     * The button stays off while any list is blank, says why, and a press that reaches the server
     * all the same starts nothing.
     */
    public function testTheButtonStaysOffWhileAListIsBlank(): void
    {
        $dialog = $this->service()->dialog(18, [1 => '1229', 2 => '1228', 4 => ''], askSonarr: false)->getValue();

        self::assertSame('Reorder 2 Files', $dialog->buttonLabel());
        self::assertFalse($dialog->ready());
        self::assertSame('1 file is set to no episode. Set it to an episode to reorder the files.', $dialog->waiting());
        $started = $this->service()->start(18, [1 => '1229', 2 => '1228', 4 => ''], '', true);
        self::assertTrue($started->isFailure());
        self::assertSame([], $this->launched, 'nothing is moved or renamed while a list is blank');

        $set = $this->service()->dialog(18, [1 => '1229', 2 => '1228', 4 => '1231'], askSonarr: false)->getValue();
        self::assertTrue($set->ready());
        self::assertSame('', $set->waiting());
    }

    public function testTwoFilesForOneEpisodeAlwaysAsk(): void
    {
        $started = $this->service()->start(18, [3 => '1229'], '');

        self::assertTrue($started->isFailure());
        self::assertSame([], $this->launched, 'nothing is moved or renamed before the person answers');
        $dialog = $this->service()->dialog(18, [3 => '1229'], askSonarr: false)->getValue();
        self::assertSame(['1229'], array_map(strval(...), array_keys($dialog->sharing())));
    }

    public function testKeepAsPartsMakesTheFileOnTheEpisodePartOne(): void
    {
        $started = $this->service()->start(18, [1 => '1228', 2 => '1228', 3 => '1230'], ReorderFilesDialog::PARTS, true);

        self::assertTrue($started->isSuccess(), $started->getMessage());
        $options = $this->launched[0]['options'] ?? [];
        self::assertIsArray($options);
        $text = $options[RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES] ?? '';
        self::assertIsString($text);
        $chosen = ChosenEpisodes::fromText($text);
        self::assertSame([[1, 2]], $chosen->parts, 'part 1 is the file Sonarr has on the episode now');
        self::assertSame([], $chosen->moves, 'part 2 is never sent to an episode another file keeps');
        self::assertSame([1 => [1, 1], 2 => [1, 1]], $chosen->numbers, 'Tabularr puts both parts on the episode');
    }

    public function testKeepAsPartsWithoutAMediaManagerHandsTheRenameTheParts(): void
    {
        $started = $this->tabularrService()->start(30, [52 => 'e3'], ReorderFilesDialog::PARTS);

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame([RenameToEpisodeOrder::class], $this->launchedTasks());
        $options = $this->launched[0]['options'] ?? [];
        self::assertIsArray($options);
        $text = $options[RenameToEpisodeOrder::CHOSEN_PARTS] ?? '';
        self::assertIsString($text);
        self::assertSame([[701, 702]], ChosenEpisodes::fromText($text)->parts, 'part 1 is the file on the episode, by its library id');
        self::assertSame([[51, ['e3']], [52, ['e3']]], $this->answered, 'both parts are kept where Choose Episodes keeps them, so the part on the episode keeps it');
        self::assertStringContainsString('named as its parts', $started->getValue()->sentence);
        self::assertFalse($started->getValue()->warns);
    }

    public function testTwoFilesForOneEpisodeWithoutAMediaManagerAlsoAsk(): void
    {
        $service = $this->tabularrService();

        self::assertTrue($service->start(30, [52 => 'e3'], '')->isFailure());
        self::assertSame([], $this->launched);
        self::assertSame([], $this->answered, 'nothing is kept before the person answers');
        self::assertSame(['e3'], array_map(strval(...), array_keys($service->dialog(30, [52 => 'e3'])->getValue()->sharing())));
    }

    public function testJoinIntoOneFileQueuesJoinVideoPartsAfterTheRenameOnPartOne(): void
    {
        $started = $this->tabularrService()->start(30, [52 => 'e3'], ReorderFilesDialog::JOIN);

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame([RenameToEpisodeOrder::class, JoinVideoParts::class], $this->launchedTasks(), 'the join is queued after the rename, which it waits for');
        self::assertSame([701], $this->launched[1]['media_file_ids'] ?? null);
        self::assertStringContainsString('Join Video Parts is queued after it', $started->getValue()->sentence);
    }

    public function testAJoinWhoseMediaToolsAreMissingSaysWhatHappensAndWarns(): void
    {
        $this->refused = 'Join Video Parts cannot run: mkvmerge is not installed, or not on this machine\'s PATH.';

        $started = $this->tabularrService()->start(30, [52 => 'e3'], ReorderFilesDialog::JOIN);

        self::assertTrue($started->isSuccess(), 'the rename is queued all the same');
        self::assertSame([RenameToEpisodeOrder::class], $this->launchedTasks());
        self::assertTrue($started->getValue()->warns, 'a join that was not queued is never said as a success');
        self::assertSame(
            'Rename Files to Episode Order is queued for this series, and it renames 2 files to the episodes you chose, with the files chosen for one episode named as its parts.'
            . ' Join Video Parts was not queued, so the parts stay two files, and Plex shows them as one episode. Join Video Parts cannot run: mkvmerge is not installed, or not on this machine\'s PATH.'
            . ' Then run Join Video Parts on the first part.',
            $started->getValue()->sentence,
        );
    }

    /** @return list<string> The classes of the tasks launched, in order. */
    private function launchedTasks(): array
    {
        $registry = new TaskRegistry();

        return array_map(static fn(array $launch): string => array_find([RenameToEpisodeOrder::class, JoinVideoParts::class, RenameFilesInMediaManager::class], static fn(string $class): bool => $registry->keyFor($class) === ($launch['task_key'] ?? null)) ?? '', $this->launched);
    }

    /**
     * A series no media manager manages, whose E05 file is chosen for E03 beside the E03 file, by the
     * order Tabularr numbers it by.
     */
    private function tabularrService(): ReorderFiles
    {
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method('sonarrPlacement')->willReturn(Result::successWithArray(['episodes' => [], 'files' => []]));
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('reorderChoices')->willReturn(Result::successWithArray([
            'service' => 'themoviedb', 'value' => 'aired', 'label' => 'TMDB Aired',
            'files' => [
                ['entryId' => 51, 'fileName' => 'Show - S01E03 - Pilot.mkv', 'now' => 'e3'],
                ['entryId' => 52, 'fileName' => 'Show - S01E05 - Pilot Continued.mkv', 'now' => 'e5'],
            ],
            'episodes' => [['key' => 'e3', 'label' => 'S01E03 Pilot', 'title' => 'Pilot'], ['key' => 'e5', 'label' => 'S01E05 Five', 'title' => 'Five']],
        ]));
        $orders->method('answer')->willReturnCallback(function (int $titleId, int $entryId, string $service, array $choice): Result {
            /** @var list<string> $choice */
            $this->answered[] = [$entryId, $choice];

            return Result::success();
        });
        $renames = self::createStub(EpisodeRenameRepository::class);
        $renames->method('title')->willReturn(Result::successWithArray(['title' => 'Show', 'titlePath' => '/tv/Show', 'kind' => 'series']));
        $renames->method('files')->willReturn(Result::successWithArray([
            new EpisodeRenameFile(701, '/tv/Show/Season 01/Show - S01E03 - Pilot.mkv', 1, [3], [51]),
            new EpisodeRenameFile(702, '/tv/Show/Season 01/Show - S01E05 - Pilot Continued.mkv', 1, [5], [52]),
        ]));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $launch): Result {
            /** @var array<string, mixed> $launch */
            if ($this->refused !== '' && ($launch['task_key'] ?? null) === (new TaskRegistry())->keyFor(JoinVideoParts::class)) {
                return Result::invalidArgumentFailure($this->refused);
            }
            $this->launched[] = $launch;

            return Result::successWithArray(['job_id' => count($this->launched)]);
        });

        return new ReorderFiles(
            $map,
            $orders,
            $renames,
            self::createStub(TitlePathResolver::class),
            new MediaManagerTitles(self::createStub(\App\MediaManager\MediaManagerPathContexts::class), new \App\MediaManager\MediaManagerTitleRescans([]), new SpyLogger()),
            new MediaManagerFileRenamers([]),
            $handler,
            new TaskRegistry(),
            new ResultHandler(new SpyLogger()),
        );
    }

    private function service(): ReorderFiles
    {
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method('sonarrPlacement')->willReturn(Result::successWithArray([
            'episodes' => [
                ['id' => 1228, 'season' => 1, 'number' => 1, 'title' => 'Pilot'],
                ['id' => 1229, 'season' => 1, 'number' => 2, 'title' => 'Murmurations'],
                ['id' => 1230, 'season' => 1, 'number' => 3, 'title' => 'The Dead Don\'t Stay Dead'],
                ['id' => 1231, 'season' => 1, 'number' => 4, 'title' => 'Landfall'],
            ],
            'files' => [
                ['fileId' => 1, 'path' => '/tv/Show/Season 01/Show - S01E01 - Murmurations.mkv', 'fileName' => 'Show - S01E01 - Murmurations.mkv', 'episodeIds' => [1228]],
                ['fileId' => 2, 'path' => '/tv/Show/Season 01/Show - S01E02 - Pilot.mkv', 'fileName' => 'Show - S01E02 - Pilot.mkv', 'episodeIds' => [1229]],
                ['fileId' => 3, 'path' => '/tv/Show/Season 01/Show - S01E03 - The Dead Dont Stay Dead.mkv', 'fileName' => 'Show - S01E03 - The Dead Dont Stay Dead.mkv', 'episodeIds' => [1230]],
                ['fileId' => 4, 'path' => '/tv/Show/Season 01/Show - S01E04 - The Long Night.mkv', 'fileName' => 'Show - S01E04 - The Long Night.mkv', 'episodeIds' => [1231]],
            ],
        ]));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $launch): Result {
            /** @var array<string, mixed> $launch */
            $this->launched[] = $launch;

            return Result::successWithArray(['job_id' => 1]);
        });

        return new ReorderFiles(
            $map,
            self::createStub(EpisodeOrderReview::class),
            self::createStub(EpisodeRenameRepository::class),
            self::createStub(TitlePathResolver::class),
            new MediaManagerTitles(self::createStub(\App\MediaManager\MediaManagerPathContexts::class), new \App\MediaManager\MediaManagerTitleRescans([]), new SpyLogger()),
            new MediaManagerFileRenamers([]),
            $handler,
            new TaskRegistry(),
            new ResultHandler(new SpyLogger()),
        );
    }
}
