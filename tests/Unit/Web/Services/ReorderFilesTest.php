<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\EpisodeRename\OwedReorder;
use App\MetadataProvider\EpisodeRename\OwedReorderRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Rename\ChosenEpisodes;
use App\Tasks\User\Rename\JoinAfterRename;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Presenters\ReorderFilesDialog;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\ReorderFiles;
use App\Web\Services\ReorderRename;
use App\Web\Services\StagedOutputNote;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\OwedRenameRunsFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MetadataProvider\FixedSearchMatchHolds;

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

    /** @var array<int, list<string>> The answers kept for a series no media manager manages, by entry. */
    private array $answered = [];

    /** Why the join is refused, '' where it is queued. */
    private string $refused = '';

    /** Why the rename is refused, '' where it is queued. */
    private string $renameRefused = '';

    /** Whether the series' answers were taken back, because the step kept with them failed. */
    private bool $takenBack = false;

    /** Whether the series no media manager manages has a part 2 of its E03 file. */
    private bool $withPart2 = false;

    /** Whether the folder of the series can be read. */
    private bool $folderRead = true;

    /** Whether the Sonarr series has a part 2 of its E03 file and another file on E04, neither of which Sonarr manages. */
    private bool $unmanaged = false;

    /** Whether Sonarr swapped the E03 and E04 files after the dialog opened, as a refresh from Sonarr records it. */
    private bool $refreshed = false;

    /** Whether Finished Output is Install, so a joined file replaces its parts without waiting in Staged Files. */
    private bool $autoAccept = true;

    /** The ledger the service writes what a person reorders down in, made when it is first asked for. */
    private ?OwedRenameRunsFactory $ledger = null;

    /** @var list<OwedReorder> What was written down when the choices were kept. */
    private array $owedWhenAnswered = [];

    /** The series held back as matched only by search, by title id, with the providers that hold it. */
    private FixedSearchMatchHolds $holds;

    protected function setUp(): void
    {
        $this->holds = FixedSearchMatchHolds::none();
    }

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
        self::assertSame([702], array_map(static fn($file): int => $file->id, $tabularr->namedOtherwise()));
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
        $started = $this->tabularrService()->start(30, [702 => 'e3'], ReorderFilesDialog::PARTS);

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame([RenameToEpisodeOrder::class], $this->launchedTasks());
        $options = $this->launched[0]['options'] ?? [];
        self::assertIsArray($options);
        $text = $options[RenameToEpisodeOrder::CHOSEN_PARTS] ?? '';
        self::assertIsString($text);
        self::assertSame([[701, 702]], ChosenEpisodes::fromText($text)->parts, 'part 1 is the file on the episode, by its library id');
        self::assertSame([51 => ['e3'], 52 => ['e3']], $this->answered, 'both parts are kept where Choose Episodes keeps them, so the part on the episode keeps it');
        self::assertStringContainsString('named as its parts', $started->getValue()->sentence);
        self::assertFalse($started->getValue()->warns);
    }

    public function testTwoFilesForOneEpisodeWithoutAMediaManagerAlsoAsk(): void
    {
        $service = $this->tabularrService();

        self::assertTrue($service->start(30, [702 => 'e3'], '')->isFailure());
        self::assertSame([], $this->launched);
        self::assertSame([], $this->answered, 'nothing is kept before the person answers');
        self::assertSame(['e3'], array_map(strval(...), array_keys($service->dialog(30, [702 => 'e3'])->getValue()->sharing())));
    }

    /**
     * With no media manager, the rename works on the series' folder and the join on one file, which
     * the queue does not keep apart, so a join queued beside the rename started at once and found no
     * parts (guest 1312, 2026-12-15). The rename queues the join itself once it named the parts.
     */
    public function testJoinIntoOneFileHasTheRenameQueueTheJoinOnceThePartsAreNamed(): void
    {
        $started = $this->tabularrService()->start(30, [702 => 'e3'], ReorderFilesDialog::JOIN);

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame([RenameToEpisodeOrder::class], $this->launchedTasks(), 'no join starts beside the rename');
        $options = $this->launched[0]['options'] ?? [];
        self::assertIsArray($options);
        $text = $options[RenameToEpisodeOrder::CHOSEN_PARTS] ?? '';
        self::assertIsString($text);
        $chosen = ChosenEpisodes::fromText($text);
        self::assertSame([[701, 702]], $chosen->parts);
        self::assertTrue($chosen->join, 'the rename queues the join on part 1 once it named the parts');
        self::assertStringContainsString(NameMark::fromStars('Once it has named them, it queues *Join Video Parts*, which joins the parts into one file'), $started->getValue()->sentence);

        $this->launched = [];
        self::assertTrue($this->tabularrService()->start(30, [702 => 'e3'], ReorderFilesDialog::PARTS)->isSuccess());
        self::assertFalse($this->chosenParts()->join, 'Keep as Parts joins nothing');
    }

    public function testAJoinWhoseMediaToolsAreMissingSaysWhatHappensAndWarns(): void
    {
        $this->refused = NameMark::fromStars('*Join Video Parts* cannot run: mkvmerge is not installed, or not on this machine\'s PATH.');

        $started = $this->tabularrService()->start(30, [702 => 'e3'], ReorderFilesDialog::JOIN);

        self::assertTrue($started->isSuccess(), 'the rename is queued all the same');
        self::assertSame([RenameToEpisodeOrder::class], $this->launchedTasks());
        self::assertTrue($started->getValue()->warns, 'a join that was not queued is never said as a success');
        self::assertSame(
            NameMark::fromStars('*Rename Files to Episode Order* is queued for this series, and it renames 2 files to the episodes you chose, with the files chosen for one episode named as its parts.')
            . NameMark::fromStars(' *Join Video Parts* was not queued, so the parts stay two files, and Plex shows them as one episode. *Join Video Parts* cannot run: mkvmerge is not installed, or not on this machine\'s PATH.')
            . NameMark::fromStars(' Then run *Join Video Parts* on the first part.'),
            $started->getValue()->sentence,
        );
        self::assertFalse($this->chosenParts()->join, 'a join that cannot run is not asked of the rename');
    }

    /**
     * Every file of an episode shows, also part 2 after Keep as Parts, and a file that shares its
     * episode with the one above it moves with it, because Tabularr keeps one answer for the episode
     * and the rename moves the files of one episode together.
     */
    public function testEveryFileOfAnEpisodeShowsAndAPartMovesWithTheFirst(): void
    {
        $this->withPart2 = true;
        $service = $this->tabularrService();

        $opened = $service->dialog(30)->getValue();
        self::assertSame([701, 703, 702], array_map(static fn($file): int => $file->id, $opened->files), 'part 2 is listed under part 1');
        self::assertSame([0, 701, 0], array_map(static fn($file): int => $file->follows, $opened->files));
        self::assertFalse($opened->files[1]->hasList());
        self::assertSame('It moves with the file above, because Tabularr keeps the files of one episode together.', ReorderFilesDialog::staysLine($opened->files[1]));

        $moved = $service->dialog(30, [701 => 'e7', 703 => 'e5'])->getValue();
        self::assertSame(['e7', 'e7'], [$moved->files[0]->chosen, $moved->files[1]->chosen], 'part 2 goes where part 1 goes, whatever is sent for it');
        self::assertSame('Reorder 2 Files', $moved->buttonLabel());
        self::assertSame([], $moved->sharing());

        $started = $service->start(30, [701 => 'e7'], '');
        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame([51 => ['e7']], $this->answered, 'the episode of both parts is answered once');
        self::assertStringContainsString('renames 2 files', $started->getValue()->sentence);
    }

    /** A file with a part of its own already cannot be named as a part of another episode, and nothing is kept or queued. */
    public function testAFileWithAPartAlreadyIsNotNamedAsAPartOfAnotherEpisode(): void
    {
        $this->withPart2 = true;

        $started = $this->tabularrService()->start(30, [702 => 'e3'], ReorderFilesDialog::PARTS);

        self::assertTrue($started->isInvalidArgumentFailure());
        self::assertSame([], $this->answered);
        self::assertSame([], $this->launched);
    }

    /**
     * The choices and the rename succeed or fail together: a queue that refuses the rename takes the
     * choices back, and a folder that cannot be read stops the press before any choice is kept.
     */
    public function testTheChoicesAreKeptOnlyWithTheRenameQueued(): void
    {
        $this->renameRefused = 'This server runs no jobs.';
        $refused = $this->tabularrService()->start(30, [701 => 'e5', 702 => 'e3'], '');

        self::assertTrue($refused->isFailure());
        self::assertSame('This server runs no jobs.', $refused->getMessage());
        self::assertSame([51 => ['e5'], 52 => ['e3']], $this->answered, 'the answers go with the queue');
        self::assertTrue($this->takenBack, 'a queue that fails takes the answers back');

        $this->answered = [];
        $this->renameRefused = '';
        $this->folderRead = false;
        $unread = $this->tabularrService()->start(30, [701 => 'e5', 702 => 'e3'], '');

        self::assertTrue($unread->isFailure());
        self::assertSame([], $this->answered, 'nothing is kept before every read is done');
        self::assertSame([], $this->launched);
    }

    /**
     * A series with no media manager whose only match is a search match nobody confirmed is renamed by
     * no run, so the dialog says what to confirm and offers no button, and a press keeps no answer
     * and queues nothing, rather than keeping the answers with a rename that renames nothing.
     */
    public function testASeriesMatchedOnlyBySearchSaysToConfirmItAndKeepsNoAnswer(): void
    {
        $this->holds = new FixedSearchMatchHolds([30 => ['TMDB']]);
        $service = $this->tabularrService();

        $dialog = $service->dialog(30)->getValue();
        $started = $service->start(30, [701 => 'e5', 702 => 'e3'], '');

        self::assertStringContainsString('TMDB match must be confirmed', $dialog->empty);
        self::assertTrue($started->isFailure());
        self::assertStringContainsString('TMDB match must be confirmed', $started->getMessage());
        self::assertSame([], $this->answered, 'no answer is kept for a rename that would rename nothing');
        self::assertSame([], $this->launched);
    }

    /**
     * Every file of an episode of a series Sonarr manages shows, also a part 2 Sonarr never imported,
     * which moves with part 1 and is named as its part on the new episode, and a file Sonarr does not
     * manage that is no part, which stays where it is.
     */
    public function testAPartSonarrDoesNotManageShowsAndMovesWithPartOne(): void
    {
        $this->unmanaged = true;
        $service = $this->service();

        $opened = $service->dialog(18, askSonarr: false)->getValue();
        self::assertSame([1, 2, 3, 5, 4, 6], array_map(static fn($file): int => $file->id, $opened->files));
        self::assertSame(3, $opened->files[3]->follows, 'part 2 moves with part 1');
        self::assertSame('It stays where it is, because Sonarr does not manage it.', ReorderFilesDialog::staysLine($opened->files[5]));
        self::assertSame(['code' => 'S01E04', 'title' => 'Landfall'], $opened->currentOf($opened->files[5]));

        $started = $service->start(18, [3 => '1231', 4 => '1230'], '', true);
        self::assertTrue($started->isSuccess(), $started->getMessage());
        $options = $this->launched[0]['options'] ?? [];
        self::assertIsArray($options);
        $text = $options[RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES] ?? '';
        self::assertIsString($text);
        $chosen = ChosenEpisodes::fromText($text);
        self::assertSame([3 => [1231], 4 => [1230]], $chosen->moves, 'Sonarr moves the files it manages, and only those');
        self::assertSame([[3, 5]], $chosen->parts, 'part 2 is named as the part of the episode part 1 moves to');
        $numbers = $chosen->numbers;
        ksort($numbers);
        self::assertSame([3 => [1, 4], 4 => [1, 3], 5 => [1, 4]], $numbers);
        $ids = $this->launched[0]['media_file_ids'] ?? [];
        self::assertIsArray($ids);
        sort($ids);
        self::assertSame([3, 4, 5], $ids);
        self::assertStringContainsString('for 3 files', $started->getValue()->sentence);
    }

    /**
     * Every list sends its episode, also one the person never touched, so a press after Sonarr moved
     * files since the dialog opened would send them back. It starts nothing, and the dialog drawn
     * again keeps only the choices of the files that are still where it showed them.
     */
    public function testAPressAfterTheFilesChangedStartsNothing(): void
    {
        $opened = $this->service()->dialog(18, askSonarr: false)->getValue();
        $seen = $opened->seen();
        $sent = [1 => '1229', 2 => '1228', 3 => '1230', 4 => '1231'];
        $this->refreshed = true;

        $started = $this->service()->start(18, $sent, '', true, $seen);

        self::assertTrue($started->isInvalidArgumentFailure());
        self::assertSame(ReorderFilesDialog::CHANGED, $started->getMessage());
        self::assertSame([], $this->launched, 'no file is sent back to the episode it was on');
        $fresh = $this->service()->dialog(18, $sent, askSonarr: false)->getValue();
        self::assertTrue($fresh->changedSince($seen));
        $kept = $fresh->withOnlyChoices($fresh->choicesStillMeant($sent, $seen));
        self::assertSame(['1229', '1228', '1231', '1230'], array_map(static fn($file): string => $file->chosen, $kept->files), 'the swap the person set stays, and the moved files are on their episodes');
        self::assertFalse($kept->changedSince($kept->seen()));
        self::assertFalse($opened->changedSince([]), 'a dialog that sent nothing is drawn as it is');
    }

    /** The tile of a part shows the episode title its file name gives in bold, without the release group or the part ending. */
    public function testThePartsTitleIsBoldWithoutItsEnding(): void
    {
        self::assertSame(['Show - S01E06 - [WEBDL-1080p] - ', 'Diabolic', ' -ECI - part2.mkv'], ReorderFilesDialog::nameParts('Show - S01E06 - [WEBDL-1080p] - Diabolic -ECI - part2.mkv'));
    }

    /** An episode title that ends in a mark of its own takes no second one, in the question or on the tiles. */
    public function testATitleThatEndsInAMarkTakesNoSecondOne(): void
    {
        $dialog = new ReorderFilesDialog(ReorderFilesDialog::SONARR, [], [
            ['key' => '7', 'label' => 'S01E07 Has Just Begun!', 'title' => 'Has Just Begun!'],
            ['key' => '8', 'label' => 'S01E08 Pilot', 'title' => 'Pilot'],
        ]);

        self::assertSame('Two files are set to S01E07 Has Just Begun!', $dialog->sharingSentence('7', 2));
        self::assertSame('Two files are set to S01E07 Has Just Begun!', $dialog->sharingLine('7', 2));
        self::assertSame('3 files are set to S01E08 Pilot:', $dialog->sharingSentence('8', 3));
        self::assertSame('Two files are set to S01E08 Pilot.', $dialog->sharingLine('8', 2));
    }

    /**
     * A join tells where the joined file is: Join Video Parts joins the parts after the rename, and
     * its own default keeps the joined file in Staged Files until the person accepts it, which comes
     * after the Finished Output setting, so the dialog never says the parts are joined when they
     * wait for that, whatever the setting is.
     */
    public function testAJoinWhoseFileWaitsInStagedFilesSaysSo(): void
    {
        foreach ([true, false] as $setting) {
            $this->autoAccept = $setting;
            $this->launched = [];

            $started = $this->tabularrService()->start(30, [702 => 'e3'], ReorderFilesDialog::JOIN);

            self::assertTrue($started->isSuccess(), $started->getMessage());
            self::assertStringEndsWith(NameMark::fromStars(' it queues *Join Video Parts*, which joins the parts into one file, which then waits on the *Staged Files* page until you accept it.'), $started->getValue()->sentence);
        }
    }

    /**
     * Each choice and the launch commit on their own, so all are written down before the first choice is
     * kept, and the row goes once the rename is queued, or once a refused rename took the choices back.
     */
    public function testWhatIsReorderedIsWrittenDownUntilTheRenameIsQueued(): void
    {
        foreach (['', 'The queue refused the rename.'] as $refusal) {
            $this->renameRefused = $refusal;
            $this->launched = [];
            $this->owedWhenAnswered = [];

            $started = $this->tabularrService()->start(30, [702 => 'e3'], ReorderFilesDialog::PARTS);

            self::assertSame($refusal === '', $started->isSuccess());
            $owed = $this->owedReorder();
            self::assertSame([30, '/tv/Show', 'themoviedb', $this->answered], [$owed->titleId, $owed->titlePath, $owed->service, $owed->answers]);
            self::assertSame([[701, 702]], ChosenEpisodes::fromText($owed->chosenParts)->parts);
            self::assertSame(getmypid(), $owed->writer->pid);
            self::assertSame([], $this->owed()->all()->getValue());
        }
    }

    /** The parts the first launch hands Rename Files to Episode Order. */
    private function chosenParts(): ChosenEpisodes
    {
        $options = $this->launched[0]['options'] ?? null;
        self::assertIsArray($options);
        $text = $options[RenameToEpisodeOrder::CHOSEN_PARTS] ?? '';
        self::assertIsString($text);

        return ChosenEpisodes::fromText($text);
    }

    /** What was written down when the choices were kept, which is one row. */
    private function owedReorder(): OwedReorder
    {
        self::assertCount(1, $this->owedWhenAnswered);

        return array_values($this->owedWhenAnswered)[0];
    }

    /** The ledger the service writes what a person reorders down in. */
    private function owed(): OwedReorderRepository
    {
        $this->ledger ??= new OwedRenameRunsFactory();

        return $this->ledger->reorders;
    }

    private function joins(): JoinAfterRename
    {
        $joins = self::createStub(JoinAfterRename::class);
        $joins->method('refusal')->willReturnCallback(fn(): ?string => $this->refused === '' ? null : $this->refused);

        return $joins;
    }

    private function stagedNote(): StagedOutputNote
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(fn(string $key): string => $key === 'tasks.default_finished_output' ? ($this->autoAccept ? 'install' : 'always-wait') : '');

        return new StagedOutputNote($config, new TaskRegistry());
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
                ['entryId' => 51, 'fileName' => 'Show - S01E03 - Pilot.mkv', 'now' => 'e3', 'title' => ''],
                ['entryId' => 52, 'fileName' => 'Show - S01E05 - Pilot Continued.mkv', 'now' => 'e5', 'title' => ''],
            ],
            'episodes' => [['key' => 'e3', 'label' => 'S01E03 Pilot', 'title' => 'Pilot'], ['key' => 'e5', 'label' => 'S01E05 Five', 'title' => 'Five'], ['key' => 'e7', 'label' => 'S01E07 Seven', 'title' => 'Seven']],
        ]));
        // The answers stand only with the rename queued in the step kept with them.
        $orders->method('answerTogether')->willReturnCallback(function (int $titleId, string $service, array $answers, callable $then): Result {
            /** @var array<int, list<string>> $answers */
            $this->answered = $answers;
            $this->owedWhenAnswered = $this->owed()->all()->getValue();
            $done = $then();
            self::assertInstanceOf(Result::class, $done);
            if ($done->isFailure()) {
                $this->takenBack = true;
            }

            return $done;
        });
        $renames = self::createStub(EpisodeRenameRepository::class);
        $renames->method('title')->willReturnCallback(fn(): Result => $this->folderRead ? Result::successWithArray(['title' => 'Show', 'titlePath' => '/tv/Show', 'kind' => 'series']) : Result::databaseFailure('The series could not be read.'));
        $renames->method('files')->willReturnCallback(fn(): Result => Result::successWithArray([
            new EpisodeRenameFile(701, '/tv/Show/Season 01/Show - S01E03 - Pilot' . ($this->withPart2 ? ' - part1' : '') . '.mkv', 1, [3], [51]),
            ...($this->withPart2 ? [new EpisodeRenameFile(703, '/tv/Show/Season 01/Show - S01E03 - Pilot - part2.mkv', 1, [3], [51])] : []),
            new EpisodeRenameFile(702, '/tv/Show/Season 01/Show - S01E05 - Pilot Continued.mkv', 1, [5], [52]),
        ]));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $launch): Result {
            /** @var array<string, mixed> $launch */
            if ($this->refused !== '' && ($launch['task_key'] ?? null) === (new TaskRegistry())->keyFor(JoinVideoParts::class)) {
                return Result::invalidArgumentFailure($this->refused);
            }
            if ($this->renameRefused !== '' && ($launch['task_key'] ?? null) === (new TaskRegistry())->keyFor(RenameToEpisodeOrder::class)) {
                return Result::invalidArgumentFailure($this->renameRefused);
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
            $this->stagedNote(),
            $this->joins(),
            $this->holds,
            $this->owed(),
            new ReorderRename($orders, $renames, $handler, new TaskRegistry(), new ResultHandler(new SpyLogger())),
        );
    }

    private function service(): ReorderFiles
    {
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method('sonarrPlacement')->willReturnCallback(fn(): Result => Result::successWithArray([
            'episodes' => [
                ['id' => 1228, 'season' => 1, 'number' => 1, 'title' => 'Pilot'],
                ['id' => 1229, 'season' => 1, 'number' => 2, 'title' => 'Murmurations'],
                ['id' => 1230, 'season' => 1, 'number' => 3, 'title' => 'The Dead Don\'t Stay Dead'],
                ['id' => 1231, 'season' => 1, 'number' => 4, 'title' => 'Landfall'],
            ],
            'files' => [
                ['fileId' => 1, 'path' => '/tv/Show/Season 01/Show - S01E01 - Murmurations.mkv', 'fileName' => 'Show - S01E01 - Murmurations.mkv', 'episodeIds' => [1228], 'listed' => true],
                ['fileId' => 2, 'path' => '/tv/Show/Season 01/Show - S01E02 - Pilot.mkv', 'fileName' => 'Show - S01E02 - Pilot.mkv', 'episodeIds' => [1229], 'listed' => true],
                ['fileId' => 3, 'path' => '/tv/Show/Season 01/Show - S01E03 - The Dead Dont Stay Dead' . ($this->unmanaged ? ' - part1' : '') . '.mkv', 'fileName' => 'Show - S01E03 - The Dead Dont Stay Dead' . ($this->unmanaged ? ' - part1' : '') . '.mkv', 'episodeIds' => [$this->refreshed ? 1231 : 1230], 'listed' => true],
                ...($this->unmanaged ? [['fileId' => 5, 'path' => '/tv/Show/Season 01/Show - S01E03 - The Dead Dont Stay Dead - part2.mkv', 'fileName' => 'Show - S01E03 - The Dead Dont Stay Dead - part2.mkv', 'episodeIds' => [1230], 'listed' => false]] : []),
                ['fileId' => 4, 'path' => '/tv/Show/Season 01/Show - S01E04 - The Long Night.mkv', 'fileName' => 'Show - S01E04 - The Long Night.mkv', 'episodeIds' => [$this->refreshed ? 1230 : 1231], 'listed' => true],
                ...($this->unmanaged ? [['fileId' => 6, 'path' => '/tv/Show/Season 01/Show - S01E04 - The Long Night (Sample).mkv', 'fileName' => 'Show - S01E04 - The Long Night (Sample).mkv', 'episodeIds' => [1231], 'listed' => false]] : []),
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
            $this->stagedNote(),
            $this->joins(),
            $this->holds,
            $this->owed(),
            self::createStub(ReorderRename::class),
        );
    }
}
