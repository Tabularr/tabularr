<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Servarr\Clients\ServarrNamingConfigClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrNamingConfig;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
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
 * episodes, keeps in the list a file whose name Sonarr keeps, and starts Rename Files in Media
 * Manager on the listed files alone. Sonarr has each file on its episode, so a person's answer
 * holds no file back.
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

    /** Whether Sonarr's Rename Episodes is checked, null where it did not say. */
    private ?bool $renames = true;

    /** The system the paths are read as, and null is this computer's. */
    private ?HostPlatform $host = null;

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

    /** A new name that holds a backslash, which Sonarr on Linux or a Mac can give, is listed whole. */
    public function testANewNameWithABackslashIsListedWhole(): void
    {
        $this->host = HostPlatform::Linux;
        $this->files = [self::file(102, 'S01E02 - Bo Fight.mkv')];
        $this->plan = [self::FOLDER . 'S01E02 - Bo Fight.mkv' => MediaManagerFileRename::rename(9, self::FOLDER . 'S01E02 - Bo Fight.mkv', self::FOLDER . 'S01E02 - AC\\DC.mkv')];

        self::assertSame(['S01E02 - AC\\DC.mkv'], array_map(static fn(RenameInSonarrRow $row): string => $row->newNameText(), $this->preview()->rows));
    }

    /**
     * While Rename Episodes is unchecked, Sonarr keeps every file name, also one that numbers another
     * episode than the one it has the file on, so the dialog says why none of them gets a new name
     * rather than what Rename would do.
     */
    public function testTheDialogSaysWhySonarrRenamesNoFile(): void
    {
        $this->files = [self::file(102, 'Happy.Endings.S01E02.mkv')];
        self::assertSame(RenameInSonarrPreview::RENAMES, $this->preview()->underList(), 'Sonarr renames files, and this name is right for it.');

        $this->renames = null;
        self::assertSame(RenameInSonarrPreview::RENAMES, $this->preview()->underList(), 'Sonarr did not say.');

        $this->renames = false;
        self::assertSame([RenameInSonarrPreview::KEEPS_NAMES, ''], [$this->preview()->underList(), $this->preview()->buttonLabel()]);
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
        $naming = self::createStub(ServarrNamingConfigClient::class);
        $naming->method('fetch')->willReturnCallback(fn(): Result => Result::successWithObject(new ServarrNamingConfig('sonarr', 'Sonarr', '', '', '', '', renames: $this->renames)));
        $commands = MediaManagerPorts::servarrCommands($processor, self::createStub(ServarrCommandProcessor::class), $planner, naming: $naming);
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $launch): Result {
            $this->launched[] = $launch;

            return Result::successWithArray(['job_id' => 1]);
        });

        return new RenameInSonarr($map, $paths, MediaManagerPorts::servarrTitles($commands, $logger), MediaManagerPorts::servarrRenamers($commands), $handler, new TaskRegistry(), new ResultHandler($logger), $this->host);
    }

    private static function file(int $id, string $name): FileNamedOtherwise
    {
        return new FileNamedOtherwise(1, $id, self::FOLDER . $name, $name);
    }
}
