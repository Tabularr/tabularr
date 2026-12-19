<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\TitleTags\Models\TitleTagUsage;
use App\Library\TitleTags\TitleTagRepository;
use App\Web\Controllers\PathNavController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\JumpLinks;
use App\Web\Repositories\PathNavRepository;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies tags, pins and the library scope of subfolder endpoints. */
#[AllowMockObjectsWithoutExpectations]
final class PathNavControllerTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use CreatesTemporaryDirectories;

    private AppSettingsRepository&Stub $settings;
    private CsrfService&Stub $csrf;
    private ViewRenderer&MockObject $viewRenderer;
    private LibraryRepository&Stub $libraryRepository;

    /** @var list<array<string, mixed>> */
    private array $storedFavorites = [];
    /** @var list<array<string, mixed>> */
    private array $storedRecent = [];
    private bool $persistFails = false;
    /** @var array<string, mixed> */
    private array $persisted = [];
    /** @var array<array-key, mixed>|null */
    private ?array $viewData = null;

    private string $libDir = '';
    private string $outsideDir = '';

    private SqliteConnection $db;
    private TitleTagRepository $titleTagRepository;

    /** @var list<string> */
    private array $storedTagPins = [];
    private ?bool $tagsAllLibraries = null;
    private ?bool $jumpKeepsFilterPreset = null;

    protected function setUp(): void
    {
        $this->settings = self::createStub(AppSettingsRepository::class);
        $this->settings->method('getAll')->willReturnCallback(fn(): Result => Result::successWithArray(array_filter(
            ['ui.tags_all_libraries' => $this->tagsAllLibraries, 'ui.jump_keeps_filter_preset' => $this->jumpKeepsFilterPreset],
            static fn(?bool $value): bool => $value !== null,
        )));
        $this->csrf = self::createStub(CsrfService::class);
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->libraryRepository = self::createStub(LibraryRepository::class);

        $this->settings->method('getByKey')->willReturnCallback(
            function (string $key): Result {
                return match ($key) {
                    PathNavRepository::FAVORITES_KEY    => Result::successWithArray(['value' => $this->storedFavorites]),
                    PathNavRepository::RECENT_PATHS_KEY => Result::successWithArray(['value' => $this->storedRecent]),
                    PathNavRepository::TAG_PINS_KEY => Result::successWithArray(['value' => $this->storedTagPins]),
                    'ui.tags_all_libraries' => $this->tagsAllLibraries === null
                        ? Result::successWithArray([])
                        : Result::successWithArray(['value' => $this->tagsAllLibraries ? '1' : '0']),
                    'ui.jump_keeps_filter_preset' => $this->jumpKeepsFilterPreset === null
                        ? Result::successWithArray([])
                        : Result::successWithArray(['value' => $this->jumpKeepsFilterPreset ? '1' : '0']),
                    default => Result::successWithArray([]),
                };
            },
        );
        $this->settings->method('upsertJson')->willReturnCallback(
            function (string $key, array $value): Result {
                $this->persisted[$key] = $value;
                return $this->persistFails ? Result::databaseFailure('boom') : Result::success();
            },
        );

        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data): string {
                $this->viewData = $data;
                return 'RENDERED:' . $template;
            },
        );

        $this->libDir = $this->createTemporaryDirectory('pathnav_lib') . '/pathnav_lib';
        $this->outsideDir = $this->createTemporaryDirectory('pathnav_out') . '/pathnav_out';
        mkdir($this->libDir);
        mkdir($this->libDir . '/sub');
        mkdir($this->outsideDir);

        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->titleTagRepository = new TitleTagRepository($mainDatabase, $logger, $factory);

    }

    protected function tearDown(): void
    {
        @rmdir($this->libDir . '/sub');
        $this->db->close();
    }

    /** Insert one canonical tag, optionally carrying one title. */
    private function seedTag(string $key, string $label, bool $archived = false, int $titles = 0): int
    {
        $statement = $this->db->prepare(
            'INSERT INTO tags (tag_key, label, label_normalized, description, is_archived, sort_order, created_at, updated_at)
             VALUES (:key, :label, :normalized, "", :archived, 0, "2026-01-01 00:00:00", "2026-01-01 00:00:00")',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':label', $label, SQLITE3_TEXT);
        $statement->bindValue(':normalized', strtolower($label), SQLITE3_TEXT);
        $statement->bindValue(':archived', $archived ? 1 : 0, SQLITE3_INTEGER);
        self::assertNotFalse($statement->execute());
        $tagId = (int) $this->db->lastInsertRowID();

        for ($i = 0; $i < $titles; $i++) {
            $link = $this->db->prepare(
                'INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
                 VALUES (:title, :tag, "person", "", "2026-01-01 00:00:00")',
            );
            self::assertNotFalse($link);
            $link->bindValue(':title', $tagId * 1000 + $i, SQLITE3_INTEGER);
            $link->bindValue(':tag', $tagId, SQLITE3_INTEGER);
            self::assertNotFalse($link->execute());
        }

        return $tagId;
    }

    /** @return list<TitleTagUsage> The catalog rows the tags panel was rendered with. */
    private function renderedTags(): array
    {
        $tags = $this->viewData['tags'] ?? null;
        self::assertIsArray($tags);

        $rows = [];
        foreach ($tags as $usage) {
            self::assertInstanceOf(TitleTagUsage::class, $usage);
            $rows[] = $usage;
        }

        return $rows;
    }

    /** @return list<string> The tag keys the tags panel was rendered with, in order. */
    private function renderedTagKeys(): array
    {
        return array_map(
            static fn(TitleTagUsage $usage): string => $usage->tag->tagKey,
            $this->renderedTags(),
        );
    }

    private function controller(?\App\Core\Files\UnreachableRootGuard $rootGuard = null): PathNavController
    {
        $repository = new PathNavRepository($this->settings, $this->webSettings($this->settings));
        return new PathNavController(
            $repository,
            $this->viewRenderer,
            $this->libraryRepository,
            $this->titleTagRepository,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    /**
     * A folder on a share that gives no answer says so at once and offers no chevron, and the
     * share is asked once, from a child.
     */
    public function testAFolderOnASilentShareSaysItsDriveIsNotAnswering(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray(['//nas/media']));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $controller = $this->controller(\Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk));

        $html = $controller->subfoldersPartial(new \App\Web\Http\Request('GET', '/partials/path-nav/subfolders', ['path' => '//nas/media/Shows']))->getBody();
        $checked = $controller->checkSubfolders(new \App\Web\Http\Request('GET', '/ui/path-nav/check-subfolders', ['paths' => ['//nas/media/Shows']]))->getBody();

        self::assertStringContainsString('The drive that holds this folder is not answering.', $html);
        self::assertSame(['ok' => true, 'data' => ['//nas/media/Shows' => false]], json_decode($checked, true));
        self::assertSame(['//nas/media'], $disk->asked);
    }

    /**
     * The check for a first subfolder asks the entries of a folder in small batches, in the order
     * the folder lists them, and stops at the first batch that holds a folder, so a library folder
     * of thousands of title folders on a share answers after its first few entries, while a folder
     * with no subfolder among thousands of files still answers that it has none.
     */
    public function testTheFirstSubfolderCheckStopsAtTheFirstBatchThatHoldsAFolder(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray(['//nas/media']));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $titles = array_map(static fn(int $i): string => 'Title ' . $i, range(1, 5000));
        $files = array_map(static fn(int $i): string => 'File ' . $i . '.mkv', range(1, 5000));
        $disk->answers[\App\Core\Process\WindowsLongPath::forPhp('//nas/media/Movies')] = $titles;
        $disk->answers[\App\Core\Process\WindowsLongPath::forPhp('//nas/media/Loose')] = $files;
        foreach ($titles as $title) {
            $disk->answers[\App\Core\Process\WindowsLongPath::forPhp('//nas/media/Movies/' . $title)] = true;
        }
        foreach ($files as $file) {
            $disk->answers[\App\Core\Process\WindowsLongPath::forPhp('//nas/media/Loose/' . $file)] = false;
        }
        $guard = new \App\Core\Files\UnreachableRootGuard(new \Tests\Support\Logging\SpyLogger(), new \Tests\Support\Clock\SettableMonotonicClock(), $disk, new \App\Core\Files\MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'));

        $movies = json_decode($this->controller($guard)->checkSubfolders(new \App\Web\Http\Request('GET', '/ui/path-nav/check-subfolders', ['paths' => ['//nas/media/Movies']]))->getBody(), true);
        $moviesAsked = count(array_filter($disk->questions, static fn(array $question): bool => $question[0] === \App\Core\Files\DiskOps::IS_DIR));
        $disk->questions = [];
        $loose = json_decode($this->controller($guard)->checkSubfolders(new \App\Web\Http\Request('GET', '/ui/path-nav/check-subfolders', ['paths' => ['//nas/media/Loose']]))->getBody(), true);
        $looseAsked = count(array_filter($disk->questions, static fn(array $question): bool => $question[0] === \App\Core\Files\DiskOps::IS_DIR));

        self::assertSame(['ok' => true, 'data' => ['//nas/media/Movies' => true]], $movies);
        self::assertLessThanOrEqual(\App\Web\Controllers\PathNavController::FIRST_BATCH, $moviesAsked);
        self::assertSame(['ok' => true, 'data' => ['//nas/media/Loose' => false]], $loose);
        self::assertSame(5000, $looseAsked);
    }

    /**
     * A share on another computer that no library names is never asked about, so a page that
     * names it cannot make the server open a connection to that computer.
     */
    public function testAShareOutsideEveryLibraryIsNeverAsked(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $controller = $this->controller(\Tests\Support\Files\ProbeGuardFactory::silentShare('//attacker/share', $disk));

        $partial = $controller->subfoldersPartial(new \App\Web\Http\Request('GET', '/partials/path-nav/subfolders', ['path' => '//attacker/share/x']));
        $checked = $controller->checkSubfolders(new \App\Web\Http\Request('GET', '/ui/path-nav/check-subfolders', ['paths' => ['//attacker/share/x']]))->getBody();

        self::assertSame(403, $partial->getStatusCode());
        self::assertSame(['ok' => true, 'data' => ['//attacker/share/x' => false]], json_decode($checked, true));
        self::assertSame([], $disk->asked);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body = []): Request
    {
        return new Request('POST', '/ui/path-nav', [], [], $body, []);
    }

    /** @param array<string, mixed> $query */
    private function get(array $query = []): Request
    {
        return new Request('GET', '/ui/path-nav', $query, [], [], []);
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testSubfoldersPartialListsFoldersInsideALibraryRoot(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $response = $this->controller()->subfoldersPartial($this->get(['path' => $this->libDir]));

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($this->viewData);
        self::assertSame(['sub'], $this->viewData['subfolders']);
    }

    public function testSubfoldersPartialDeniesADirectoryOutsideEveryLibraryRoot(): void
    {
        // The requested dir exists but is not within any configured library to 403,
        // and the view must never render (no directory listing leaks).
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $this->viewRenderer->expects(self::never())->method('render');

        $response = $this->controller()->subfoldersPartial($this->get(['path' => $this->outsideDir]));

        self::assertSame(403, $response->getStatusCode());
    }

    public function testSubfoldersPartialReturnsEmptyForANonDirectory(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $response = $this->controller()->subfoldersPartial($this->get(['path' => $this->libDir . '/does-not-exist']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('No subfolders found', $response->getBody());
    }

    // checkSubfolders batch

    public function testCheckSubfoldersRejectsANonArrayPathsParam(): void
    {
        $response = $this->controller()->checkSubfolders($this->get(['paths' => 'not-an-array']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('paths must be an array', $this->body($response)['error']);
    }

    public function testCheckSubfoldersReportsWhichPathsHaveChildren(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $response = $this->controller()->checkSubfolders($this->get(['paths' => [
            $this->libDir,                 // has /sub
            $this->outsideDir,             // empty
            $this->libDir . '/missing',    // not a dir
        ]]));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);
        self::assertTrue($data[$this->libDir]);
        self::assertFalse($data[$this->outsideDir]);
        self::assertFalse($data[$this->libDir . '/missing']);
    }
    /** The batch subfolder check refuses a non-list with the same envelope, without scanning. */
    public function testTheSubfolderCheckRefusesANonListWithAWellFormedEnvelope(): void
    {
        $response = $this->controller()->checkSubfolders($this->get(['paths' => 'not a list']));

        self::assertSame(400, $response->getStatusCode());
        $body = $this->body($response);
        self::assertFalse($body['ok'] ?? null);
        self::assertSame('paths must be an array', $body['error'] ?? null);
    }

    public function testTheTagsPanelOmitsArchivedTags(): void
    {
        $this->seedTag('anime', 'Anime');
        $this->seedTag('retired', 'Retired', archived: true);

        $this->controller()->tagsPartial($this->get());

        self::assertSame(['anime'], $this->renderedTagKeys());
    }

    public function testAnUnusedTagStaysInTheListWithAZeroCount(): void
    {
        $this->seedTag('kids', 'Kids');

        $this->controller()->tagsPartial($this->get());

        $tags = $this->renderedTags();
        self::assertCount(1, $tags);
        self::assertSame(0, $tags[0]->effectiveTitleCount);
    }

    public function testTheCountIsTitlesCarryingTheTag(): void
    {
        $this->seedTag('anime', 'Anime', titles: 3);

        $this->controller()->tagsPartial($this->get());

        self::assertSame(3, $this->renderedTags()[0]->effectiveTitleCount);
    }

    public function testPinnedTagsComeFirstInPinOrderThenTheRestByLabel(): void
    {
        $this->seedTag('alpha', 'Alpha');
        $this->seedTag('beta', 'Beta');
        $this->seedTag('gamma', 'Gamma');
        $this->storedTagPins = ['gamma', 'beta'];

        $this->controller()->tagsPartial($this->get());

        self::assertSame(['gamma', 'beta', 'alpha'], $this->renderedTagKeys());
        self::assertSame(['gamma', 'beta'], $this->viewData['pinnedKeys'] ?? null);
    }

    /**
     * A pin names a tag that has been deleted, merged away or archived. It is dropped
     * on the next open AND written back, so the stale key cannot outlive the tag.
     */
    public function testAPinOfAnArchivedOrMissingTagIsDroppedAndPersisted(): void
    {
        $this->seedTag('anime', 'Anime');
        $this->seedTag('retired', 'Retired', archived: true);
        $this->storedTagPins = ['retired', 'anime', 'deleted-long-ago'];

        $this->controller()->tagsPartial($this->get());

        self::assertSame(['anime'], $this->viewData['pinnedKeys'] ?? null);
        self::assertSame(['anime'], $this->persisted[PathNavRepository::TAG_PINS_KEY] ?? null);
    }

    public function testAPinSurvivesWhenNothingIsStale(): void
    {
        $this->seedTag('anime', 'Anime');
        $this->storedTagPins = ['anime'];

        $this->controller()->tagsPartial($this->get());

        self::assertArrayNotHasKey(PathNavRepository::TAG_PINS_KEY, $this->persisted);
    }

    /**
     * The query parameters of the href the panel's JumpLinks builds for one lens.
     *
     * @return array<int|string, mixed>
     */
    private function tagHrefParams(bool $allLibraries): array
    {
        $links = $this->viewData['jumpLinks'] ?? null;
        self::assertInstanceOf(JumpLinks::class, $links);
        $lens = ['temp_filters' => '[]'];
        $url = $allLibraries ? $links->toAllLibraries($lens) : $links->withinPlaces($lens);
        parse_str(substr($url, strlen('/media?')), $params);

        return $params;
    }

    /** The tags open in every library by default, and the jump keeps the tab's preset. */
    public function testTheTagsPanelDefaultsToAllLibrariesKeepingThePreset(): void
    {
        $this->seedTag('anime', 'Anime');

        $this->controller()->tagsPartial($this->get(['tab_filter_preset_id' => 'p1']));

        self::assertTrue($this->viewData['tagsAllLibraries'] ?? null);
        self::assertSame('p1', $this->tagHrefParams(true)['filter_preset_id'] ?? null);
    }

    /** A jump to every library with Keep Filter Preset off names No Preset in each href. */
    public function testATagJumpThatDropsThePresetNamesNoPreset(): void
    {
        $this->jumpKeepsFilterPreset = false;
        $this->seedTag('anime', 'Anime');

        $this->controller()->tagsPartial($this->get(['tab_filter_preset_id' => 'p1']));

        self::assertSame('__none__', $this->tagHrefParams(true)['filter_preset_id'] ?? null);
    }

    /** A tag inside the current places is a lens alone, so it keeps the preset whatever the Keep switch says. */
    public function testATagInsideTheCurrentPlacesKeepsThePreset(): void
    {
        $this->tagsAllLibraries = false;
        $this->jumpKeepsFilterPreset = false;
        $this->seedTag('anime', 'Anime');

        $this->controller()->tagsPartial($this->get(['tab_filter_preset_id' => 'p1']));

        self::assertSame('p1', $this->tagHrefParams(false)['filter_preset_id'] ?? null);
    }

    /**
     * With the setting off the tab's places and lenses have to reach the partial, because
     * every row's href carries them: a new tab must land where the left click would have.
     */
    public function testTheTabStateReachesTheTagsPanel(): void
    {
        $this->tagsAllLibraries = false;
        $this->seedTag('anime', 'Anime');

        $this->controller()->tagsPartial($this->get([
            'tab_path' => '/media/tv',
            'tab_library_ids' => '3',
            'tab_filter_preset_id' => 'p1',
            'tab_q' => 'dark',
        ]));

        self::assertFalse($this->viewData['tagsAllLibraries'] ?? null);
        self::assertSame(
            ['temp_filters' => '[]', 'path' => '/media/tv', 'library_ids' => '3', 'filter_preset_id' => 'p1', 'q' => 'dark'],
            $this->tagHrefParams(false),
        );
    }

    /**
     * The same state has to survive a pin, and a pin is a POST that carries it in the body
     * rather than the query. Read from the query alone, the rows come back with hrefs naming
     * no path, library or preset: the panel is right when it opens and wrong from the first
     * thumbtack on, and a Ctrl-click after one opens a new tab in the wrong scope.
     */
    public function testTheTabStateSurvivesAPinToggle(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->tagsAllLibraries = false;
        $this->seedTag('anime', 'Anime');

        $this->controller()->toggleTagPin($this->post([
            'tag_key' => 'anime',
            'tab_path' => '/media/tv',
            'tab_library_ids' => '3',
            'tab_filter_preset_id' => 'p1',
        ]));

        self::assertFalse($this->viewData['tagsAllLibraries'] ?? null);
        self::assertSame(
            ['temp_filters' => '[]', 'path' => '/media/tv', 'library_ids' => '3', 'filter_preset_id' => 'p1'],
            $this->tagHrefParams(false),
        );
    }

    // -- tag pins: toggling ----------------------------------------------------

    public function testToggleTagPinRequiresATagKey(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);

        $response = $this->controller()->toggleTagPin($this->post(['tag_key' => '  ']));

        self::assertSame(400, $response->getStatusCode());
        self::assertArrayNotHasKey(PathNavRepository::TAG_PINS_KEY, $this->persisted);
    }

    /**
     * A key is judged against the catalog before it is written, not after.
     * renderTagsPanel() drops a pin no live tag answers, so an unknown key used to be
     * written and then written away again: two writes for one click, and one round
     * trip with a key in `app_settings` that names no tag. A thumbtack in a panel
     * opened before a merge, or a hand-made request, is enough to send one.
     *
     * @param array{key: string, label: string, archived?: bool}|array{} $seed
     */
    #[DataProvider('tagKeysNoPanelOffers')]
    public function testToggleTagPinRefusesAKeyTheCatalogDoesNotOffer(array $seed, string $tagKey): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->seedTag('anime', 'Anime');
        if ($seed !== []) {
            $this->seedTag($seed['key'], $seed['label'], archived: $seed['archived'] ?? false);
        }

        $response = $this->controller()->toggleTagPin($this->post(['tag_key' => $tagKey]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('no longer available', $response->getBody());
        self::assertArrayNotHasKey(PathNavRepository::TAG_PINS_KEY, $this->persisted);
    }

    /** @return array<string, array{array{key: string, label: string, archived?: bool}|array{}, string}> */
    public static function tagKeysNoPanelOffers(): array
    {
        return [
            'a key of no tag at all' => [[], 'deleted-long-ago'],
            'a key the merge moved'  => [[], 'animation'],
            'an archived tag'        => [['key' => 'retired', 'label' => 'Retired', 'archived' => true], 'retired'],
        ];
    }

    public function testToggleTagPinAppendsAndThenRemoves(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->seedTag('anime', 'Anime');

        $this->controller()->toggleTagPin($this->post(['tag_key' => 'anime']));
        self::assertSame(['anime'], $this->persisted[PathNavRepository::TAG_PINS_KEY] ?? null);

        $this->storedTagPins = ['anime'];
        $this->controller()->toggleTagPin($this->post(['tag_key' => 'anime']));
        self::assertSame([], $this->persisted[PathNavRepository::TAG_PINS_KEY] ?? null);
    }

    /** Pin order is the order they were pinned, not the catalog's order. */
    public function testANewPinGoesToTheEndOfTheOrder(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->seedTag('alpha', 'Alpha');
        $this->seedTag('beta', 'Beta');
        $this->storedTagPins = ['beta'];

        $this->controller()->toggleTagPin($this->post(['tag_key' => 'alpha']));

        self::assertSame(['beta', 'alpha'], $this->persisted[PathNavRepository::TAG_PINS_KEY] ?? null);
    }

    /**
     * At the cap the pin is refused rather than absorbed: making room by dropping the
     * oldest pin would unpin a tag the user never touched.
     */
    public function testAPinPastTheCapIsRefusedAndNothingIsUnpinned(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $pins = [];
        for ($i = 0; $i < SettingsRegistry::PATH_NAV_TAG_PINS_MAX; $i++) {
            $key = 'tag' . $i;
            $this->seedTag($key, 'Tag ' . $i);
            $pins[] = $key;
        }
        $this->seedTag('one-too-many', 'One too many');
        $this->storedTagPins = $pins;

        $response = $this->controller()->toggleTagPin($this->post(['tag_key' => 'one-too-many']));

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey(PathNavRepository::TAG_PINS_KEY, $this->persisted);
        self::assertIsString($this->viewData['notice'] ?? null);
        self::assertStringContainsString('Pin limit reached', (string) $this->viewData['notice']);
    }

    /** An unpin at the cap still works. It is the only way back under it. */
    public function testAnUnpinAtTheCapStillWorks(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $pins = [];
        for ($i = 0; $i < SettingsRegistry::PATH_NAV_TAG_PINS_MAX; $i++) {
            $key = 'tag' . $i;
            $this->seedTag($key, 'Tag ' . $i);
            $pins[] = $key;
        }
        $this->storedTagPins = $pins;

        $this->controller()->toggleTagPin($this->post(['tag_key' => 'tag0']));

        $persisted = $this->persisted[PathNavRepository::TAG_PINS_KEY] ?? null;
        self::assertIsArray($persisted);
        self::assertCount(SettingsRegistry::PATH_NAV_TAG_PINS_MAX - 1, $persisted);
        self::assertNotContains('tag0', $persisted);
    }

}
