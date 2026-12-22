<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\UntrackedFileCounter;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\DeleteTitle;
use App\Tasks\User\Manage\MoveToTrash;
use App\Web\Controllers\SelectionTrashController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ModalArt;
use App\Web\Security\CsrfService;
use App\Web\Services\FileTrashLauncher;
use App\Web\Services\MediaTableService;
use App\Web\Services\NewSubtitleTrashWarning;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Services\SelectionHash;
use App\Web\Services\SelectionTrashDialog;
use App\Web\Services\SelectionTrashResolver;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;
use Tests\Support\Web\ReadsTriggerRows;

/**
 * The Delete dialog previews without launching, and a post launches only the previewed scope.
 *
 * The library holds one title, Show, with three live files. The table's filters show file 1
 * alone, so file 2 of a 1-and-2 selection is hidden by the filters.
 */
final class SelectionTrashControllerTest extends TestCase
{
    use ReadsTriggerRows;

    use CreatesTemporaryDirectories;
    /** How many of the dialog's files Bazarr downloaded, by the files it is asked about. */
    private int $fromBazarr = 0;

    /** @var list<int> */
    private array $askedAboutBazarr = [];

    private const string SHOW = '/media/Show';

    private TaskHandler&MockObject $taskHandler;
    /** @var list<int> */
    private array $shownIds = [1];
    private bool $titleFolders = true;
    private bool $folderReadFails = false;
    private bool $titleReadFails = false;
    private bool $ownedBySonarr = false;
    private string $trashDir = '';
    /** @var array<string, mixed> What the title's artwork lookup answers. */
    private array $artwork = [];
    /** @var array{template: string, data: array<mixed>}|null */
    private ?array $rendered = null;

    protected function setUp(): void
    {
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->trashDir = sys_get_temp_dir();
    }

    // The dialog

    public function testTheDialogDescribesEveryModeWithoutLaunching(): void
    {
        $this->ownedBySonarr = true;
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->dialog($this->get(['files' => ['1', '2'], 'filter' => 'active']));

        self::assertSame('partials/ctx-dialog-trash.php', $this->rendered['template'] ?? '');
        self::assertSame('filter=active', $this->at('filterQuery'));
        self::assertSame('files', $this->at('description', 'mode'));
        self::assertSame(2, $this->at('description', 'files', 'resolution', 'all', 'count'));
        self::assertSame(SelectionHash::ofIds([1, 2]), $this->at('description', 'files', 'resolution', 'all', 'hash'));
        self::assertSame(1, $this->at('description', 'files', 'resolution', 'hidden', 'count'));
        self::assertSame([self::SHOW], $this->at('description', 'folders', 'folders'));
        self::assertSame(3, $this->at('description', 'folders', 'resolution', 'all', 'count'));
        self::assertSame(
            [['id' => 7, 'name' => 'Show', 'path' => self::SHOW, 'fileCount' => 3, 'selectedCount' => 2, 'groups' => [[
                'folder' => self::SHOW,
                'files' => [['name' => 'E1.mkv', 'hidden' => false], ['name' => 'E2.mkv', 'hidden' => true], ['name' => 'E3.mkv', 'hidden' => true]],
            ]]]],
            $this->at('description', 'titles', 'titles'),
        );
        self::assertSame(['enabled' => true, 'label' => 'Remove from Sonarr', 'reason' => '', 'names' => ['Sonarr']], $this->at('description', 'titles', 'removal'));
        self::assertSame(['enabled' => true, 'label' => 'Unmonitor in Sonarr', 'reason' => '', 'names' => ['Sonarr']], $this->at('description', 'files', 'unmonitor'));
    }

