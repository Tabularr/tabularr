<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Search;

use App\MediaTable\Fields\FilterValueParser;
use App\Web\Api\V1\Http\FieldError;
use App\Web\Api\V1\Search\LibraryKeys;
use App\Web\Api\V1\Search\SearchConditions;
use App\Web\Services\MediaServerGroupVisibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * A search body's conditions become the rules a filter preset stores, typed by their key and
 * in the field's base unit, and every condition the engine would drop or misread is refused
 * with a pointer to it.
 */
final class SearchConditionsTest extends TestCase
{
    public function testValuesAreStoredAsTheBuilderStoresThem(): void
    {
        $groups = $this->read([['allOf' => [
            ['field' => 'file.file_size', 'operator' => 'gt', 'values' => [4_000_000_000]],
            ['field' => 'file.created_at', 'operator' => 'gte', 'values' => ['2026-10-31T12:00:00Z']],
            ['field' => 'audio.default', 'operator' => 'eq', 'values' => [true], 'track' => 1],
            ['field' => 'general.duration', 'operator' => 'lt', 'values' => [90.5]],
            ['field' => 'file.file_path', 'operator' => 'starts_with', 'values' => ['/caller/Movies']],
            ['field' => 'video.resolution', 'operator' => 'eq', 'values' => ['1080p', '4K']],
            ['field' => 'title.title_tags', 'operator' => 'is_tagged', 'values' => [], 'track' => null, 'compareTo' => null, 'percent' => null],
        ]]]);

        self::assertSame([[
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['4000000000']],
            ['source' => 'file', 'field' => 'created_at', 'operator' => 'gte', 'values' => ['1793448000']],
            ['source' => 'audio', 'field' => 'default', 'operator' => 'eq', 'values' => ['1'], 'track' => 1],
            ['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['90.5']],
            ['source' => 'file', 'field' => 'file_path', 'operator' => 'starts_with', 'values' => ['/server/Movies']],
            ['source' => 'video', 'field' => 'resolution', 'operator' => 'eq', 'values' => ['1080p', '4K']],
            ['source' => 'title', 'field' => 'title_tags', 'operator' => 'is_tagged', 'values' => []],
        ]], $groups);
    }

