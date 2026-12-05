<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Tasks\Execution\TaskCatalogRepository;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\FieldPopulationRepository;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Repositories\FolderGrowthRepository;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\MediaDetailRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\StyleEvaluator;
use App\Web\Services\StyleEvaluatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The two tree-view fetches, and the distinct-values boundary.
 *
 * `fetchAllDescendants()` and `fetchDirectChildren()` each build a whole
 * {@see MediaQueryState} from scratch and hand it to the repository. Every field they set
 * is a query decision, and they differ from each other in exactly four of them. The path
 * shape, the depth flag, and both sort defaults. Nothing asserted any of it: the state
 * these two build never reached an assertion, so the pair could have been made identical
 * without a test noticing, which would silently turn folder expansion into a whole-subtree
 * scan capped at 2,000 rows.
 *
 * The `truncated` flag is the other half. It is what tells the client the tree it is
 * showing is incomplete, and it has to fire on BOTH of its conditions. A window that
 * filled the cap, and a total that exceeds it. Because the second is the only one that
 * fires when the repository's own limit clips the window first.
 */
final class MediaTableServiceFolderFetchTest extends TestCase
{
    /** The service's own descendants cap, and the number the client's "showing N of more" reads. */
    private const int CAP = 2_000;

    private const string DESCENDANTS = 'fetchAllDescendants';
    private const string DIRECT_CHILDREN = 'fetchDirectChildren';

    /** @var list<MediaQueryState> Every state the repository was handed, in order. */
    private array $statesSeen = [];

    protected function setUp(): void
    {
        $this->statesSeen = [];
    }


    // The query state each fetch builds


    /**
     * A descendants fetch matches by prefix, so its path MUST end in exactly one slash:
     * without it `/media/Movie` also matches `/media/Movies`, and with two the LIKE matches
     * nothing at all. `rtrim` then re-append is the normalization, and both halves matter.
     */
    #[DataProvider('folderPathsAndTheirPrefixes')]
    public function testTheDescendantsFetchNormalizesTheFolderToASingleTrailingSlash(string $given, string $expected): void
    {
        $this->succeeds($this->fetchFolder($this->service(), self::DESCENDANTS, $given));

        self::assertSame($expected, $this->lastState()->path);
    }

    /** @return array<string, array{string, string}> */
    public static function folderPathsAndTheirPrefixes(): array
    {
        return [
            'no trailing slash'     => ['/media/Movies', '/media/Movies/'],
            'one trailing slash'    => ['/media/Movies/', '/media/Movies/'],
            'many trailing slashes' => ['/media/Movies///', '/media/Movies/'],
        ];
    }

    /** The direct-children fetch passes the folder through untouched. Its match is by parent, not prefix. */
    public function testTheDirectChildrenFetchPassesTheFolderThroughUnchanged(): void
    {
        $this->succeeds($this->fetchFolder($this->service(), self::DIRECT_CHILDREN, '/media/Movies'));

        self::assertSame('/media/Movies', $this->lastState()->path);
    }

    /**
     * The one flag that separates the two fetches. Inverted, "expand this folder" returns
     * every file beneath it and the tree renders a subtree as one flat level.
     */
    public function testOnlyTheDirectChildrenFetchRestrictsTheQueryToOneLevel(): void
    {
        $service = $this->service();

        $this->succeeds($this->fetchFolder($service, self::DESCENDANTS, '/media/Movies'));
        self::assertFalse($this->lastState()->directChildrenOnly, 'descendants must not restrict depth');

        $this->succeeds($this->fetchFolder($service, self::DIRECT_CHILDREN, '/media/Movies'));
        self::assertTrue($this->lastState()->directChildrenOnly, 'direct children must restrict depth');
    }

    /**
     * The two fetches have DIFFERENT sort defaults, and each is deliberate: a descendants
     * list is read as a path tree, a direct-children list as a recently-added list. An
     * explicit sort always wins over both.
     */
    #[DataProvider('sortDefaults')]
    public function testAnEmptySortFallsBackToEachFetchesOwnDefault(string $method, string $expectedDefault): void
    {
        $service = $this->service();

        $this->succeeds($this->fetchFolder($service, $method, '/media/Movies'));
        self::assertSame($expectedDefault, $this->lastState()->sort, 'empty sort must fall back');

        $this->succeeds($this->fetchFolder($service, $method, '/media/Movies', sort: 'file.file_size'));
        self::assertSame('file.file_size', $this->lastState()->sort, 'an explicit sort must win');
    }