    /**
     * The dialog describes every selected file, and a selection of every row of a large
     * library ran PHP out of memory, so past SELECTION_PATHS_MAX it says why it does not open
     * before it reads anything.
     */
    public function testTheDialogRefusesASelectionPastItsCeilingBeforeReadingIt(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');
        $files = array_map(strval(...), range(1, SettingsRegistry::SELECTION_PATHS_MAX + 1));

        $response = $this->controller()->dialog($this->get(['files' => $files]));

        self::assertStringContainsString('Delete opens at most 10,000 files at once, and this selection holds 10,001. Select fewer files, or select their folders, which go to the trash whole.', $response->getBody());
        self::assertNull($this->rendered, 'The dialog template is not rendered at all.');
    }

    /**
     * A subtitle Bazarr downloaded stays wanted in Bazarr, so the dialog counts the selected
     * files Bazarr downloaded for its warning, and a dialog with none warns of nothing.
     */
    public function testTheDialogCountsTheSelectedSubtitlesBazarrDownloaded(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');
        $this->controller()->dialog($this->get(['files' => ['1', '2']]));
        self::assertSame(0, $this->at('bazarrFiles'));

        $this->fromBazarr = 2;
        $this->controller()->dialog($this->get(['files' => ['1', '2']]));

        self::assertSame([1, 2], $this->askedAboutBazarr);
        self::assertSame(2, $this->at('bazarrFiles'));
    }

    /**
     * A folder read that fails is not a folder with no file. Delete says the database did not
     * answer, opens nothing to run, and moves nothing.
     */
    public function testAFailedFolderReadSaysTheDatabaseDidNotAnswer(): void
    {
        $this->folderReadFails = true;
        $this->taskHandler->expects(self::never())->method('launch');

        $dialog = $this->controller()->dialog($this->get(['folders' => [self::SHOW]]));
        $post = $this->controller()->submit($this->post(['folders' => [self::SHOW], 'operation_mode' => 'folders']));

        foreach ([$dialog, $post] as $response) {
            self::assertStringContainsString(PathActionPlanBuilder::DATABASE_SILENT, $response->getBody());
            self::assertStringNotContainsString('in the library', $response->getBody());
        }
        self::assertNull($this->rendered);
    }

    /**
     * A failed read of the title's files refuses the dialog and the post, in Titles and in Files
     * alike, so Delete Title never runs on a list the read could not complete.
     */
    public function testAFailedTitleReadSaysTheDatabaseDidNotAnswer(): void
    {
        $this->titleReadFails = true;
        $this->taskHandler->expects(self::never())->method('launch');

        $responses = [
            $this->controller()->dialog($this->get(['titles' => ['7'], 'title_locked' => '1'])),
            $this->controller()->dialog($this->get(['files' => ['1']])),
            $this->controller()->submit($this->post(['titles' => ['7'], 'title_locked' => '1', 'operation_mode' => 'titles', 'titles_hash' => SelectionHash::ofIds([1, 2, 3])])),
            $this->controller()->submit($this->post(['files' => ['1'], 'operation_mode' => 'files'])),
        ];

        foreach ($responses as $response) {
            self::assertStringContainsString('The database did not answer, so the titles could not be read. Nothing was changed.', $response->getBody());
            self::assertStringNotContainsString('belongs to a title', $response->getBody());
        }
        self::assertNull($this->rendered);
    }

    /** The detail panel's Delete Title sends the title alone and opens on Titles. */
    public function testATitleSelectionOpensOnTitles(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');
        $this->controller()->dialog($this->get(['titles' => ['7'], 'mode' => 'titles']));

        self::assertSame('titles', $this->at('description', 'mode'));
        self::assertSame([1, 2, 3], $this->at('description', 'titles', 'fileIds'));
        self::assertSame(3, $this->at('description', 'files', 'resolution', 'all', 'count'));
    }

