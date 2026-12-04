<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Auth\ApiToken;
use App\Config\Config;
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
 * `POST /titles/search`, `POST /files/search` and the filter presets answer a migrated
 * database through the real routes and the media table's own filter compiler, and every
 * answer, refusals included, matches its operation's schema in `api/openapi.yaml`.
 */
final class SearchEndpointsTest extends ControllerDatabaseTest
{
    private ?Router $router = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedTitle(2, 'Another', $this->libraryPath . '/Another', ['kind' => 'movie', 'release_year' => 1999]);
        $this->seedFile(4, 2, $this->libraryPath . '/Another/Another.mkv');
        $this->db->exec('UPDATE media_files SET library_id = 1');
        $this->db->exec('UPDATE media_files SET file_size = 5000000000 WHERE id = 4');
        $this->db->exec('UPDATE mediainfo_audio_tracks SET stream_kind_order = 0');
        $this->db->exec('UPDATE mediainfo_general_tracks SET file_size = 1024');
        $this->preset(1, 'Big files', [['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['4GB'], 'enabled' => true]]);
        $this->preset(2, 'Either', [
            ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['episode'], 'enabled' => true, 'connector' => 'or'],
            ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Small library'], 'enabled' => true],
            ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['nothing'], 'enabled' => false],
        ]);
        $this->preset(3, 'Plex only', [['source' => 'plex_title', 'field' => 'title', 'operator' => 'eq', 'values' => ['x'], 'enabled' => true]]);
    }

    public function testAFileSearchMatchesItsConditionsAndPagesWithItsOwnCursor(): void
    {
        $body = ['anyOf' => [['allOf' => [['field' => 'file.filename', 'operator' => 'ends_with', 'values' => ['.mkv']]]]]];
        self::assertSame(['Another.mkv', 'episode.mkv', 'unscanned.mkv'], $this->walk('/api/v1/files/search', $body, ['sort' => 'name']));
        self::assertSame(['unscanned.mkv', 'episode.mkv', 'Another.mkv'], $this->walk('/api/v1/files/search', $body, ['sort' => '-name']));
        self::assertSame([1, 3, 4], $this->walk('/api/v1/files/search', $body, ['sort' => 'id'], 'id'));

        $first = $this->search('/api/v1/files/search', $body, ['limit' => '1']);
        $cursor = $this->responseValue($first, 'page.nextCursor');
        self::assertIsString($cursor);
        $other = ['anyOf' => [['allOf' => [['field' => 'file.filename', 'operator' => 'contains', 'values' => ['e']]]]]];
        $mismatch = $this->search('/api/v1/files/search', $other, ['limit' => '1', 'cursor' => $cursor]);
        self::assertSame([400, 'cursor', 'invalid'], [$mismatch->getStatusCode(), ...$this->values($mismatch, 'errors.0.field', 'errors.0.code')]);
    }

    public function testFilesMatchOnTracksSatellitesAndComparisons(): void
    {
        self::assertSame([1], $this->ids('/api/v1/files/search', [['field' => 'audio.format', 'operator' => 'eq', 'values' => ['AAC'], 'track' => 1]]));
        self::assertSame([], $this->ids('/api/v1/files/search', [['field' => 'audio.format', 'operator' => 'eq', 'values' => ['AAC'], 'track' => 2]]));
        self::assertSame([1], $this->ids('/api/v1/files/search', [['field' => 'file.file_size', 'operator' => 'eq', 'compareTo' => 'general.file_size']]));
        self::assertSame([3, 4], $this->ids('/api/v1/files/search', [['field' => 'general.format', 'operator' => 'is_null']]));
        self::assertSame([4], $this->ids('/api/v1/files/search', [['field' => 'file.file_size', 'operator' => 'gt', 'values' => [4_000_000_000]]]));
        self::assertSame([1, 3, 4], $this->ids('/api/v1/files/search', [['field' => 'file.library_id', 'operator' => 'eq', 'values' => ['small']]]));
    }

