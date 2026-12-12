<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Web\Presenters\RenameInSonarrPreview;
use App\Web\Presenters\RenameInSonarrRow;
use App\Web\Services\RenameInSonarr;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;

/**
 * Rename in Sonarr lists the names Sonarr's own rename preview gives the files named for other
 * episodes, keeps in the list a file whose name Sonarr keeps, leaves out a file a person decided
 * holds another episode until Sonarr has it there, and starts Rename Files in Media Manager on the
 * listed files alone.
 */
final class RenameInSonarrTest extends TestCase
{
    private const string FOLDER = '/tv/Happy Endings (2011)/Season 01/';

    /** @var list<FileNamedOtherwise> */
    private array $files = [];

    /** @var array<string, MediaManagerFileRename>|null The rename preview, or null where Sonarr does not answer. */
    private ?array $plan = [];

    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    /** @var Result<mixed>|null What Sonarr answers about the series, or null where it holds it. */
    private ?Result $resolved = null;

    public function testTheListHoldsSonarrsNewNameAndTheNameItKeeps(): void
    {
        $this->files = [self::file(102, 'S01E02 - Bo Fight.mkv'), self::file(103, 'S01E03 - Barefoot Pedaler.mkv')];
        $this->plan = [self::FOLDER . 'S01E02 - Bo Fight.mkv' => MediaManagerFileRename::rename(9, self::FOLDER . 'S01E02 - Bo Fight.mkv', self::FOLDER . 'S01E02 - The Quicksand Girlfriend.mkv')];

        $preview = $this->preview();

        self::assertSame(
            [[102, 'S01E02 - Bo Fight.mkv', 'S01E02 - The Quicksand Girlfriend.mkv'], [103, 'S01E03 - Barefoot Pedaler.mkv', 'Sonarr keeps this name']],
            array_map(static fn(RenameInSonarrRow $row): array => [$row->fileId, $row->nameNow, $row->newNameText()], $preview->rows),
        );
        self::assertSame([[102], 'Rename 1 File', ''], [$preview->renamedIds(), $preview->buttonLabel(), $preview->emptyText()]);
    }

    /**
     * A file a person decided holds the episode its name gives waits while Sonarr still has it under
     * another episode, and is listed once Sonarr has it there, which the name Sonarr gives it tells.
     */
    public function testAFileDecidedToHoldAnotherEpisodeWaitsUntilSonarrHasItThere(): void
    {
        $this->files = [self::file(102, 'S01E02 - Bo Fight.mkv', chosen: 'Bo Fight')];
        $this->plan = [self::FOLDER . 'S01E02 - Bo Fight.mkv' => MediaManagerFileRename::rename(9, self::FOLDER . 'S01E02 - Bo Fight.mkv', self::FOLDER . 'S01E02 - The Quicksand Girlfriend.mkv')];
        self::assertSame([[], RenameInSonarrPreview::MOVE_FIRST, ''], [$this->preview()->rows, $this->preview()->emptyText(), $this->preview()->buttonLabel()]);

        $this->plan = [self::FOLDER . 'S01E02 - Bo Fight.mkv' => MediaManagerFileRename::rename(9, self::FOLDER . 'S01E02 - Bo Fight.mkv', self::FOLDER . 'S01E10 - Bo Fight.mkv')];
        self::assertSame([102], $this->preview()->renamedIds(), 'Moved in Manage Episodes, the file takes the number of its episode.');
    }

    public function testASonarrThatDoesNotAnswerLeavesNothingToRename(): void
    {
        $this->files = [self::file(102, 'S01E02 - Bo Fight.mkv')];
        $this->plan = null;

        self::assertSame([RenameInSonarrPreview::NO_ANSWER, ''], [$this->preview()->emptyText(), $this->preview()->buttonLabel()]);
        $this->files = [];
        self::assertSame(RenameInSonarrPreview::NONE, $this->preview()->emptyText());
    }

    public function testRenameStartsTheTaskOnTheListedFilesAlone(): void
    {
        $this->files = [self::file(102, 'S01E02 - Bo Fight.mkv'), self::file(103, 'S01E03 - Barefoot Pedaler.mkv')];
        $this->plan = [self::FOLDER . 'S01E02 - Bo Fight.mkv' => MediaManagerFileRename::rename(9, self::FOLDER . 'S01E02 - Bo Fight.mkv', self::FOLDER . 'S01E02 - The Quicksand Girlfriend.mkv')];

        self::assertTrue($this->service()->start(1, [102, 103, 555])->isSuccess());
        self::assertSame([['task_key' => (new TaskRegistry())->keyFor(RenameFilesInMediaManager::class), 'media_file_ids' => [102], 'trigger_source' => 'manual']], $this->launched, 'A file the dialog does not cover, or whose name Sonarr keeps, is never sent.');
        self::assertTrue($this->service()->start(1, [555])->isInvalidArgumentFailure());
    }

