<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Auth\ApiToken;
use App\Core\Database\SharedStrings;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\V1\Controllers\ConnectionController;
use App\Web\Api\V1\Controllers\EventController;
use App\Web\Api\V1\Controllers\FileController;
use App\Web\Api\V1\Controllers\FilterPresetController;
use App\Web\Api\V1\Controllers\LibraryController;
use App\Web\Api\V1\Controllers\TagController;
use App\Web\Api\V1\Controllers\TitleController;
use App\Web\Api\V1\Controllers\VolumeController;
use App\Web\Api\V1\V1LibraryRoutes;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * The library reads of `/api/v1` answer a migrated database through the real routes, and
 * every answer, refusals included, matches its operation's schema in `api/openapi.yaml`.
 */
final class LibraryReadEndpointsTest extends ControllerDatabaseTest
{
    private ?Router $router = null;

    protected function setUp(): void
    {
        parent::setUp();
        $now = '2026-09-01 00:00:00';
        $this->insert('media_volumes', ['id' => 1, 'media_title_id' => 1, 'number' => 1, 'name' => 'Season 1', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entries', ['id' => 1, 'media_volume_id' => 1, 'media_title_id' => 1, 'number' => 1, 'name' => 'Pilot', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entries', ['id' => 2, 'media_volume_id' => 1, 'media_title_id' => 1, 'number' => 2, 'name' => 'Second', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entry_items', ['media_entry_id' => 1, 'media_item_id' => 10, 'media_title_id' => 1, 'position' => 1, 'created_at' => $now]);
        foreach ([1 => 'A ship finds a port.', 2 => 'They land.', 3 => 'It begins.'] as $id => $text) {
            $this->insert('shared_strings', ['id' => $id, 'kind' => SharedStrings::KIND_OVERVIEW, 'hash' => SharedStrings::hash($text), 'value' => $text]);
        }
        $this->insert('media_title_details', [
            'media_title_id' => 1, 'genres_json' => '["Drama","Mystery"]', 'rating_imdb' => 8.7, 'release_date' => '2026-02-18 00:00:00',
            'summary_id' => 1, 'tagline' => 'Land ahead.', 'original_title' => 'El faro', 'countries_json' => '["MX","ES"]', 'collection' => 'The Ports',
            'first_source' => 'themoviedb', 'metadata_choices_json' => '["first_source","language"]',
        ]);
        $this->db->exec('UPDATE media_volumes SET summary_id = 2');
        $this->db->exec('UPDATE media_entries SET summary_id = 3 WHERE id = 1');
        $this->seedTitle(2, 'Another', $this->libraryPath . '/Another', ['kind' => 'movie', 'release_year' => 1999, 'imdb_id' => 'tt0111161']);
        $this->seedFile(4, 2, $this->libraryPath . '/Another/Another.mkv');
        $this->db->exec('UPDATE media_files SET library_id = 1');
        $this->insert('media_file_releases', ['media_file_id' => 1, 'source' => 'WEB-DL', 'resolution' => 1080, 'release_group' => 'GRP', 'parsed_from' => 'episode.mkv', 'parser_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('tag_groups', ['id' => 1, 'name' => 'People', 'name_normalized' => 'people', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('tags', ['id' => 1, 'tag_key' => 'drama', 'label' => 'Drama', 'label_normalized' => 'drama', 'group_id' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('tags', ['id' => 2, 'tag_key' => 'old', 'label' => 'Old', 'label_normalized' => 'old', 'is_archived' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_title_tags', ['media_title_id' => 1, 'tag_id' => 1, 'source_kind' => 'person', 'source_key' => '', 'changed_at' => $now]);
        $this->insert('connections', ['id' => 1, 'config_key' => 'sonarr_main', 'name' => 'Sonarr Main', 'type' => 'sonarr', 'api_key' => 'secret-key', 'address' => '10.0.0.5']);
        $this->insert('connections', ['id' => 2, 'config_key' => 'plex_main', 'name' => 'Plex', 'type' => 'plex', 'enabled' => 0]);
        $this->db->exec("INSERT INTO runtime.events (id, created_at, last_at, level, kind, message, source_tag, pid, repeat_count, match_key)
            VALUES (1, '2026-10-01 10:00:00.000', '2026-10-01 10:00:00.000', 'info', 'app.started', 'Application started.', 'index', 1, 1, 'a'),
                   (2, '2026-10-01 11:00:00.000', '2026-10-01 11:30:00.500', 'warning', 'app.started', 'Application started again.', 'index', 1, 3, 'b'),
                   (3, '2026-10-01 12:00:00.000', '2026-10-01 12:00:00.000', 'error', 'app.started', 'Application failed.', 'index', 1, 1, 'c')");
    }

    public function testLibrariesListTheirFolders(): void
    {
        $response = $this->get('/api/v1/libraries', ['includeTotal' => 'true']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['small', 'Small library', 'library', $this->libraryPath, 1], $this->values($response, 'data.0.key', 'data.0.name', 'data.0.type', 'data.0.paths.0.path', 'page.total'));
        self::assertSame('Small library', $this->responseValue($this->get('/api/v1/libraries/small'), 'data.name'));
        self::assertSame(404, $this->get('/api/v1/libraries/1')->getStatusCode(), 'A row number names no library.');
        self::assertSame(404, $this->get('/api/v1/libraries/gone')->getStatusCode());
    }

    public function testTitlesPageByCursorInTheirSortOrder(): void
    {
        $first = $this->get('/api/v1/titles', ['limit' => '1', 'sort' => '-year']);
        self::assertSame('Example & Friends', $this->responseValue($first, 'data.0.name'));
        $cursor = $this->responseValue($first, 'page.nextCursor');
        self::assertIsString($cursor);

        $second = $this->get('/api/v1/titles', ['limit' => '1', 'sort' => '-year', 'cursor' => $cursor]);
        self::assertSame(['Another', null], $this->values($second, 'data.0.name', 'page.nextCursor'));

        $mismatch = $this->get('/api/v1/titles', ['sort' => 'name', 'cursor' => $cursor]);
        self::assertSame(400, $mismatch->getStatusCode());
    }

    public function testAnIdWrittenAnyOtherWayThanPlainDigitsNamesNothing(): void
    {
        self::assertSame(200, $this->get('/api/v1/titles/1')->getStatusCode());
        foreach (['01', '1.0', '1e0', '+1'] as $spelling) {
            $response = $this->router()->dispatch(new Request('GET', '/api/v1/titles/' . $spelling));
            self::assertNotNull($response);
            OpenApiResponseValidator::assertMatches($response, '/titles/{id}', 'GET');
            self::assertSame(404, $response->getStatusCode(), $spelling);
        }
    }

    public function testATitleCarriesItsDetailsTagsAndVolumes(): void
    {
        $title = $this->get('/api/v1/titles/1', ['include' => 'tags,volumes']);

        self::assertSame([
            'series', 'small', ['Drama', 'Mystery'], 8.7, '2026-02-18',
            [['key' => 'drama', 'name' => 'Drama', 'sources' => ['manual']]],
            'Season 1', 2,
        ], $this->values(
            $title,
            'data.kind',
            'data.libraryKey',
            'data.genres',
            'data.ratings.imdb',
            'data.releaseDate',
            'data.tags',
            'data.volumes.0.name',
            'data.volumes.0.entryCount',
        ));
        self::assertSame(
            ['El faro', 'A ship finds a port.', 'Land ahead.', ['MX', 'ES'], 'The Ports', 'themoviedb', ['first_source', 'language'], 'They land.'],
            $this->values($title, 'data.originalTitle', 'data.summary', 'data.tagline', 'data.countries', 'data.collection', 'data.firstSource', 'data.metadataChoices', 'data.volumes.0.summary'),
        );
        $bare = $this->get('/api/v1/titles/2');
        self::assertSame([null, null, [], null, []], $this->values($bare, 'data.originalTitle', 'data.summary', 'data.countries', 'data.firstSource', 'data.metadataChoices'));
        $this->get('/api/v1/titles/1/volumes');
        $this->get('/api/v1/titles/1/tags');
        self::assertSame(404, $this->get('/api/v1/titles/99/tags')->getStatusCode());
    }

    public function testTitlesFilterByEqualityAndRefuseAnUnknownParameter(): void
    {
        $movies = $this->get('/api/v1/titles', ['kind' => 'movie', 'libraryKey' => 'small', 'includeTotal' => 'true']);
        self::assertSame([['Another'], 1], [$this->column($movies, 'name'), $this->responseValue($movies, 'page.total')]);
        self::assertSame(['Another'], $this->column($this->get('/api/v1/titles', ['imdbId' => 'tt0111161']), 'name'));
        self::assertSame(['Example & Friends'], $this->column($this->get('/api/v1/titles', ['tagKey' => 'drama']), 'name'));
        self::assertSame(['libraryKey', 'unknown_value'], $this->values($this->get('/api/v1/titles', ['libraryKey' => 'gone']), 'errors.0.field', 'errors.0.code'));
        self::assertSame(['tagKey', 'unknown_value'], $this->values($this->get('/api/v1/titles', ['tagKey' => '1']), 'errors.0.field', 'errors.0.code'));

        $typo = $this->get('/api/v1/titles', ['knd' => 'movie']);
        self::assertSame(['validation_failed', 'knd', 'unknown_parameter'], $this->values($typo, 'code', 'errors.0.field', 'errors.0.code'));
    }

    /** An album that holds two releases can hold disc 1 twice, and the release tells the two apart. */
    public function testTwoDiscsOfOneNumberNameTheirReleases(): void
    {
        $now = '2026-09-01 00:00:00';
        $release = '5b11f4ce-a62d-471e-81fc-a69a8278c7da';
        $this->seedTitle(3, 'Two Releases', $this->libraryPath . '/Two Releases', ['kind' => 'album']);
        $this->insert('media_volumes', ['id' => 31, 'media_title_id' => 3, 'number' => 1, 'edition' => '', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_volumes', ['id' => 32, 'media_title_id' => 3, 'number' => 1, 'edition' => $release, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_volumes', ['id' => 33, 'media_title_id' => 3, 'number' => 2, 'edition' => '', 'created_at' => $now, 'updated_at' => $now]);

        $discs = $this->get('/api/v1/titles/3/volumes');
        self::assertSame([[31, 32, 33], [1, 1, 2], [null, $release, null]], [$this->column($discs, 'id'), $this->column($discs, 'number'), $this->column($discs, 'release')]);
        self::assertSame([null, $release], [
            $this->responseValue($this->get('/api/v1/volumes/31'), 'data.release'),
            $this->responseValue($this->get('/api/v1/volumes/32'), 'data.release'),
        ]);
        self::assertSame([null, $release, null], $this->values(
            $this->get('/api/v1/titles/3', ['include' => 'volumes']),
            'data.volumes.0.release',
            'data.volumes.1.release',
            'data.volumes.2.release',
        ));
        self::assertNull($this->responseValue($this->get('/api/v1/volumes/1'), 'data.release'), 'A season has no release.');
    }

    public function testVolumesAndEntriesAnswerByNumber(): void
    {
        self::assertSame('Season 1', $this->responseValue($this->get('/api/v1/volumes/1'), 'data.name'));
        self::assertSame(['Pilot', 'Second'], $this->column($this->get('/api/v1/volumes/1/entries'), 'name'));
        self::assertSame(2, $this->responseValue($this->get('/api/v1/entries/2'), 'data.number'));
        self::assertSame('It begins.', $this->responseValue($this->get('/api/v1/entries/1'), 'data.summary'));
        self::assertSame(404, $this->get('/api/v1/entries/9')->getStatusCode());
    }

    public function testFilesListLiveVersionsUnlessAskedForEnded(): void
    {
        $live = $this->get('/api/v1/files', ['sort' => 'name', 'include' => 'release']);
        self::assertSame(['Another.mkv', 'episode.mkv', 'unscanned.mkv'], $this->column($live, 'name'));
        self::assertSame([10, 1, 'entry', [1], 'WEB-DL', 1080, null], $this->values(
            $live,
            'data.1.itemId',
            'data.1.titleId',
            'data.1.role',
            'data.1.entryIds',
            'data.1.release.releaseSource',
            'data.1.release.resolution',
            'data.0.release',
        ));

        self::assertSame(['Another.mkv', 'episode.mkv', 'unscanned.mkv'], $this->column($this->get('/api/v1/files', ['sort' => 'name', 'libraryKey' => 'small']), 'name'));
        self::assertSame(['libraryKey', 'unknown_value'], $this->values($this->get('/api/v1/files', ['libraryKey' => '1']), 'errors.0.field', 'errors.0.code'));
        self::assertSame(['Another.mkv', 'episode.mkv', 'unscanned.mkv'], $this->column($this->get('/api/v1/files', ['sort' => 'name', 'extension' => '.MKV']), 'name'));
        self::assertSame([], $this->column($this->get('/api/v1/files', ['extension' => 'srt']), 'name'));
        self::assertSame(['unscanned.mkv', 'episode.mkv', 'Another.mkv'], $this->walk('/api/v1/files', ['sort' => '-name'], 'name'));
        self::assertSame(['Another.mkv', 'episode.mkv', 'unscanned.mkv'], $this->walk('/api/v1/files', ['sort' => 'name', 'libraryKey' => 'small'], 'name'));

        $ended = $this->get('/api/v1/files', ['state' => 'deleted']);
        self::assertSame([[2], '2026-09-01T00:00:00Z'], [$this->column($ended, 'id'), $this->responseValue($ended, 'data.0.deletedAt')]);
        self::assertSame(400, $this->get('/api/v1/files', ['state' => 'all', 'sort' => 'name'])->getStatusCode());

        self::assertSame([1, 2, 3], $this->column($this->get('/api/v1/titles/1/files', ['state' => 'all']), 'id'));
        self::assertSame([3, 2, 1], $this->column($this->get('/api/v1/titles/1/history'), 'id'));
    }

    public function testAFileAnswersItsVersionMediaInfoAndHistory(): void
    {
        self::assertSame([2, 10], $this->values($this->get('/api/v1/files/2'), 'data.id', 'data.itemId'));

        self::assertSame(['Matroska', 1920, 'AAC', 'Main & audio', 'UTF-8'], $this->values(
            $this->get('/api/v1/files/1/mediainfo'),
            'data.general.format',
            'data.video.0.width',
            'data.audio.0.format',
            'data.audio.0.title',
            'data.text.0.format',
        ));
        self::assertSame(404, $this->get('/api/v1/files/4/mediainfo')->getStatusCode());

        self::assertContains(1, $this->column($this->get('/api/v1/files/1/history'), 'id', 'data.versions'));
        self::assertSame(404, $this->get('/api/v1/files/99/history')->getStatusCode());
    }

    public function testLookupFindsTheLiveVersionAtAPath(): void
    {
        self::assertSame(1, $this->responseValue($this->get('/api/v1/files/lookup', ['path' => $this->libraryPath . '/Example/episode.mkv']), 'data.id'));
        self::assertSame(404, $this->get('/api/v1/files/lookup', ['path' => $this->libraryPath . '/Example/old.mkv'])->getStatusCode());
        self::assertSame(400, $this->get('/api/v1/files/lookup')->getStatusCode());
    }

    public function testATokenReadsAndSendsPathsInItsOwnDialect(): void
    {
        $token = new ApiToken(5, 'Script', 'tbr_script', ['library:read'], null, null, '', '', [['remote' => '/caller', 'local' => $this->libraryPath]]);
        $guard = self::createStub(ApiAuthGuard::class);
        $guard->method('authenticate')->willReturnCallback(static fn(Request $request, string $scope): ApiAuthResult => $token->hasScope($scope)
            ? ApiAuthResult::success($token)
            : ApiAuthResult::forbidden($token, 'lacks ' . $scope));
        $this->replaceService(ApiAuthGuard::class, $guard);
        $headers = ['Authorization' => 'Bearer tbr_script'];

        self::assertSame('/caller/Example', $this->responseValue($this->get('/api/v1/titles/1', [], $headers), 'data.path'));
        $found = $this->get('/api/v1/files/lookup', ['path' => '/caller/Example/episode.mkv'], $headers);
        self::assertSame([1, '/caller/Example/episode.mkv'], $this->values($found, 'data.id', 'data.path'));
        self::assertSame(403, $this->get('/api/v1/events', [], $headers)->getStatusCode());
    }

    public function testTagsListWithTheirGroupAndTitleCount(): void
    {
        $tags = $this->get('/api/v1/tags', ['archived' => 'false', 'includeTotal' => 'true']);
        self::assertSame([['drama'], 1, 'People', 1], [
            $this->column($tags, 'key'), ...$this->values($tags, 'data.0.titleCount', 'data.0.group', 'page.total'),
        ]);
        self::assertSame(['drama'], $this->column($this->get('/api/v1/tags', ['group' => 'people']), 'key'), 'A group is named by its name, ignoring case.');
        self::assertSame(['group', 'unknown_value'], $this->values($this->get('/api/v1/tags', ['group' => 'Nobody']), 'errors.0.field', 'errors.0.code'));
        self::assertTrue($this->responseValue($this->get('/api/v1/tags/old'), 'data.archived'));
        self::assertSame(404, $this->get('/api/v1/tags/2')->getStatusCode(), 'A row number names no tag.');
    }

    public function testEventsPageNewestFirstFromALevel(): void
    {
        $first = $this->get('/api/v1/events', ['level' => 'warning', 'limit' => '1']);
        self::assertSame([3], $this->column($first, 'id'));
        $cursor = $this->responseValue($first, 'page.nextCursor');
        self::assertIsString($cursor);
        $second = $this->get('/api/v1/events', ['level' => 'warning', 'limit' => '1', 'cursor' => $cursor]);
        self::assertSame([2, 3, '2026-10-01T11:30:00.500Z', 'application'], $this->values($second, 'data.0.id', 'data.0.repeatCount', 'data.0.lastAt', 'data.0.domain'));
    }

    public function testConnectionsNeverCarryAnAddressOrAKey(): void
    {
        $response = $this->get('/api/v1/connections', ['role' => 'media_manager']);
        self::assertSame([['sonarr_main'], ['media_manager']], [$this->column($response, 'key'), $this->column($response, 'role')]);
        self::assertStringNotContainsString('secret-key', $response->getBody());
        self::assertStringNotContainsString('10.0.0.5', $response->getBody());
        self::assertFalse($this->responseValue($this->get('/api/v1/connections/plex_main'), 'data.enabled'));
        self::assertSame(404, $this->get('/api/v1/connections/2')->getStatusCode(), 'A row number names no connection.');
    }

    /**
     * Dispatches a GET through the real v1 routes and validates the answer against the
     * operation its path names, where a numeric segment stands for `{id}`.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function get(string $path, array $query = [], array $headers = []): Response
    {
        $response = $this->router()->dispatch(new Request('GET', $path, $query, $headers));
        self::assertNotNull($response, 'No route answers ' . $path);
        $operation = OpenApiResponseValidator::operationPath($path, 'GET');
        OpenApiResponseValidator::assertMatches($response, $operation, 'GET');

        return $response;
    }

    private function router(): Router
    {
        if ($this->router === null) {
            $this->router = new Router();
            V1LibraryRoutes::register(
                $this->router,
                $this->service(LibraryController::class),
                $this->service(TitleController::class),
                $this->service(VolumeController::class),
                $this->service(FileController::class),
                $this->service(TagController::class),
                $this->service(EventController::class),
                $this->service(ConnectionController::class),
                $this->service(FilterPresetController::class),
            );
        }

        return $this->router;
    }

    /**
     * Follows the cursor one row at a time to the last page and collects a field of each row.
     *
     * @param array<string, string> $query
     * @return list<mixed>
     */
    private function walk(string $path, array $query, string $field): array
    {
        $seen = [];
        $cursor = null;
        do {
            $response = $this->get($path, $query + ['limit' => '1'] + ($cursor === null ? [] : ['cursor' => $cursor]));
            $seen = [...$seen, ...$this->column($response, $field)];
            $cursor = $this->responseValue($response, 'page.nextCursor');
            self::assertTrue($cursor === null || is_string($cursor));
        } while ($cursor !== null && count($seen) < 10);

        return $seen;
    }

    /** @return list<mixed> */
    private function values(Response $response, string ...$paths): array
    {
        return array_map(fn(string $path): mixed => $this->responseValue($response, $path), array_values($paths));
    }

    /** @return list<mixed> */
    private function column(Response $response, string $field, string $list = 'data'): array
    {
        $rows = $this->responseValue($response, $list);
        self::assertIsArray($rows);

        return array_map(static fn(mixed $row): mixed => is_array($row) ? ($row[$field] ?? null) : null, array_values($rows));
    }

    /**
     * A name that is not UTF-8 is answered with U+FFFD, the id names the file, and pages sorted
     * by such names hold each row once.
     */
    public function testANameThatIsNotUtf8IsAnsweredCleanedAndNeverFails(): void
    {
        foreach (["\xE8", "\xE9", "\u{FFFD}"] as $offset => $letter) {
            $this->seedTitle(20 + $offset, "Film $letter", $this->libraryPath . "/Film $letter", ['kind' => 'movie']);
            $this->seedFile(30 + $offset, 20 + $offset, $this->libraryPath . "/Film $letter/Film $letter.mkv");
        }
        $this->db->exec('UPDATE media_files SET library_id = 1');
        $shown = $this->libraryPath . "/Film \u{FFFD}/Film \u{FFFD}.mkv";

        self::assertSame([31, $shown, "Film \u{FFFD}.mkv"], $this->values($this->get('/api/v1/files/31'), 'data.id', 'data.path', 'data.name'));
        self::assertSame(31, $this->responseValue($this->get('/api/v1/files/lookup', ['path' => $this->libraryPath . "/Film \xE9/Film \xE9.mkv"]), 'data.id'));
        self::assertSame(32, $this->responseValue($this->get('/api/v1/files/lookup', ['path' => $shown]), 'data.id'), 'The cleaned path names the file that holds U+FFFD itself.');
        self::assertSame("Film \u{FFFD}", $this->responseValue($this->get('/api/v1/titles/21'), 'data.name'));
        $names = $this->walk('/api/v1/titles', ['limit' => '1', 'sort' => 'name'], 'id');
        self::assertSame($names, array_values(array_unique($names, SORT_REGULAR)));
        foreach ([20, 21, 22] as $id) {
            self::assertContains($id, $names);
        }
        self::assertCount(5, $names);
        $paths = $this->walk('/api/v1/files', ['limit' => '1', 'sort' => 'path'], 'id');
        foreach ([30, 31, 32] as $id) {
            self::assertContains($id, $paths);
        }
    }
}