    /** @return array<string, array{string, string}> */
    public static function sortDefaults(): array
    {
        return [
            'descendants sort by path'             => [self::DESCENDANTS, 'file.file_path'],
            'direct children sort by newest first' => [self::DIRECT_CHILDREN, 'created_at'],
        ];
    }

    /**
     * The direction is allowlisted rather than passed through. It reaches SQL. And each
     * fetch falls back the way its own default sort wants to be read.
     */
    #[DataProvider('directionsAndFallbacks')]
    public function testAnUnrecognizedDirectionFallsBackPerFetch(string $method, string $given, string $expected): void
    {
        $this->succeeds($this->fetchFolder($this->service(), $method, '/media/Movies', dir: $given));

        self::assertSame($expected, $this->lastState()->dir);
    }

    /** @return array<string, array{string, string, string}> */
    public static function directionsAndFallbacks(): array
    {
        return [
            'descendants keep asc'              => [self::DESCENDANTS, 'asc', 'asc'],
            'descendants keep desc'             => [self::DESCENDANTS, 'desc', 'desc'],
            'descendants reject an unknown'     => [self::DESCENDANTS, 'sideways', 'asc'],
            'descendants reject the empty'      => [self::DESCENDANTS, '', 'asc'],
            'descendants reject a case variant' => [self::DESCENDANTS, 'DESC', 'asc'],
            'children keep asc'                 => [self::DIRECT_CHILDREN, 'asc', 'asc'],
            'children keep desc'                => [self::DIRECT_CHILDREN, 'desc', 'desc'],
            'children reject an unknown'        => [self::DIRECT_CHILDREN, 'sideways', 'desc'],
            'children reject the empty'         => [self::DIRECT_CHILDREN, '', 'desc'],
            'children reject a case variant'    => [self::DIRECT_CHILDREN, 'DESC', 'desc'],
        ];
    }

    /**
     * Both fetches are unpaged by construction: page 1, the cap as the window, virtual
     * mode. A page other than 1 would offset the window and drop the first rows of the
     * folder with nothing in the UI to page back with.
     */
    #[DataProvider('bothFolderFetches')]
    public function testEachFetchRunsOneUnpagedWindowAtTheCap(string $method): void
    {
        $this->succeeds($this->fetchFolder($this->service(), $method, '/media/Movies'));

        $state = $this->lastState();
        self::assertSame(1, $state->page);
        self::assertSame(self::CAP, $state->perPage);
        self::assertSame('virtual', $state->mode, 'virtual mode is what makes it unpaged');
        self::assertSame('flat', $state->view);
        self::assertSame('', $state->q, 'a folder fetch carries no search term');
        self::assertSame('all', $state->type);
    }

    /**
     * The presets are cleared rather than inherited: these run outside a request, so a
     * preset id left set would have the resolver apply another view's filters to the tree.
     */
    #[DataProvider('bothFolderFetches')]
    public function testEachFetchCarriesTheGivenFilterRulesAndNoPresetIds(string $method): void
    {
        $rules = [['field' => 'file.file_extension', 'op' => 'is', 'value' => 'mkv']];

        $this->succeeds($this->fetchFolder($this->service(), $method, '/media/Movies', filterRules: $rules));

        $state = $this->lastState();
        self::assertSame($rules, $state->filterRules);
        self::assertNull($state->filterPresetId);
        self::assertNull($state->columnPresetId);
        self::assertSame([], $state->activeStylePresetIds);
    }

    /** A null library filter means "every library", spelled as the empty list the state expects. */
    #[DataProvider('bothFolderFetches')]
    public function testANullLibraryFilterBecomesTheEmptyListAndAGivenOneIsPassedThrough(string $method): void
    {
        $service = $this->service();

        $this->succeeds($this->fetchFolder($service, $method, '/media/Movies'));
        self::assertSame([], $this->lastState()->activeLibraryIds);

        $this->succeeds($this->fetchFolder($service, $method, '/media/Movies', libraryIds: [4, 9]));
        self::assertSame([4, 9], $this->lastState()->activeLibraryIds);
    }