    /** A condition on No Track is stored as the builder stores it, and a Yes or No key takes `neq`. */
    public function testNoTrackAndNotYesAreStoredAsTheBuilderStoresThem(): void
    {
        $groups = $this->read([['allOf' => [
            ['field' => 'text.language_normalized', 'operator' => 'eq', 'values' => ['EN'], 'track' => 'none'],
            ['field' => 'text.forced', 'operator' => 'neq', 'values' => [true], 'track' => 'none'],
        ]]]);

        self::assertSame([[
            ['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN'], 'track' => 'none'],
            ['source' => 'text', 'field' => 'forced', 'operator' => 'neq', 'values' => ['1'], 'track' => 'none'],
        ]], $groups);
    }

    public function testAComparisonStoresItsOtherKeyAndPercent(): void
    {
        $groups = $this->read([['allOf' => [
            ['field' => 'file.file_size', 'operator' => 'percent_difference_gt', 'compareTo' => 'general.file_size', 'percent' => 12.5],
            ['field' => 'file.file_size', 'operator' => 'gte', 'compareTo' => 'general.stream_size', 'values' => []],
        ]]]);

        self::assertSame([[
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'percent_difference_gt', 'values' => [], 'percent' => '12.5', 'compare_to' => ['source' => 'general', 'field' => 'file_size']],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gte', 'values' => [], 'compare_to' => ['source' => 'general', 'field' => 'stream_size']],
        ]], $groups);
    }

    /**
     * @return iterable<string, array{mixed, string, string}>
     */
    public static function refusedConditions(): iterable
    {
        yield 'an unknown key' => [['field' => 'file.nope', 'operator' => 'eq', 'values' => ['x']], '/anyOf/0/allOf/0/field', 'unknown_key'];
        yield 'a retired key' => [['field' => 'title.actors', 'operator' => 'eq', 'values' => ['x']], '/anyOf/0/allOf/0/field', 'unknown_key'];
        yield 'a service with no connection' => [['field' => 'plex_title.title', 'operator' => 'eq', 'values' => ['x']], '/anyOf/0/allOf/0/field', 'unavailable'];
        yield 'an operator the key does not take' => [['field' => 'file.file_size', 'operator' => 'contains', 'values' => [1]], '/anyOf/0/allOf/0/operator', 'unsupported_operator'];
        yield 'a member a condition does not take' => [['field' => 'file.filename', 'operator' => 'eq', 'values' => ['a'], 'connector' => 'or'], '/anyOf/0/allOf/0/connector', 'unknown_field'];
        yield 'a unit the API does not parse' => [['field' => 'file.file_size', 'operator' => 'gt', 'values' => ['4GB']], '/anyOf/0/allOf/0/values/0', 'invalid'];
        yield 'two values for a range' => [['field' => 'file.file_size', 'operator' => 'gt', 'values' => [1, 2]], '/anyOf/0/allOf/0/values', 'invalid'];
        yield 'a value for is_null' => [['field' => 'file.filename', 'operator' => 'is_null', 'values' => ['a']], '/anyOf/0/allOf/0/values', 'invalid'];
        yield 'no value for eq' => [['field' => 'file.filename', 'operator' => 'eq'], '/anyOf/0/allOf/0/values', 'invalid'];
        yield 'an instant past its month' => [['field' => 'file.created_at', 'operator' => 'gte', 'values' => ['2026-02-31T12:00:00Z']], '/anyOf/0/allOf/0/values/0', 'invalid'];
        yield 'an instant past its day' => [['field' => 'file.created_at', 'operator' => 'gte', 'values' => ['2026-10-31T24:30:00Z']], '/anyOf/0/allOf/0/values/0', 'invalid'];
        yield 'a day past its month' => [['field' => 'file.created_at', 'operator' => 'gte', 'values' => ['2026-02-31']], '/anyOf/0/allOf/0/values/0', 'invalid'];
        yield 'a choice the key lacks' => [['field' => 'video.resolution', 'operator' => 'eq', 'values' => ['1081p']], '/anyOf/0/allOf/0/values/0', 'invalid'];
        yield 'a track on a key without tracks' => [['field' => 'file.filename', 'operator' => 'eq', 'values' => ['a'], 'track' => 1], '/anyOf/0/allOf/0/track', 'invalid'];
        yield 'a track past the last position' => [['field' => 'audio.format', 'operator' => 'eq', 'values' => ['AAC'], 'track' => 100], '/anyOf/0/allOf/0/track', 'invalid'];
        yield 'a comparison of unlike keys' => [['field' => 'file.file_size', 'operator' => 'eq', 'compareTo' => 'general.duration'], '/anyOf/0/allOf/0/compareTo', 'invalid'];
        yield 'a comparison with values' => [['field' => 'file.file_size', 'operator' => 'eq', 'compareTo' => 'general.file_size', 'values' => [1]], '/anyOf/0/allOf/0/values', 'invalid'];
        yield 'a percent operator without percent' => [['field' => 'file.file_size', 'operator' => 'percent_above_gte', 'compareTo' => 'general.file_size'], '/anyOf/0/allOf/0/percent', 'invalid'];
        yield 'a percent without a comparison' => [['field' => 'file.file_size', 'operator' => 'gt', 'values' => [1], 'percent' => 5], '/anyOf/0/allOf/0/percent', 'invalid'];
    }

    #[DataProvider('refusedConditions')]
    public function testAConditionTheEngineWouldMisreadIsRefused(mixed $condition, string $field, string $code): void
    {
        $errors = [];
        $this->conditions(StubConnectionRegistry::empty())->read([['allOf' => [$condition]]], '/anyOf', static fn(string $path): string => $path, false, $errors);

        self::assertSame([$field, $code], [$errors[0]->field ?? null, $errors[0]->code ?? null]);
    }

    public function testTheTreeHasBoundsAndEveryBadConditionIsNamed(): void
    {
        $errors = [];
        $conditions = $this->conditions(StubConnectionRegistry::allScanProviders());
        $conditions->read([], '/anyOf', static fn(string $path): string => $path, false, $errors);
        $conditions->read(array_fill(0, 65, ['allOf' => [['field' => 'file.filename', 'operator' => 'is_null']]]), '/anyOf', static fn(string $path): string => $path, false, $errors);
        $conditions->read([['allOf' => []], ['any' => []], ['allOf' => [[], ['field' => 'file.nope', 'operator' => 'eq', 'values' => ['x']]]]], '/anyOf', static fn(string $path): string => $path, false, $errors);

        self::assertSame(
            ['/anyOf', '/anyOf', '/anyOf/0/allOf', '/anyOf/1/any', '/anyOf/1/allOf', '/anyOf/2/allOf/0', '/anyOf/2/allOf/1/field'],
            array_map(static fn(FieldError $error): string => $error->field, $errors),
        );
    }

    public function testAStoredPresetReadsInTheShapeABodySends(): void
    {
        $anyOf = SearchConditions::present([
            [
                ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['4GB']],
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies', '7']],
                ['source' => 'audio', 'field' => 'default', 'operator' => 'eq', 'values' => ['1'], 'track' => 'last'],
            ],
            [
                ['source' => 'file', 'field' => 'created_at', 'operator' => 'lt', 'values' => ['2026-10-31 12:00:00']],
                ['source' => 'file', 'field' => 'file_path', 'operator' => 'starts_with', 'values' => ['/server/Movies']],
                ['source' => 'file', 'field' => 'file_size', 'operator' => 'percent_above_gte', 'values' => [], 'percent' => '10', 'compare_to' => ['source' => 'general', 'field' => 'file_size']],
            ],
        ], static fn(string $path): string => str_replace('/server', '/caller', $path), $this->libraries());

        self::assertSame([
            ['allOf' => [
                ['field' => 'file.file_size', 'operator' => 'gt', 'values' => [4_000_000_000], 'track' => null, 'compareTo' => null, 'percent' => null],
                ['field' => 'file.library_id', 'operator' => 'eq', 'values' => ['movies', 'shows'], 'track' => null, 'compareTo' => null, 'percent' => null],
                ['field' => 'audio.default', 'operator' => 'eq', 'values' => [true], 'track' => 'last', 'compareTo' => null, 'percent' => null],
            ]],
            ['allOf' => [
                ['field' => 'file.created_at', 'operator' => 'lt', 'values' => ['2026-10-31T12:00:00Z'], 'track' => null, 'compareTo' => null, 'percent' => null],
                ['field' => 'file.file_path', 'operator' => 'starts_with', 'values' => ['/caller/Movies'], 'track' => null, 'compareTo' => null, 'percent' => null],
                ['field' => 'file.file_size', 'operator' => 'percent_above_gte', 'values' => [], 'track' => null, 'compareTo' => 'general.file_size', 'percent' => 10],
            ]],
        ], $anyOf);

        $errors = [];
        $groups = $this->conditions(StubConnectionRegistry::allScanProviders())->read($anyOf, '/anyOf', static fn(string $path): string => $path, false, $errors, $this->libraries());
        self::assertSame([], $errors, 'A preset read through v1 can be sent back as it is.');
        self::assertSame(['3', '7'], $groups[0][1]['values'], 'A library key is stored as the row id of its library.');

        $this->conditions(StubConnectionRegistry::allScanProviders())->read([['allOf' => [['field' => 'file.library_id', 'operator' => 'eq', 'values' => [3]]]]], '/anyOf', static fn(string $path): string => $path, false, $errors, $this->libraries());
        self::assertSame(['/anyOf/0/allOf/0/values/0'], array_map(static fn(FieldError $error): string => $error->field, $errors), 'A row id names no library.');
    }

    /**
     * A Library Folder condition names a folder by its path in the caller's view, and the preset
     * keeps the folder's id, so a moved folder keeps its conditions.
     */
    public function testALibraryFolderTravelsByItsPathInTheCallersView(): void
    {
        $folders = LibraryKeys::of(
            [['id' => 3, 'config_key' => 'movies', 'name' => 'Movies']],
            [['id' => 3, 'paths' => [['id' => 44, 'path' => '/server/Movies'], ['id' => 45, 'path' => '/server/Movies 4K']]]],
        );
        $toCaller = static fn(string $path): string => str_replace('/server', '/caller', $path);
        $toServer = static fn(string $path): string => str_replace('/caller', '/server', $path);

        $anyOf = SearchConditions::present([[
            ['source' => 'file', 'field' => 'library_folder', 'operator' => 'eq', 'values' => ['45', '/server/movies/', '99']],
        ]], $toCaller, $folders);
        self::assertSame(
            ['field' => 'file.library_folder', 'operator' => 'eq', 'values' => ['/caller/Movies 4K', '/caller/Movies', '99'], 'track' => null, 'compareTo' => null, 'percent' => null],
            $anyOf[0]['allOf'][0],
            'A stored id or path reads as the folder\'s path, and a folder no library has anymore reads as it was stored.',
        );

        $errors = [];
        $groups = $this->conditions(StubConnectionRegistry::allScanProviders())->read([['allOf' => [
            ['field' => 'file.library_folder', 'operator' => 'eq', 'values' => ['/caller/Movies 4K', '/caller/MOVIES/']],
        ]]], '/anyOf', $toServer, false, $errors, $folders);
        self::assertSame([], $errors);
        self::assertSame(['45', '44'], $groups[0][0]['values'], 'A path is stored as the id of its folder, without regard to case or a slash at its end.');

        $this->conditions(StubConnectionRegistry::allScanProviders())->read([['allOf' => [
            ['field' => 'file.library_folder', 'operator' => 'eq', 'values' => ['/caller/Movies/Alien']],
            ['field' => 'file.library_folder', 'operator' => 'eq', 'values' => ['/caller/Movies', 'movies']],
        ]]], '/anyOf', $toServer, false, $errors, $folders);
        self::assertSame(
            ['/anyOf/0/allOf/0/values/0', '/anyOf/0/allOf/1/values/1'],
            array_map(static fn(FieldError $error): string => $error->field, $errors),
            'A folder inside a library folder, and a library key, name no library folder.',
        );
    }

    /** A day reads and is sent as its date, so a preset run through the API is the media page's. */
    public function testADayStaysADay(): void
    {
        $rule = ['source' => 'file', 'field' => 'created_at', 'operator' => 'eq', 'values' => ['2026-10-31[Asia/Tokyo]', 'Oct 30 2026 UTC', '2026-10-31 12:00[Asia/Tokyo]']];
        $anyOf = SearchConditions::present([[$rule]], static fn(string $path): string => $path, LibraryKeys::of([]));
        self::assertSame(['2026-10-31', '2026-10-30 UTC', '2026-10-31T03:00:00Z'], $anyOf[0]['allOf'][0]['values']);

        self::assertSame(['2026-10-31', '2026-10-30 UTC', '1793415600'], $this->read($anyOf)[0][0]['values']);

        foreach (['today', '7 days ago', '2026-13-40', '2026-10-31 noon', 'Oct 31 2026', '2026-13', '2026-1', '0999', '20261'] as $value) {
            $errors = [];
            $this->conditions(StubConnectionRegistry::empty())->read([['allOf' => [['field' => 'file.created_at', 'operator' => 'eq', 'values' => [$value]]]]], '/anyOf', static fn(string $path): string => $path, false, $errors);
            self::assertSame('invalid', $errors[0]->code ?? null, $value);
        }
    }

    /** A month and a year read and are sent as they are written, and an instant is never one. */
    public function testAMonthAndAYearStayWhatTheyAre(): void
    {
        $rule = ['source' => 'file', 'field' => 'created_at', 'operator' => 'eq', 'values' => ['2026-10[Asia/Tokyo]', '2026-1', '2026[Asia/Tokyo]', '2026 UTC', '1793415600']];
        $anyOf = SearchConditions::present([[$rule]], static fn(string $path): string => $path, LibraryKeys::of([]));
        self::assertSame(['2026-10', '2026-01', '2026', '2026 UTC', '2026-10-31T03:00:00Z'], $anyOf[0]['allOf'][0]['values']);
        self::assertSame(['2026-10', '2026-01', '2026', '2026 UTC', '1793415600'], $this->read($anyOf)[0][0]['values']);

        $instant = $this->read([['allOf' => [['field' => 'file.created_at', 'operator' => 'gt', 'values' => ['1970-01-01T00:33:45Z']]]]])[0][0]['values'];
        self::assertSame(['@2025'], $instant);
        self::assertSame(['2025'], FilterValueParser::normalizeValuesForField(['@2025'], ['type' => 'unix_timestamp'], true));
        self::assertNull(FilterValueParser::span('@2025'));
    }

    /** A comparison with a service without a connection is refused, in a preset too. */
    public function testAComparisonWithAServiceWithNoConnectionIsRefused(): void
    {
        $errors = [];
        $this->conditions(StubConnectionRegistry::empty())->read([['allOf' => [['field' => 'plex_title.title', 'operator' => 'neq', 'compareTo' => 'title.title']]]], '/filterPreset', static fn(string $path): string => $path, true, $errors);
        self::assertSame('unavailable', $errors[0]->code ?? null);
    }

    /**
     * @return list<list<array<string, mixed>>>
     */
    private function read(mixed $anyOf): array
    {
        $errors = [];
        $groups = $this->conditions(StubConnectionRegistry::allScanProviders())->read($anyOf, '/anyOf', static fn(string $path): string => str_replace('/caller', '/server', $path), false, $errors);
        self::assertSame([], array_map(static fn(FieldError $error): array => $error->toArray(), $errors));

        return $groups;
    }

    private function conditions(StubConnectionRegistry $registry): SearchConditions
    {
        return new SearchConditions(new MediaServerGroupVisibility($registry->providers()));
    }

    private function libraries(): LibraryKeys
    {
        return LibraryKeys::of([['id' => 3, 'config_key' => 'movies', 'name' => 'Movies'], ['id' => 7, 'config_key' => 'shows', 'name' => 'Shows']]);
    }
}