    public function testATitleMatchesWhenOneOfItsLiveFilesDoes(): void
    {
        $either = ['anyOf' => [
            ['allOf' => [['field' => 'file.file_size', 'operator' => 'gt', 'values' => [4_000_000_000]]]],
            ['allOf' => [['field' => 'audio.format', 'operator' => 'eq', 'values' => ['AAC']]]],
        ]];
        $titles = $this->search('/api/v1/titles/search', $either, ['include' => 'tags,volumes', 'sort' => 'id']);
        self::assertSame(['Example & Friends', 'Another'], $this->column($titles, 'name'));
        self::assertSame(['Example & Friends', 'Another'], $this->walk('/api/v1/titles/search', $either, ['sort' => '-year'], 'name'));

        $ended = ['anyOf' => [['allOf' => [['field' => 'file.filename', 'operator' => 'eq', 'values' => ['old.mkv']]]]]];
        self::assertSame([], $this->column($this->search('/api/v1/titles/search', $ended), 'name'));
    }

    public function testAPresetRunsByIdWithTheBodyAndedIntoEachOfItsGroups(): void
    {
        self::assertSame([4], $this->column($this->search('/api/v1/files/search', ['filterPreset' => self::uid(1)]), 'id'));
        self::assertSame([1, 3, 4], $this->column($this->search('/api/v1/files/search', ['filterPreset' => self::uid(2)]), 'id'));

        $narrowed = ['filterPreset' => self::uid(2), 'anyOf' => [['allOf' => [['field' => 'file.filename', 'operator' => 'starts_with', 'values' => ['un']]]]]];
        self::assertSame([3], $this->column($this->search('/api/v1/files/search', $narrowed), 'id'));
        self::assertSame(['Example & Friends'], $this->column($this->search('/api/v1/titles/search', $narrowed), 'name'));
    }

    public function testASearchTheEngineWouldWidenIsRefused(): void
    {
        $unknown = $this->search('/api/v1/files/search', ['anyOf' => [['allOf' => [['field' => 'file.nope', 'operator' => 'eq', 'values' => ['x']]]]]]);
        self::assertSame([400, 'validation_failed', '/anyOf/0/allOf/0/field', 'unknown_key'], [$unknown->getStatusCode(), ...$this->values($unknown, 'code', 'errors.0.field', 'errors.0.code')]);

        $unavailable = $this->search('/api/v1/titles/search', ['anyOf' => [['allOf' => [['field' => 'plex_title.title', 'operator' => 'eq', 'values' => ['x']]]]]]);
        // A missing connection is the install's state, which a retry never fixes, so it is no 503.
        self::assertSame([400, 'validation_failed', '/anyOf/0/allOf/0/field', 'unavailable'], [$unavailable->getStatusCode(), ...$this->values($unavailable, 'code', 'errors.0.field', 'errors.0.code')]);
        $presetUnavailable = $this->search('/api/v1/files/search', ['filterPreset' => self::uid(3)]);
        self::assertSame([200, []], [$presetUnavailable->getStatusCode(), $this->column($presetUnavailable, 'id')], 'A preset of that one rule matches nothing.');
        $this->preset(5, 'Plex or big', [
            ['source' => 'plex_title', 'field' => 'title', 'operator' => 'neq', 'values' => ['x'], 'enabled' => true, 'connector' => 'or'],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['4GB'], 'enabled' => true],
        ]);
        self::assertSame([4], $this->column($this->search('/api/v1/files/search', ['filterPreset' => self::uid(5)]), 'id'), 'The other group applies.');
        self::assertSame(['Another'], $this->column($this->search('/api/v1/titles/search', ['filterPreset' => self::uid(5)]), 'name'));
        $this->preset(6, 'A day', [['source' => 'file', 'field' => 'file_mtime', 'operator' => 'eq', 'values' => ['2025-08-31 UTC'], 'enabled' => true]]);
        $this->db->exec('UPDATE media_files SET file_mtime = ' . gmmktime(15, 0, 0, 8, 31, 2025) . ' WHERE id = 4');
        self::assertSame([4], $this->column($this->search('/api/v1/files/search', ['filterPreset' => self::uid(6)]), 'id'), 'A day is a whole day.');
        $this->db->exec('DELETE FROM ui_presets WHERE id IN (5, 6)');