    /** @return array<string, array{string}> */
    public static function bothFolderFetches(): array
    {
        return [
            'descendants'     => [self::DESCENDANTS],
            'direct children' => [self::DIRECT_CHILDREN],
        ];
    }


    // truncated. Both conditions, and each on its own


    /**
     * `truncated` is `count(rows) >= CAP || total > CAP`, and the two disjuncts catch
     * different situations: the first fires when the window itself filled up, the second
     * when the repository clipped the window before the cap could. Each is asserted alone,
     * so neither can be dropped and neither can be turned into the other's comparison.
     */
    #[DataProvider('truncationShapes')]
    public function testTruncationFiresOnAFullWindowOrATotalPastTheCap(
        string $method,
        int    $rowCount,
        int    $totalRows,
        bool   $expected,
    ): void {
        $rows = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $rows[] = MediaTableRow::fromRow(['id' => $i + 1, 'filename' => 'f' . $i . '.mkv']);
        }

        $result = $this->fetchFolder(
            $this->service($this->rowsResult($rows, $totalRows)),
            $method,
            '/media/Movies',
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame($expected, $payload['truncated']);
    }

    /** @return array<string, array{string, int, int, bool}> */
    public static function truncationShapes(): array
    {
        $shapes = [];
        foreach ([self::DESCENDANTS => 'descendants', self::DIRECT_CHILDREN => 'children'] as $method => $label) {
            $shapes[$label . ': an ordinary folder is complete'] = [$method, 3, 3, false];
            $shapes[$label . ': one row under the cap is complete'] = [$method, 4, self::CAP - 1, false];
            $shapes[$label . ': a total exactly at the cap is complete'] = [$method, 4, self::CAP, false];
            $shapes[$label . ': a total one past the cap truncates'] = [$method, 4, self::CAP + 1, true];
            $shapes[$label . ': a window that filled the cap truncates'] = [$method, self::CAP, self::CAP, true];
        }

        return $shapes;
    }

    /**
     * Both fetches return the caller's own evaluator so a tree cell decorates the same way
     * a table cell does, and substitute an empty one rather than null when there is none.
     * the view calls it either way.
     */
    #[DataProvider('bothFolderFetches')]
    public function testTheCallersStyleEvaluatorIsHandedBackAndSubstitutedWhenAbsent(string $method): void
    {
        $evaluator = new StyleEvaluator(
            [],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        );

        $payload = $this->folderPayload($method, styleEvaluator: $evaluator);
        self::assertSame($evaluator, $payload['style_evaluator']);

        $payload = $this->folderPayload($method);
        self::assertInstanceOf(StyleEvaluator::class, $payload['style_evaluator']);
    }

    /** The column context the caller passed is echoed back untouched, for the renderer. */
    #[DataProvider('bothFolderFetches')]
    public function testEachFetchEchoesTheColumnContextItWasGiven(string $method): void
    {
        $keys = ['file.filename', 'file.file_size'];
        $configs = [['key' => 'file.filename', 'width' => 320]];

        $payload = $this->folderPayload($method, visibleColumnKeys: $keys, visibleColumnConfigs: $configs);

        self::assertSame($keys, $payload['visible_column_keys']);
        self::assertSame($configs, $payload['visible_column_configs']);
        self::assertSame(
            ['rows', 'visible_column_keys', 'visible_column_configs', 'style_evaluator', 'truncated'],
            array_keys($payload),
        );
    }

    /** A repository failure fails the fetch rather than rendering an empty folder. */
    #[DataProvider('bothFolderFetches')]
    public function testARepositoryFailureFailsTheFetch(string $method): void
    {
        $result = $this->fetchFolder(
            $this->service(Result::databaseFailure('folder query failed')),
            $method,
            '/media/Movies',
        );

        self::assertTrue($result->isFailure());
        self::assertSame(ReaderMessage::DATABASE_ERROR, $result->getMessage());
        self::assertSame('folder query failed', $result->getCause()?->getMessage());
    }


    // fetchSingleRow. The Mercure row-swap endpoint's own guard


    /**
     * The id arrives from the URL, and this is the only check on it before the repository
     * sees it. `< 1` rather than `< 0`: id 0 is not a row either.
     */
    #[DataProvider('nonPositiveRowIds')]
    public function testASingleRowFetchRefusesANonPositiveIdWithoutTouchingTheRepository(int $id): void
    {
        $repository = $this->createMock(MediaTableRepository::class);
        $repository->expects(self::never())->method('fetchRowByMediaFileId');

        $result = $this->service(null, $repository)
            ->fetchSingleRow($id, new Request('GET', '/ui/media/rows/' . $id));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('media_file_id must be > 0', $result->getMessage());
    }