    /** Delete Title opens locked to the title, and the lock outlives a post it refuses. */
    public function testDeleteTitleStaysLockedToTheTitle(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');
        $this->controller()->dialog($this->get(['titles' => ['7'], 'title_locked' => '1', 'mode' => 'files']));

        self::assertSame('titles', $this->at('description', 'mode'));
        self::assertTrue($this->at('operationModeData', 'locked'));
        self::assertSame('', $this->at('filterQuery'), 'The lock is the form\'s own field, not one of the table\'s filters.');

        $this->controller()->submit($this->post(['titles' => ['7'], 'title_locked' => '1', 'operation_mode' => 'files', 'titles_hash' => 'stale']));

        self::assertSame('titles', $this->at('description', 'mode'));
        self::assertTrue($this->at('operationModeData', 'locked'));
        self::assertSame('The titles changed after this dialog opened. Close it and try again.', $this->at('errorMessage'));
    }

    /** The table's own Delete keeps the switch. */
    public function testADeleteFromTheTableIsNotLocked(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');
        $this->controller()->dialog($this->get(['files' => ['1', '2']]));

        self::assertFalse($this->at('operationModeData', 'locked'));
    }

    /** A title with nothing to delete says so rather than offering its files. */
    public function testALockedTitleWithNoFileSaysWhy(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');
        $this->controller()->dialog($this->get(['titles' => ['99'], 'title_locked' => '1']));

        self::assertSame('titles', $this->at('description', 'mode'));
        self::assertNotSame('', $this->at('description', 'titles', 'reason'));
        self::assertSame('', $this->at('errorMessage'), 'The Titles mode draws the reason, so the dialog says it once.');
    }

    /** Every selected file belongs to Show, so the dialog is about one title and draws its art. */
    public function testADialogAboutOneTitleCarriesTheTitlesArt(): void
    {
        $this->artwork = ['release_year' => 2007, 'poster' => '/artwork/7/poster', 'fanart' => '', 'banner' => '/artwork/7/banner'];
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->dialog($this->get(['files' => ['1', '2']]));

        $art = $this->at('art');
        self::assertInstanceOf(ModalArt::class, $art);
        self::assertSame('Show', $art->name);
        self::assertSame(['2007'], $art->meta, 'The dialog counts the files of its mode.');
        self::assertSame('/artwork/7/banner', $art->backdrop);
        self::assertSame('/artwork/7/poster', $art->poster);
    }

    public function testATitleWithNoArtworkKeepsThePlainHeader(): void
    {
        $this->artwork = ['release_year' => 2007, 'poster' => '', 'fanart' => '', 'banner' => ''];
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->dialog($this->get(['titles' => ['7'], 'mode' => 'titles']));

        self::assertNull($this->at('art'));
    }

    /** A folder above a title folder would trash other titles, so Folders is refused. */
    public function testFoldersIsRefusedAboveATitleFolder(): void
    {
        $this->titleFolders = false;
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->dialog($this->get(['files' => ['1'], 'mode' => 'folders']));

        self::assertSame('files', $this->at('description', 'mode'));
        self::assertNotSame('', $this->at('description', 'folders', 'reason'));
        self::assertFalse($this->at('operationModeData', 'options', 1, 'enabled'));
    }

    // Files and Folders

    public function testFilesLaunchesOnlyTheShownIds(): void
    {
        $this->taskHandler->expects(self::once())->method('launch')->with(self::callback(
            static fn(array $launch): bool => $launch['task_key'] === TaskKeys::of(MoveToTrash::class)
                && $launch['media_file_ids'] === [1]
                && $launch['trigger_source'] === 'manual'
                && ($launch['options'] ?? null) === [
                    'ask_connections_to_rescan' => true,
                    'unmonitor_in_media_manager' => true,
                    'dry_run' => false,
                ],
        ))->willReturn(Result::successWithArray(['job_id' => 17]));

        $response = $this->controller()->submit($this->post([
            'files' => ['1', '2'], 'operation_mode' => 'files',
            'files_hash' => SelectionHash::ofIds([1]),
            'ask_connections_to_rescan' => '1', 'unmonitor_in_media_manager' => '1',
        ]));

        $trigger = $this->trigger($response);
        self::assertSame(['files', [1], 1, 17], [$trigger['mode'], $trigger['fileIds'], $trigger['fileCount'], $trigger['jobId']]);
        // The folder of the files the filters show part of stays on the table, with its hidden file.
        self::assertSame([], $trigger['folderPaths']);
    }