        // A value of the key's kind can still name nothing.
        $count = $this->search('/api/v1/files/search', ['anyOf' => [['allOf' => [['field' => 'title.tag_count', 'operator' => 'neq', 'values' => [-1]]]]]]);
        self::assertSame(['/anyOf/0/allOf/0/values', 'invalid'], $this->values($count, 'errors.0.field', 'errors.0.code'));
        $group = $this->search('/api/v1/files/search', ['anyOf' => [['allOf' => [
            ['field' => 'file.filename', 'operator' => 'is_not_null'],
            ['field' => 'file.file_extension', 'operator' => 'neq', 'values' => ['mkv', '@nope']],
        ]]]]);
        self::assertSame(['/anyOf/0/allOf/1/values', 'invalid'], $this->values($group, 'errors.0.field', 'errors.0.code'));
        self::assertStringContainsString('“@nope” is not an extension group', (string) $group->getBody());

        $missing = $this->search('/api/v1/files/search', ['filterPreset' => self::uid(9)]);
        self::assertSame(['/filterPreset', 'not_found'], $this->values($missing, 'errors.0.field', 'errors.0.code'));
        self::assertSame(['/anyOf', 'required'], $this->values($this->search('/api/v1/files/search', []), 'errors.0.field', 'errors.0.code'));
        self::assertSame(['/where', 'unknown_field'], $this->values($this->search('/api/v1/files/search', ['where' => []]), 'errors.0.field', 'errors.0.code'));
        self::assertSame('validation_failed', $this->responseValue($this->search('/api/v1/files/search', ['anyOf' => []], ['state' => 'all']), 'code'));

        $wide = ['filterPreset' => self::uid(2), 'anyOf' => array_fill(0, 33, ['allOf' => [['field' => 'file.filename', 'operator' => 'is_not_null']]])];
        self::assertSame(['/anyOf', 'too_many_groups'], $this->values($this->search('/api/v1/files/search', $wide), 'errors.0.field', 'errors.0.code'));