    /** @return array<string, array{int}> */
    public static function nonPositiveRowIds(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'far negative' => [\PHP_INT_MIN]];
    }

    /**
     * A row that is gone stays a not-found failure, and a database failure does not, so the
     * grid's row route drops only a row that no longer exists.
     */
    public function testAMissingRowStaysANotFoundFailure(): void
    {
        $missing = $this->createStub(MediaTableRepository::class);
        $missing->method('fetchRowByMediaFileId')->willReturn(Result::fileNotFoundFailure('No media file with id=9.'));
        $locked = $this->createStub(MediaTableRepository::class);
        $locked->method('fetchRowByMediaFileId')->willReturn(Result::databaseFailure('database is locked'));

        $request = new Request('GET', '/ui/media/rows/9');
        self::assertTrue($this->service(null, $missing)->fetchSingleRow(9, $request)->isFileNotFoundFailure());
        $failed = $this->service(null, $locked)->fetchSingleRow(9, $request);
        self::assertTrue($failed->isFailure());
        self::assertFalse($failed->isFileNotFoundFailure());
    }

    public function testTheLowestValidRowIdReachesTheRepository(): void
    {
        $row = MediaTableRow::fromRow(['id' => 1, 'filename' => 'a.mkv']);
        $repository = $this->createMock(MediaTableRepository::class);
        $repository->expects(self::once())->method('fetchRowByMediaFileId')
            ->with(1, [])
            ->willReturn(Result::successWithObject($row, 'ok'));

        $result = $this->service(null, $repository)
            ->fetchSingleRow(1, new Request('GET', '/ui/media/rows/1'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame(
            ['row', 'visible_column_keys', 'visible_column_configs', 'column_metadata', 'style_evaluator'],
            array_keys($payload),
        );
    }


    // fetchDistinctFilterValues. The suggestion boundary


    /**
     * Source, field and term are trimmed before the allowlist is consulted. Without the
     * trim a field arriving with a stray space fails the allowlist and the suggestion box
     * silently returns nothing for a field that is perfectly valid.
     */
    public function testTheSourceFieldAndTermAreTrimmedBeforeTheAllowlistIsConsulted(): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->expects(self::once())->method('fetchDistinctFilterValues')
            ->with('file', 'file_extension', 100, 'mkv')
            ->willReturn(Result::successWithArray(['values' => []], 'ok'));

        $result = $this->service(null, null, null, $repository)
            ->fetchDistinctFilterValues('  file  ', "\tfile_extension\n", 100, '  mkv ');

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * The limit is clamped into 1..500 in both directions. Zero or negative would ask SQL
     * for an empty or unbounded set depending on the driver, and an unbounded upper end is
     * a whole-column DISTINCT on a 137k-row table.
     */
    #[DataProvider('limitsAndTheirClamps')]
    public function testTheLimitIsClampedIntoOneThroughFiveHundred(int $given, int $expected): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->expects(self::once())->method('fetchDistinctFilterValues')
            ->with('file', 'file_extension', $expected, '')
            ->willReturn(Result::successWithArray(['values' => []], 'ok'));

        $result = $this->service(null, null, null, $repository)->fetchDistinctFilterValues('file', 'file_extension', $given);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return array<string, array{int, int}> */
    public static function limitsAndTheirClamps(): array
    {
        return [
            'zero clamps up to one'            => [0, 1],
            'negative clamps up to one'        => [-25, 1],
            'one is kept'                      => [1, 1],
            'an ordinary limit is kept'        => [100, 100],
            'the ceiling is kept'              => [500, 500],
            'past the ceiling clamps down'     => [501, 500],
            'far past the ceiling clamps down' => [\PHP_INT_MAX, 500],
        ];
    }

    /**
     * An unknown source and an unknown field are both refused, and neither reaches the
     * repository. This is the allowlist that keeps a caller-supplied name out of SQL.
     */
    #[DataProvider('rejectedFilterFields')]
    public function testAFieldOutsideTheAllowlistIsRefusedWithoutTouchingTheRepository(string $source, string $field): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->expects(self::never())->method('fetchDistinctFilterValues');

        $result = $this->service(null, null, null, $repository)->fetchDistinctFilterValues($source, $field);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Not an allowed filter field: ' . $source . '.' . $field, $result->getMessage());
    }

    /** @return array<string, array{string, string}> */
    public static function rejectedFilterFields(): array
    {
        return [
            'an unknown source'           => ['nonsense', 'file_extension'],
            'an unknown field'            => ['file', 'nonsense'],
            'a field from another source' => ['file', 'title_path'],
            'the empty pair'              => ['', ''],
        ];
    }

    /**
     * Lookup fields are refused by name even though they ARE allowlisted, because a
     * DISTINCT over them returns raw numeric ids and JSON id-array strings. The refusal
     * names the pair, and the message differs from the allowlist refusal. The two say
     * different things to whoever reads the log.
     */
    public function testALookupFieldIsRefusedSeparatelyFromTheAllowlist(): void
    {
        [$source, $field] = self::firstLookupFilterField();

        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->expects(self::never())->method('fetchDistinctFilterValues');

        $result = $this->service(null, null, null, $repository)->fetchDistinctFilterValues($source, $field);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(
            'Lookup field values come from the lookup pool, not distinct-values: ' . $source . '.' . $field,
            $result->getMessage(),
        );
    }

    /**
     * The friendly-label translation is a two-part decision: the field has to be a
     * mediainfo format AND the user has to have asked for friendly labels. With the
     * setting off, the plain repository path runs. One query, no 500-row pre-fetch.
     */
    public function testFormatSuggestionsAreOnlyTranslatedWhenTheSettingIsOn(): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->expects(self::once())->method('fetchDistinctFilterValues')
            // The untranslated path passes the caller's own limit and term straight through;
            // the translated one pre-fetches 500 unfiltered.
            ->with('video', 'format', 100, 'h26')
            ->willReturn(Result::successWithArray(['values' => []], 'ok'));

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(false);

        $result = $this->service(null, null, $config, $repository)->fetchDistinctFilterValues('video', 'format', 100, 'h26');

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testFormatSuggestionsArePreFetchedUnfilteredWhenTheSettingIsOn(): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->expects(self::once())->method('fetchDistinctFilterValues')
            ->with('video', 'format', 500, '')
            ->willReturn(Result::successWithArray(['values' => []], 'ok'));

        // The key is asserted here rather than with `with()`, which only chains off an
        // expectation. A friendly-label read of any OTHER key would leave translation off.
        $keysRead = [];
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(
            static function (string $key) use (&$keysRead): bool {
                $keysRead[] = $key;

                return $key === 'ui.mediainfo_friendly_labels';
            },
        );

        $result = $this->service(null, null, $config, $repository)->fetchDistinctFilterValues('video', 'format', 100, 'h26');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['ui.mediainfo_friendly_labels'], $keysRead);
    }

    /**
     * A format whose label comes of its layer is offered under each label its tracks show, so the
     * box finds "MP3" as the table reads it, and keeps "MPEG Audio" for a track with no layer.
     */
    public function testFormatSuggestionsNameEachLayerTheTracksShow(): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->method('fetchDistinctFilterValues')
            ->willReturn(Result::successWithArray(['values' => ['AAC', 'MPEG Audio', 'MLP FBA']], 'ok'));
        $repository->expects(self::exactly(2))->method('fetchDistinctTrackProfiles')
            ->with('audio', 'MPEG Audio')
            ->willReturn(Result::successWithArray([' Layer 3 ', 'Layer 2', null, 'Layer 9'], 'ok'));
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $service = $this->service(null, null, $config, $repository);

        $all = $service->fetchDistinctFilterValues('audio', 'format', 100, '');
        $typed = $service->fetchDistinctFilterValues('audio', 'format', 100, 'mp3');

        self::assertSame(['AAC', 'MP2', 'MP3', 'MPEG Audio', 'TrueHD'], $all->getValue()['values'] ?? null);
        self::assertSame(['MP3'], $typed->getValue()['values'] ?? null);
    }

    /**
     * Typed text that no name of a layered format holds reads no profile, because the read takes
     * 81 ms over 302,754 MPEG Audio tracks and the box asks on each key typed.
     */
    public function testTypedTextNoLayerNameHoldsReadsNoProfile(): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->method('fetchDistinctFilterValues')
            ->willReturn(Result::successWithArray(['values' => ['AAC', 'MPEG Audio', 'MLP FBA']], 'ok'));
        $repository->expects(self::once())->method('fetchDistinctTrackProfiles')
            ->with('audio', 'MPEG Audio')
            ->willReturn(Result::successWithArray(['Layer 3', null], 'ok'));
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $service = $this->service(null, null, $config, $repository);

        self::assertSame(['AAC'], $service->fetchDistinctFilterValues('audio', 'format', 100, 'aa')->getValue()['values'] ?? null);
        self::assertSame(['TrueHD'], $service->fetchDistinctFilterValues('audio', 'format', 100, 'true')->getValue()['values'] ?? null);
        self::assertSame(['MPEG Audio'], $service->fetchDistinctFilterValues('audio', 'format', 100, 'peg')->getValue()['values'] ?? null);
    }

    /** A non-format field is never translated, whatever the setting says. */
    public function testANonFormatFieldIsNeverTranslatedEvenWithTheSettingOn(): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->expects(self::once())->method('fetchDistinctFilterValues')
            ->with('file', 'file_extension', 100, 'mk')
            ->willReturn(Result::successWithArray(['values' => []], 'ok'));

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);

        $result = $this->service(null, null, $config, $repository)->fetchDistinctFilterValues('file', 'file_extension', 100, 'mk');

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }


    // Harness


    /**
     * A folder fetch driven for the query state it builds rather than for its payload.
     * The Result is still consumed. A fetch that failed would leave the state assertions
     * below reading whatever the previous call left behind.
     *
     * @param Result<mixed> $result
     */
    private function succeeds(Result $result): void
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * The two folder fetches share a signature; naming them through one dispatch keeps the
     * providers above able to drive both without a dynamic call.
     *
     * @param  list<string>                    $visibleColumnKeys
     * @param  list<array<string, mixed>>      $visibleColumnConfigs
     * @param  array<int, array<string, mixed>> $filterRules
     * @param  int[]|null                      $libraryIds
     * @return Result<mixed>
     */
    private function fetchFolder(
        MediaTableService $service,
        string              $method,
        string              $folderPath,
        ?array              $libraryIds = null,
        array               $visibleColumnKeys = [],
        array               $visibleColumnConfigs = [],
        array               $filterRules = [],
        string              $sort = '',
        string              $dir = 'asc',
        ?StyleEvaluator     $styleEvaluator = null,
    ): Result {
        if ($method === self::DESCENDANTS) {
            return $service->fetchAllDescendants(
                $folderPath,
                $libraryIds,
                $visibleColumnKeys,
                $visibleColumnConfigs,
                $filterRules,
                $sort,
                $dir,
                $styleEvaluator,
            );
        }

        self::assertSame(self::DIRECT_CHILDREN, $method, 'unknown folder fetch');

        return $service->fetchDirectChildren(
            $folderPath,
            $libraryIds,
            $visibleColumnKeys,
            $visibleColumnConfigs,
            $filterRules,
            $sort,
            $dir,
            $styleEvaluator,
        );
    }

    /**
     * @param  list<string>               $visibleColumnKeys
     * @param  list<array<string, mixed>> $visibleColumnConfigs
     * @return array<mixed>
     */
    private function folderPayload(
        string          $method,
        array           $visibleColumnKeys = [],
        array           $visibleColumnConfigs = [],
        ?StyleEvaluator $styleEvaluator = null,
    ): array {
        $result = $this->fetchFolder(
            $this->service(),
            $method,
            '/media/Movies',
            visibleColumnKeys: $visibleColumnKeys,
            visibleColumnConfigs: $visibleColumnConfigs,
            styleEvaluator: $styleEvaluator,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * The first allowlisted pair the metadata itself calls a lookup field, so this test
     * cannot go stale against a renamed column.
     *
     * @return array{string, string}
     */
    private static function firstLookupFilterField(): array
    {
        foreach (MediaTableMetadata::allowedFilterFields() as $source => $fields) {
            foreach ($fields as $field) {
                if (MediaTableMetadata::isLookupFilterField((string) $source, (string) $field)) {
                    return [(string) $source, (string) $field];
                }
            }
        }

        self::fail('No lookup filter field exists in the catalog — the refusal below cannot be exercised.');
    }

    private function lastState(): MediaQueryState
    {
        self::assertNotSame([], $this->statesSeen, 'the repository was never asked for rows');

        return $this->statesSeen[count($this->statesSeen) - 1];
    }

    /**
     * @param  list<MediaTableRow> $rows
     * @return Result<mixed>
     */
    private function rowsResult(array $rows, int $totalRows): Result
    {
        return Result::successWithArray(['rows' => $rows, 'total_rows' => $totalRows], 'ok');
    }

    /** @param Result<mixed>|null $fetchRows */
    private function service(
        ?Result               $fetchRows = null,
        ?MediaTableRepository $repository = null,
        ?Config               $config = null,
        ?DistinctFilterValueRepository $distinctFilterValueRepository = null,
    ): MediaTableService {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        if ($repository === null) {
            $repository = self::createStub(MediaTableRepository::class);
            $repository->method('fetchRows')
                ->willReturnCallback(function (MediaQueryState $state) use ($fetchRows): Result {
                    $this->statesSeen[] = clone $state;

                    return $fetchRows ?? $this->rowsResult([], 0);
                });
        }

        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listLibraries')->willReturn(Result::successWithArray([], 'ok'));

        $contextResolver = self::createStub(MediaTableContextResolver::class);
        $contextResolver->method('resolveTableContext')->willReturn(Result::successWithArray([], 'ok'));
        $contextResolver->method('buildFilterLookupData')->willReturn([]);

        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaManagerLookupColumns')->willReturnArgument(0);
        $enricher->method('resolveFileColumnLookups')->willReturnArgument(0);
        $enricher->method('resolveMultiTrackColumns')->willReturnArgument(0);
        $enricher->method('resolvePlexNotSentColumns')->willReturnArgument(0);
        $enricher->method('resolveEpisodeOrderColumn')->willReturnArgument(0);
        $enricher->method('resolveStyleMatchSets')->willReturnArgument(0);

        $servarr = self::createStub(MediaManagerLookupRepository::class);
        $servarr->method('loadTagMapsByType')->willReturn(Result::successWithArray([], 'ok'));
        $servarr->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([], 'ok'));

        $visibility = new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers());
        $filterResolver = self::createStub(MediaFilterRuleResolver::class);
        $filterResolver->method('resolveFilterRulesWithErrorsFromContext')
            ->willReturn(['rules' => [], 'errors' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => []]);

        return new MediaTableService(
            $logger,
            $resultHandler,
            $repository,
            self::createStub(MediaDetailRepository::class),
            self::createStub(FileHistoryRepository::class),
            self::createStub(FolderGrowthRepository::class),
            $distinctFilterValueRepository ?? self::createStub(DistinctFilterValueRepository::class),
            $libraryRepository,
            self::createStub(TaskCatalogRepository::class),
            $servarr,
            self::createStub(TitlePathResolver::class),
            $filterResolver,
            $enricher,
            $contextResolver,
            new FilterVocabularyProvider($libraryRepository, $contextResolver, $resultHandler, $visibility, self::createConfiguredStub(LibraryRegistry::class, ['hasMusicLibraries' => true])),
            self::createStub(FieldPopulationRepository::class),
            self::createStub(GeneralSearchRepository::class),
            new StyleEvaluatorFactory($visibility, self::createStub(ExtensionGroupService::class), self::createStub(\App\Library\Libraries\LibraryRepository::class)),
            $config ?? self::createStub(Config::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            \Tests\Support\Web\TitleArtworkUrlsFactory::withoutProviders(self::createStub(\App\Core\Database\MainDatabase::class), self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            \Tests\Support\Web\TitleProviderCreditsFactory::withoutProviders(self::createStub(\App\Core\Database\MainDatabase::class)),
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
            \Tests\Support\MetadataProvider\FixedNfoIds::none(),
            self::createStub(\App\Web\Services\FolderValues::class),
            self::createStub(\App\Web\Services\TitleCards::class),
            new \App\MetadataProvider\MetadataProviderGoneMatches(new \App\MetadataProvider\MetadataProviderTitlesRegistry([]), self::createStub(\App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository::class), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
            new \App\MetadataProvider\MetadataProviderDeclines(new \App\MetadataProvider\MetadataProviderTitlesRegistry([]), self::createStub(\App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository::class), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
        );
    }
}