    /**
     * A series deleted in Sonarr since the last sync is one Sonarr answers it does not hold, so the
     * dialog says so, never that Sonarr did not answer, and offers no rename.
     */
    public function testASeriesSonarrNoLongerHoldsSaysSo(): void
    {
        $this->files = [self::file(102, 'S01E02 - Bo Fight.mkv')];
        $this->resolved = Result::commandFailure('Sonarr does not hold this series.')->withFailureReason(MediaManagerNoItemReason::NotMatched);

        self::assertSame([RenameInSonarrPreview::NOT_HELD, ''], [$this->preview()->emptyText(), $this->preview()->buttonLabel()]);
        self::assertTrue($this->service()->start(1, [102])->isFailure());
        self::assertSame([], $this->launched, 'Nothing is renamed in a Sonarr that no longer holds the series.');
    }

    /**
     * A second tab listed a file before a person decided, in this tab, that it holds another episode
     * than the one Sonarr has it under. Its Rename names the file, and the file is left, because
     * Sonarr would give it the name of the wrong episode, as the dialog drawn now would not list it.
     */
    public function testRenameLeavesAFileTheListOfAnotherTabHeldBeforeAPersonDecided(): void
    {
        $this->files = [self::file(102, 'S01E02 - Bo Fight.mkv', chosen: 'Bo Fight'), self::file(104, 'S01E04 - Pilot Light.mkv')];
        $this->plan = [
            self::FOLDER . 'S01E02 - Bo Fight.mkv'    => MediaManagerFileRename::rename(9, self::FOLDER . 'S01E02 - Bo Fight.mkv', self::FOLDER . 'S01E02 - The Quicksand Girlfriend.mkv'),
            self::FOLDER . 'S01E04 - Pilot Light.mkv' => MediaManagerFileRename::rename(10, self::FOLDER . 'S01E04 - Pilot Light.mkv', self::FOLDER . 'S01E04 - Spooky Endings.mkv'),
        ];

        $started = $this->service()->start(1, [102, 104]);
        self::assertTrue($started->isSuccess());
        self::assertSame([[104]], array_map(static fn(array $launch): mixed => $launch['media_file_ids'], $this->launched), 'Only the file Sonarr would name for its own episode is renamed.');
        self::assertSame(['queued' => [104], 'left' => 1], $started->getValue(), 'The dialog is told that a file of its list was left out.');
    }

    private function preview(): RenameInSonarrPreview
    {
        $preview = $this->service()->preview(1);
        self::assertTrue($preview->isSuccess(), $preview->getMessage());

        return $preview->getValue();
    }

    private function service(): RenameInSonarr
    {
        $logger = new SpyLogger();
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method('namedOtherwiseFiles')->willReturnCallback(fn(): Result => Result::successWithArray($this->files === [] ? [] : [1 => $this->files]));
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('/tv/Happy Endings (2011)');
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/tv/Happy Endings (2011)', 'http://host', 'key', 1, 'Sonarr');
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('resolveTitle')->willReturnCallback(fn(): Result => $this->resolved ?? Result::successWithObject(new ServarrTitleRef($context, 34)));
        $planner = self::createStub(ServarrFileRenameProcessor::class);
        $planner->method('plan')->willReturnCallback(fn(): Result => $this->plan === null ? Result::commandFailure('Could not read the rename suggestions.') : Result::successWithArray($this->plan));
        $commands = MediaManagerPorts::servarrCommands($processor, self::createStub(ServarrCommandProcessor::class), $planner);
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $launch): Result {
            $this->launched[] = $launch;

            return Result::successWithArray(['job_id' => 1]);
        });

        return new RenameInSonarr($map, $paths, MediaManagerPorts::servarrTitles($commands, $logger), MediaManagerPorts::servarrRenamers($commands), $handler, new TaskRegistry(), new ResultHandler($logger));
    }

    private static function file(int $id, string $name, string $chosen = ''): FileNamedOtherwise
    {
        return new FileNamedOtherwise(1, $id, self::FOLDER . $name, $name, $chosen);
    }
}