    /**
     * The Dry Run button of Files, which posts `dry_run`, starts a dry run of Move to Trash, which moves nothing, so no row
     * leaves the table and the selection stays.
     */
    public function testADryRunOfFilesLeavesEveryRowAndNamesItsRun(): void
    {
        $captured = $this->captureLaunch();

        $response = $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'files',
            'files_hash' => SelectionHash::ofIds([1]),
            'ask_connections_to_rescan' => '1', 'dry_run' => '1',
        ]));

        self::assertSame(TaskKeys::of(MoveToTrash::class), $captured->input['task_key'] ?? null);
        self::assertSame(['ask_connections_to_rescan' => true, 'unmonitor_in_media_manager' => false, 'dry_run' => true], $captured->input['options'] ?? null);
        $trigger = $this->trigger($response);
        self::assertTrue($trigger['dryRun']);
        self::assertSame(['files', 9, [], [], []], [$trigger['mode'], $trigger['jobId'], $trigger['fileIds'], $trigger['folderPaths'], $trigger['selectedFolders']]);
    }

    /** The Dry Run button of Titles starts a dry run of Delete Title with the choices made. */
    public function testADryRunOfTitlesStartsADryRunOfDeleteTitle(): void
    {
        $this->shownIds = [1, 2, 3];
        $captured = $this->captureLaunch();

        $response = $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'titles', 'titles_hash' => SelectionHash::ofIds([1, 2, 3]), 'dry_run' => '1',
        ]));

        self::assertSame(TaskKeys::of(DeleteTitle::class), $captured->input['task_key'] ?? null);
        self::assertSame(['remove_from_media_manager' => false, 'add_list_exclusion' => false, 'ask_connections_to_rescan' => false, 'dry_run' => true], $captured->input['options'] ?? null);
        self::assertTrue($this->trigger($response)['dryRun']);
    }

    /**
     * Edit Options on a dry run opens the dialog on the run's choices with Confirm Removal off, and
     * no Dry Run state, because the Dry Run button starts a dry run by itself. The choices never
     * reach the table filters the dialog posts with.
     */
    public function testEditOptionsOpensTheDialogOnTheDryRunsChoices(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');
        $this->controller()->dialog($this->get([
            'files' => ['1'], 'files_locked' => '1', 'edit' => '1', 'filter' => 'active',
            'ask_connections_to_rescan' => '1', 'unmonitor_in_media_manager' => '1', 'confirm_removal' => '1',
        ]));

        self::assertSame(
            ['confirm_removal' => false, 'ask_connections_to_rescan' => true, 'unmonitor_in_media_manager' => true, 'remove_from_media_manager' => false, 'add_list_exclusion' => false, 'dry_run' => false],
            $this->at('choices'),
        );
        self::assertSame('filter=active', $this->at('filterQuery'));
    }

    public function testFoldersTrashesEveryFileOfTheFolders(): void
    {
        $this->shownIds = [1, 2, 3];
        $this->taskHandler->expects(self::once())->method('launch')->with(self::callback(
            static fn(array $launch): bool => $launch['task_key'] === TaskKeys::of(MoveToTrash::class)
                && $launch['media_file_ids'] === [1, 2, 3],
        ))->willReturn(Result::successWithArray(['job_id' => 4]));

        $response = $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'folders',
            'folders_hash' => SelectionHash::ofIds([1, 2, 3]),
        ]));

        self::assertSame([self::SHOW], $this->trigger($response)['folderPaths']);
    }

    /**
     * New Subtitles opens the dialog locked to Files, because Folders or Titles there would also
     * trash the videos beside the subtitles. The dialog offers Files alone, and a post that names
     * another mode still trashes only the files.
     */
    public function testADialogLockedToFilesOffersFilesAloneAndTrashesOnlyTheFiles(): void
    {
        $this->shownIds = [1, 2, 3];
        $this->controller()->dialog($this->get(['files' => ['1'], 'mode' => 'folders', 'files_locked' => '1']));

        self::assertSame('files', $this->at('description', 'mode'));
        self::assertTrue($this->at('operationModeData', 'filesLocked'));
        self::assertSame(['files'], self::modeValues($this->at('operationModeData', 'options')));

        $this->taskHandler->expects(self::once())->method('launch')->with(self::callback(
            static fn(array $launch): bool => $launch['media_file_ids'] === [1],
        ))->willReturn(Result::successWithArray(['job_id' => 4]));
        $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'folders', 'files_locked' => '1',
            'files_hash' => SelectionHash::ofIds([1]),
            'folders_hash' => SelectionHash::ofIds([1, 2, 3]),
        ]));
    }

    /**
     * The modes a mode switch offers, by their values.
     *
     * @return list<string>
     */
    private static function modeValues(mixed $options): array
    {
        self::assertIsArray($options);

        return array_values(array_map(static fn(mixed $option): string => is_array($option) ? Cast::toString($option['value'] ?? '') : '', $options));
    }

    public function testAChangedSelectionReRendersWithoutLaunching(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->submit($this->post([
            'files' => ['1', '2'], 'operation_mode' => 'files',
            'files_hash' => str_repeat('0', 64),
        ]));

        self::assertStringContainsString('changed after this dialog opened', Cast::toString($this->at('errorMessage')));
    }

    public function testFilesRefusesASelectionWhoseEveryFileTheFiltersHide(): void
    {
        $this->shownIds = [];
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'files',
            'files_hash' => SelectionHash::ofIds([]),
        ]));

        self::assertSame('The filters hide every file in this selection.', $this->at('errorMessage'));
    }

    public function testTheTrashDirectoryIsRefused(): void
    {
        $this->trashDir = $this->createTemporaryDirectory('selection-trash-root');
        $this->taskHandler->expects(self::never())->method('launch');

        $response = $this->controller()->submit($this->post([
            'folders' => [$this->trashDir], 'operation_mode' => 'folders',
        ]));

        self::assertStringContainsString('The trash folder cannot go to the trash', $response->getBody());
    }

    // Titles

    /** An unchecked box posts nothing, and the run still says no rather than taking a default. */
    public function testTitlesTrashesEveryFileOfTheTitleAndKeepsItInTheMediaManager(): void
    {
        $this->ownedBySonarr = true;
        $captured = $this->captureLaunch();

        $response = $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'titles', 'titles_hash' => SelectionHash::ofIds([1, 2, 3]),
        ]));

        self::assertSame(TaskKeys::of(DeleteTitle::class), $captured->input['task_key'] ?? null);
        self::assertSame([1, 2, 3], $captured->input['media_file_ids'] ?? null);
        self::assertSame(
            ['remove_from_media_manager' => false, 'add_list_exclusion' => false, 'ask_connections_to_rescan' => false, 'dry_run' => false],
            $captured->input['options'] ?? null,
        );
        $trigger = $this->trigger($response);
        self::assertSame(['titles', [self::SHOW], 3, 1], [$trigger['mode'], $trigger['folderPaths'], $trigger['fileCount'], $trigger['titleCount']]);
    }

    public function testARemovalWithoutConfirmRemovalIsRefused(): void
    {
        $this->ownedBySonarr = true;
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'titles', 'titles_hash' => SelectionHash::ofIds([1, 2, 3]),
            'remove_from_media_manager' => '1',
        ]));

        self::assertSame(NameMark::fromStars('Check *Confirm Removal* to remove the titles from Sonarr.'), $this->at('errorMessage'));
        self::assertSame('titles', $this->at('description', 'mode'));
        self::assertTrue($this->at('choices', 'remove_from_media_manager'));
    }

    public function testAConfirmedRemovalCarriesTheExclusion(): void
    {
        $this->ownedBySonarr = true;
        $captured = $this->captureLaunch();

        $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'titles', 'titles_hash' => SelectionHash::ofIds([1, 2, 3]),
            'remove_from_media_manager' => '1', 'confirm_removal' => '1', 'add_list_exclusion' => '1',
        ]));

        self::assertSame(
            ['remove_from_media_manager' => true, 'add_list_exclusion' => true, 'ask_connections_to_rescan' => false, 'dry_run' => false],
            $captured->input['options'] ?? null,
        );
    }

    /** No media manager owns the title, so a posted removal has nothing to remove from. */
    public function testARemovalNoMediaManagerCoversIsDropped(): void
    {
        $captured = $this->captureLaunch();

        $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'titles', 'titles_hash' => SelectionHash::ofIds([1, 2, 3]),
            'remove_from_media_manager' => '1', 'add_list_exclusion' => '1',
        ]));

        self::assertSame(
            ['remove_from_media_manager' => false, 'add_list_exclusion' => false, 'ask_connections_to_rescan' => false, 'dry_run' => false],
            $captured->input['options'] ?? null,
        );
    }

    public function testChangedTitlesAreRefused(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'titles', 'titles_hash' => SelectionHash::ofIds([1]),
        ]));

        self::assertStringContainsString('The titles changed', Cast::toString($this->at('errorMessage')));
    }

    /** The re-render lists the titles as they are now, so the removal asks for a new Confirm Removal. */
    public function testChangedTitlesAskForConfirmRemovalAgain(): void
    {
        $this->ownedBySonarr = true;
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->submit($this->post([
            'files' => ['1'], 'operation_mode' => 'titles', 'titles_hash' => SelectionHash::ofIds([1]),
            'remove_from_media_manager' => '1', 'confirm_removal' => '1',
        ]));

        self::assertStringContainsString('The titles changed', Cast::toString($this->at('errorMessage')));
        self::assertTrue($this->at('choices', 'remove_from_media_manager'));
        self::assertFalse($this->at('choices', 'confirm_removal'));
    }

    // Fixtures

    /** @return object{input: array<mixed>} */
    private function captureLaunch(): object
    {
        $captured = new class {
            /** @var array<mixed> */
            public array $input = [];
        };
        $this->taskHandler->expects(self::once())->method('launch')->willReturnCallback(
            static function (array $input) use ($captured): Result {
                $captured->input = $input;
                return Result::successWithArray(['job_id' => 9]);
            },
        );

        return $captured;
    }

    /** @param array<string, mixed> $query */
    private function get(array $query): Request
    {
        return new Request('GET', '/partials/ctx-dialog/trash', $query);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/partials/ctx-dialog/trash', ['filter' => 'active'], [], $body);
    }

    /** The value at a path into the data the dialog was rendered with. */
    private function at(string|int ...$path): mixed
    {
        self::assertNotNull($this->rendered, 'The dialog was not rendered.');
        $value = $this->rendered['data'];
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /** @return array<mixed> */
    private function trigger(Response $response): array
    {
        return self::triggerDetail($response, 'ctx:selectionTrashed', ['fileIds', 'folderPaths', 'selectedFolders']);
    }

    private function controller(): SelectionTrashController
    {
        $newSubtitles = $this->createStub(NewSubtitleTrashWarning::class);
        $newSubtitles->method('managerDownloads')->willReturnCallback(function (array $ids): int {
            $this->askedAboutBazarr = Cast::toPositiveIntList($ids);

            return $this->fromBazarr;
        });
        $paths = [1 => self::SHOW . '/E1.mkv', 2 => self::SHOW . '/E2.mkv', 3 => self::SHOW . '/E3.mkv'];
        $browser = $this->createStub(MediaTableService::class);
        $browser->method('fetchSelectionIds')->willReturnCallback(fn(): Result => Result::successWithArray($this->shownIds));
        $browser->method('fetchTitleArtwork')->willReturnCallback(fn(): Result => Result::successWithArray($this->artwork));
        $scope = $this->createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByIds')->willReturnCallback(static function (array $ids, callable $onFile) use ($paths): bool {
            foreach ($ids as $id) {
                if (is_int($id) && isset($paths[$id])) {
                    $onFile($id, $paths[$id]);
                }
            }
            return true;
        });
        $scope->method('streamLiveFilesByFolderPaths')->willReturnCallback(function (array $folders, callable $onFile) use ($paths): bool {
            if ($this->folderReadFails) {
                return false;
            }
            foreach ($paths as $id => $path) {
                foreach ($folders as $folder) {
                    if (is_string($folder) && str_starts_with($path, $folder . '/')) {
                        $onFile($id, $path);
                        break;
                    }
                }
            }
            return true;
        });

        $files = $this->createStub(MediaFileRepository::class);
        $files->method('collectTitleIdsForFiles')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray($ids === [] ? [] : [7]));
        $files->method('findLiveFileIdsByTitleIds')->willReturnCallback(fn(array $ids): Result => $this->titleReadFails
            ? Result::databaseFailure('execute failed (1): integer overflow')
            : Result::successWithArray(in_array(7, $ids, true) ? [1, 2, 3] : []));
        $identity = $this->createStub(MediaIdentityRepository::class);
        $identity->method('findTitleNamesByIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray(
            in_array(7, $ids, true) ? [7 => ['title' => 'Show', 'title_path' => self::SHOW]] : [],
        ));
        $titlePaths = $this->createStub(TitlePathResolver::class);
        $titlePaths->method('isTitleOrBelowPath')->willReturnCallback(fn(string $path): bool => $this->titleFolders && str_starts_with($path, self::SHOW));
        $titlePaths->method('getTitlePath')->willReturnArgument(0);

        $context = $this->createStub(ServarrContext::class);
        $context->method('getType')->willReturn('sonarr');
        $context->method('notifiesOnChanges')->willReturn(true);
        $contexts = $this->createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturnCallback(fn(): ?ServarrContext => $this->ownedBySonarr ? $context : null);
        $mediaServers = $this->createStub(MediaServerNotifyOptionsResolver::class);
        $mediaServers->method('resolve')->willReturn(['names' => [], 'reason' => 'No media server.']);

        $resultHandler = $this->createStub(ResultHandler::class);
        $counter = new UntrackedFileCounter(
            $scope,
            $this->createStub(UnreachableRootGuard::class),
            $this->createStub(MonotonicClock::class),
            $this->createStub(\App\Config\Registry\LibraryRegistry::class),
        );
        $managers = new MediaManagerUpdateOptionsResolver(new ServarrPathContexts($contexts), $titlePaths, new MediaManagerFileRenamers([]));
        $dialog = new SelectionTrashDialog(
            new SelectionTrashResolver($browser, $scope, $counter, $resultHandler),
            $files,
            $identity,
            $titlePaths,
            $managers,
            new AskConnectionsOptionsResolver($managers, $mediaServers),
        );

        $settings = $this->createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $renderer = $this->createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(function (string $template, array $data): string {
            $this->rendered = ['template' => $template, 'data' => $data];
            return '<form></form>';
        });
        $config = $this->createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trashDir);

        return new SelectionTrashController(
            $dialog,
            $settings,
            new FileTrashLauncher($this->taskHandler, new TaskRegistry(), $resultHandler),
            $this->taskHandler,
            new TaskRegistry(),
            $this->createStub(CsrfService::class),
            $renderer,
            $resultHandler,
            $this->createStub(LoggerInterface::class),
            TrashLocationsFactory::forConfig($config),
            new TitleModalArt($browser, $this->createStub(MediaIdentityRepository::class), $resultHandler),
            $newSubtitles,
        );
    }
}