        $form = $this->router()->dispatch(new Request('POST', '/api/v1/files/search', [], ['Content-Type' => 'application/x-www-form-urlencoded'], ['filterPreset' => '1']));
        self::assertNotNull($form);
        self::assertSame([400, 'bad_request'], [$form->getStatusCode(), $this->responseValue($form, 'code')]);
    }

    /** A preset that reads a service with no connection, or holds a rule that cannot be read, says so on each page. */
    public function testASearchSaysWhichPartsOfItsPresetMatchNothing(): void
    {
        $big = ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['4GB'], 'enabled' => true];
        $named = ['source' => 'file', 'field' => 'filename', 'operator' => 'ends_with', 'values' => ['.mkv'], 'enabled' => true];
        $plex = ['source' => 'plex_title', 'field' => 'title', 'operator' => 'neq', 'values' => ['x'], 'enabled' => true];
        $broken = ['source' => 'file', 'field' => 'file_size', 'operator' => 'lt', 'values' => ['huge'], 'enabled' => true];
        $or = ['connector' => 'or'];
        $huge = 'The preset\'s condition File · File Size < “huge” matches no file, because “huge” is not a size.';
        $notConnected = static fn(string $service): string => $service . ' is not connected, so the preset\'s conditions on it match no file.';
        $body = static function (Response $response): array {
            $decoded = json_decode($response->getBody(), true, 16, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        };
        $warnings = static fn(Response $response): mixed => $body($response)['warnings'] ?? null;

        $this->preset(5, 'All', [$plex + $or, ['source' => 'themoviedb_title'] + $plex + $or, $broken + $or, $big + $or, $plex]);
        foreach (['/api/v1/files/search', '/api/v1/titles/search'] as $path) {
            $answer = $this->search($path, ['filterPreset' => self::uid(5)]);
            self::assertSame([$notConnected('Plex'), $notConnected('TMDB'), $huge], $warnings($answer), $path);
            self::assertCount(1, $this->column($answer, 'id'), $path . ' answers the group that can be read');
        }

        // The broken rule takes its AND group with it, whatever the body adds.
        $this->preset(6, 'Broken', [$named, $broken]);
        self::assertSame([[], [$huge]], [$this->column($this->search('/api/v1/files/search', ['filterPreset' => self::uid(6)]), 'id'), $warnings($this->search('/api/v1/files/search', ['filterPreset' => self::uid(6)]))]);
        $both = ['filterPreset' => self::uid(6), 'anyOf' => [['allOf' => [['field' => 'file.filename', 'operator' => 'is_not_null']]]]];
        self::assertSame([], $this->column($this->search('/api/v1/files/search', $both), 'id'));

        // A rule nobody can name, and one of an unknown field and operator, say why.
        $this->preset(7, 'Unknown', ['garbage', ['source' => 'file', 'field' => 'nope', 'operator' => 'eq', 'values' => ['x']] + $or, ['operator' => 'nope'] + $named]);
        self::assertSame([
            'The preset\'s condition matches no file, because it is not a list of fields.',
            'The preset\'s condition “file.nope” = “x” matches no file, because this version has no field “file.nope”.',
            'The preset\'s condition File · Filename “nope” “.mkv” matches no file, because the field does not take the operator “nope”.',
        ], $warnings($this->search('/api/v1/files/search', ['filterPreset' => self::uid(7)])));

        // A rule with no value says so, beside the groups that apply, and one that is none widens nothing.
        $valueless = ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => [], 'enabled' => true];
        $noValue = 'The preset\'s condition File · File Size > matches no file, because it has no value.';
        $this->preset(10, 'No value', [$valueless]);
        $this->preset(11, 'No value among others', [$valueless + $or, $big]);
        $this->preset(12, 'Not a rule', ['garbage', $named]);
        foreach (['/api/v1/files/search', '/api/v1/titles/search'] as $path) {
            foreach ([10 => [[], [$noValue]], 12 => [[], ['The preset\'s condition matches no file, because it is not a list of fields.']]] as $preset => [$ids, $said]) {
                $answer = $this->search($path, ['filterPreset' => self::uid($preset)]);
                self::assertSame([200, $ids, $said], [$answer->getStatusCode(), $this->column($answer, 'id'), $warnings($answer)], $path);
            }
            $answer = $this->search($path, ['filterPreset' => self::uid(11)]);
            self::assertSame([1, [$noValue]], [count($this->column($answer, 'id')), $warnings($answer)], $path);
            $answer = $this->search($path, ['filterPreset' => self::uid(10), 'anyOf' => [['allOf' => [['field' => 'file.filename', 'operator' => 'is_not_null']]]]]);
            self::assertSame([[], [$noValue]], [$this->column($answer, 'id'), $warnings($answer)], $path);
        }

        // Each page warns, with a cursor of its own search.
        $this->preset(8, 'Paged', [$named + $or, $broken]);
        $first = $this->search('/api/v1/files/search', ['filterPreset' => self::uid(8)], ['limit' => '1']);
        $cursor = $this->responseValue($first, 'page.nextCursor');
        self::assertIsString($cursor);
        $second = $this->search('/api/v1/files/search', ['filterPreset' => self::uid(8)], ['limit' => '1', 'cursor' => $cursor]);
        self::assertSame([200, [$huge], [$huge]], [$second->getStatusCode(), $warnings($first), $warnings($second)]);

        // A search with nothing to say carries no key, and a disabled rule is nothing to say.
        $this->preset(9, 'Fine', [$big, ['enabled' => false] + $broken]);
        foreach ([['filterPreset' => self::uid(9)], ['anyOf' => [['allOf' => [['field' => 'file.filename', 'operator' => 'is_not_null']]]]]] as $search) {
            self::assertArrayNotHasKey('warnings', $body($this->search('/api/v1/files/search', $search)));
        }
    }

    public function testFilterPresetsReadInTheShapeASearchSends(): void
    {
        $list = $this->get('/api/v1/filter-presets', ['includeTotal' => 'true', 'limit' => '2']);
        self::assertSame([['Big files', 'Either'], 3], [$this->column($list, 'name'), $this->responseValue($list, 'page.total')]);
        $cursor = $this->responseValue($list, 'page.nextCursor');
        self::assertIsString($cursor);
        self::assertSame(['Plex only'], $this->column($this->get('/api/v1/filter-presets', ['cursor' => $cursor]), 'name'));

        $either = $this->get('/api/v1/filter-presets/' . self::uid(2));
        self::assertSame([
            ['allOf' => [['field' => 'file.filename', 'operator' => 'contains', 'values' => ['episode'], 'track' => null, 'compareTo' => null, 'percent' => null]]],
            ['allOf' => [['field' => 'file.library_id', 'operator' => 'eq', 'values' => ['small'], 'track' => null, 'compareTo' => null, 'percent' => null]]],
        ], $this->responseValue($either, 'data.anyOf'));
        self::assertSame([4_000_000_000], $this->responseValue($this->get('/api/v1/filter-presets/' . self::uid(1)), 'data.anyOf.0.allOf.0.values'));

        $resent = $this->search('/api/v1/files/search', ['anyOf' => $this->responseValue($either, 'data.anyOf')]);
        self::assertSame($this->column($this->search('/api/v1/files/search', ['filterPreset' => self::uid(2)]), 'id'), $this->column($resent, 'id'));
        self::assertSame(404, $this->get('/api/v1/filter-presets/' . self::uid(9))->getStatusCode());
    }

    /** The default preset is the one Settings, Media Table names as the filter the page opens with. */
    public function testTheDefaultFilterPresetIsTheOneSettingsNames(): void
    {
        $defaults = function (): array {
            $list = $this->get('/api/v1/filter-presets');

            return [$this->column($list, 'default'), $this->responseValue($this->get('/api/v1/filter-presets/' . self::uid(2)), 'data.default')];
        };
        $config = $this->service(Config::class);
        $named = [];
        foreach (['2', 'last_used', '__none__', '9', '', ' 2'] as $value) {
            $config->setDatabaseSettings(['ui.default_filter_preset' => $value]);
            $named[$value] = $defaults();
        }

        self::assertSame([
            '2'         => [[false, true, false], true],
            'last_used' => [[false, false, false], false],
            '__none__'  => [[false, false, false], false],
            '9'         => [[false, false, false], false],
            ''          => [[false, false, false], false],
            ' 2'        => [[false, true, false], true],
        ], $named);
    }

    /** Hidden is about the Media Table's menu, so a script still reads and runs the preset. */
    public function testAHiddenFilterPresetIsListedAndRuns(): void
    {
        $shown = $this->column($this->search('/api/v1/files/search', ['filterPreset' => self::uid(2)]), 'id');
        self::assertFalse($this->responseValue($this->get('/api/v1/filter-presets/' . self::uid(2)), 'data.hidden'));
        $this->db->exec('UPDATE ui_presets SET is_hidden = 1 WHERE id = 2');

        self::assertSame(['Big files', 'Either', 'Plex only'], $this->column($this->get('/api/v1/filter-presets'), 'name'));
        self::assertTrue($this->responseValue($this->get('/api/v1/filter-presets/' . self::uid(2)), 'data.hidden'));
        self::assertSame($shown, $this->column($this->search('/api/v1/files/search', ['filterPreset' => self::uid(2)]), 'id'));
    }

    public function testATokenWritesAndReadsPathsInItsOwnDialect(): void
    {
        $token = new ApiToken(5, 'Script', 'tbr_script', ['library:read'], null, null, '', '', [['remote' => '/caller', 'local' => $this->libraryPath]]);
        $guard = self::createStub(ApiAuthGuard::class);
        $guard->method('authenticate')->willReturnCallback(static fn(Request $request, string $scope): ApiAuthResult => $token->hasScope($scope)
            ? ApiAuthResult::success($token)
            : ApiAuthResult::forbidden($token, 'lacks ' . $scope));
        $this->replaceService(ApiAuthGuard::class, $guard);
        $headers = ['Authorization' => 'Bearer tbr_script'];

        $body = ['anyOf' => [['allOf' => [['field' => 'file.file_path', 'operator' => 'starts_with', 'values' => ['/caller/Example/']]]]]];
        $found = $this->search('/api/v1/files/search', $body, [], $headers);
        self::assertSame([[1, 3], '/caller/Example/episode.mkv'], [$this->column($found, 'id'), $this->responseValue($found, 'data.0.path')]);

        $this->preset(4, 'By path', [['source' => 'title', 'field' => 'title_path', 'operator' => 'eq', 'values' => [$this->libraryPath . '/Another'], 'enabled' => true]]);
        self::assertSame(['/caller/Another'], $this->responseValue($this->get('/api/v1/filter-presets/' . self::uid(4), [], $headers), 'data.anyOf.0.allOf.0.values'));
        self::assertSame(['Another'], $this->column($this->search('/api/v1/titles/search', ['filterPreset' => self::uid(4)], [], $headers), 'name'));
    }

    /** The uid a seeded preset holds, the row number written as 32 hex digits. */
    private static function uid(int $id): string
    {
        return sprintf('%032x', $id);
    }

    /**
     * @param list<mixed> $rules
     */
    private function preset(int $id, string $name, array $rules): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO ui_presets (id, uid, kind, name, config_json) VALUES (%d, '%s', 'filter', '%s', '%s')",
            $id,
            self::uid($id),
            $name,
            str_replace("'", "''", (string) json_encode(['rules' => $rules, 'additional_files' => ''])),
        ));
    }

    /**
     * The ids of the files one group of conditions matches.
     *
     * @param list<array<string, mixed>> $allOf
     * @return list<mixed>
     */
    private function ids(string $path, array $allOf): array
    {
        $response = $this->search($path, ['anyOf' => [['allOf' => $allOf]]]);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return $this->column($response, 'id');
    }

    /**
     * Posts a search body through the real routes and validates the answer against the spec.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function search(string $path, array $body, array $query = [], array $headers = []): Response
    {
        $response = $this->router()->dispatch(new Request('POST', $path, $query, $headers + ['Content-Type' => 'application/json'], $body));
        self::assertNotNull($response, 'No route answers ' . $path);
        OpenApiResponseValidator::assertMatches($response, substr($path, strlen('/api/v1')), 'POST');

        return $response;
    }

    /**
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

    /**
     * Follows a search's cursor one row at a time and collects a field of each row.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $query
     * @return list<mixed>
     */
    private function walk(string $path, array $body, array $query, string $field = 'name'): array
    {
        $seen = [];
        $cursor = null;
        do {
            $response = $this->search($path, $body, $query + ['limit' => '1'] + ($cursor === null ? [] : ['cursor' => $cursor]));
            self::assertSame(200, $response->getStatusCode(), $response->getBody());
            $seen = [...$seen, ...$this->column($response, $field)];
            $cursor = $this->responseValue($response, 'page.nextCursor');
            self::assertTrue($cursor === null || is_string($cursor));
        } while ($cursor !== null && count($seen) < 10);

        return $seen;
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

    /** @return list<mixed> */
    private function values(Response $response, string ...$paths): array
    {
        return array_map(fn(string $path): mixed => $this->responseValue($response, $path), array_values($paths));
    }

    /** @return list<mixed> */
    private function column(Response $response, string $field): array
    {
        $rows = $this->responseValue($response, 'data');
        self::assertIsArray($rows, $response->getBody());

        return array_map(static fn(mixed $row): mixed => is_array($row) ? ($row[$field] ?? null) : null, array_values($rows));
    }
}
