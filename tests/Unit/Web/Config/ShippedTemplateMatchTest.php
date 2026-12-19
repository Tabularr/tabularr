<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\StyleWhenQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs shipped templates against the real schema and asserts the files and tracks they match.
 *
 * | file | release | video | audio | Plex |
 * |---|---|---|---|---|
 * | 1 | Remux-2160p, a French title | 4K 10-bit HEVC | TrueHD EN, AC-3 FR | a collection and a label |
 * | 2 | Bluray-1080p Remux, a Cantonese title | 1080p AVC with a 4K PNG cover | DTS-HD MA ZH, AC-3 EN | empty lists |
 * | 3 | WEBDL-1080p, a Norwegian title | 1080p AVC with a 4K JPEG cover | E-AC-3 NB | no Plex row |
 * | 4 | Bluray-1080p Remux, an English series | 1080p 8-bit AVC with a 4K PNG cover | AC-3 EN | no Plex row |
 * | 5 | WEBDL-2160p, an English series | 4K 8-bit HEVC | E-AC-3 EN | no Plex row |
 *
 * A count of tracks is 0 when MediaInfo reports none, as it is for the subtitles of every file but
 * 1 and for the audio of 5.
 */
final class ShippedTemplateMatchTest extends TestCase
{
    private const string TEMPLATES_DIR = __DIR__ . '/../../../../web/assets/templates/';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        foreach ([1 => 'French', 2 => 'Cantonese', 3 => 'Norwegian', 4 => 'English', 5 => 'English'] as $id => $language) {
            $kind = $id > 3 ? 'series' : 'movie';
            $this->exec("INSERT INTO media_titles (id, title_path, kind, title, created_at, updated_at) VALUES ({$id}, '/t{$id}', '{$kind}', 'T{$id}', '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO media_title_details (media_title_id, original_language) VALUES ({$id}, '{$language}')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$id}, 'media', '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$id}, '/t{$id}/{$id}.mkv', '{$id}.mkv', 'mkv', 10, 0, '2026-01-01')");
        }
        foreach ([1 => ['remux', 'Remux-2160p'], 2 => ['bluray', 'Bluray-1080p Remux'], 3 => ['webdl', 'WEBDL-1080p'], 4 => ['bluray', 'Bluray-1080p Remux'], 5 => ['webdl', 'WEBDL-2160p']] as $id => [$source, $quality]) {
            $this->exec("INSERT INTO media_file_releases (media_file_id, source, quality_name, parsed_from, parser_version, created_at, updated_at) VALUES ({$id}, '{$source}', '{$quality}', 'filename', 1, '2026-01-01', '2026-01-01')");
        }
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, stream_kind_order, format, width, height, bit_depth) VALUES
            (1, 0, 0, 'HEVC', 3840, 2160, 10), (2, 0, 0, 'AVC', 1920, 1080, 8), (2, 3, 1, 'PNG', 3840, 2160, NULL), (3, 0, 0, 'AVC', 1920, 1080, 8), (3, 2, 1, 'V_MJPEG', 3840, 2160, 8),
            (4, 0, 0, 'AVC', 1920, 1080, 8), (4, 2, 1, 'PNG', 3840, 2160, NULL), (5, 0, 0, 'HEVC', 3840, 2160, 8)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, compression_mode, language, language_normalized) VALUES
            (1, 1, 0, 'MLP FBA', 'Lossless', 'en', 'EN'), (1, 2, 1, 'AC-3', 'Lossy', 'fr', 'FR'),
            (2, 1, 0, 'DTS', 'Lossless', 'yue', 'ZH'), (2, 2, 1, 'AC-3', 'Lossy', 'en', 'EN'),
            (3, 1, 0, 'E-AC-3', 'Lossy', 'nb', 'NB'), (4, 1, 0, 'AC-3', 'Lossy', 'en', 'EN'), (5, 1, 0, 'E-AC-3', 'Lossy', 'en', 'EN')");
        foreach ([1 => 2, 2 => 2, 3 => 1, 4 => 1, 5 => 1] as $id => $count) {
            $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, video_count, audio_count, text_count, created_at, updated_at) VALUES ({$id}, 0, 10, 1, {$count}, 0, '2026-01-01', '2026-01-01')");
        }
        $this->exec('UPDATE mediainfo_general_tracks SET text_count = 1 WHERE media_file_id = 1');
        $this->exec('UPDATE mediainfo_general_tracks SET audio_count = 0 WHERE media_file_id = 5');
        $this->exec("UPDATE mediainfo_video_tracks SET colour_primaries = 'BT.2020', transfer_characteristics = 'PQ' WHERE media_file_id = 1");
        $this->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (1, 'plex', 'Plex', 'plex', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, title, collections_json, labels_json, created_at, updated_at) VALUES
            (1, 1, 'plex', 'L', 'r1', 'T1', '[\"Noir\"]', '[\"Kids\"]', '2026-01-01', '2026-01-01'), (2, 1, 'plex', 'L', 'r2', 'T2', '[]', '[]', '2026-01-01', '2026-01-01')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function filterTemplates(): iterable
    {
        yield 'a cover image is no 4K video' => ['4k-movies', [1, 5]];
        yield 'a cover image is no 4K episode' => ['4k-episodes', [5]];
        yield 'a cover image is no 4K film' => ['4k-films', [1]];
        yield 'the 8-bit track is the 4K one' => ['8-bit-4k', [5]];
        yield 'a remux by its quality name, with lossy audio alone' => ['lossy-audio-on-remux', [4]];
        yield 'no subtitle track is a count of 0' => ['no-subtitles', [2, 3, 4, 5]];
        yield 'no audio track is a count of 0' => ['silent-video', [5]];
        yield 'more audio than no subtitles' => ['more-audio-than-subtitles', [1, 2, 3, 4]];
        yield 'BT.2020 primaries under a PQ transfer' => ['bt2020-video', [1]];
        yield 'an empty collection list is no collection' => ['in-a-plex-collection', [1]];
        yield 'an empty label list is no label' => ['has-plex-labels', [1]];
    }

    /** @param list<int> $files */
    #[DataProvider('filterTemplates')]
    public function testAFilterTemplateFindsItsFiles(string $template, array $files): void
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'flat';
        $state->path = '';
        $state->mode = 'paged';
        $state->filterRules = array_map(Cast::toStringKeyedArray(...), Cast::toList(self::config('filter', $template)['rules'] ?? null));
        $query = (new MediaTableQueryBuilder())->buildAllIdsQuery($state);
        $result = (new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'template', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $result->getValue());
        sort($ids);

        self::assertSame($files, $ids);
    }

    /** The release is a remux by its quality name, which Sonarr writes as Bluray-1080p Remux. */
    public function testLossyOnRemuxMarksTheLossyTracksOfARemux(): void
    {
        self::assertSame([[1, 1], [2, 1]], $this->markedTracks('lossy-on-remux'));
    }

    /** A Cantonese title takes a Chinese track, and a Norwegian title a Bokmål track. */
    public function testOriginalLanguageAudioMarksTheTracksOfTheTitlesLanguage(): void
    {
        self::assertSame([[1, 1], [2, 0], [3, 0]], $this->markedTracks('original-language-audio'));
    }

    /** A language added to the language table fails here until the template pairs it. */
    public function testOriginalLanguageAudioPairsEveryLanguageWithItsCode(): void
    {
        $pairs = [];
        $rules = array_map(Cast::toStringKeyedArray(...), Cast::toList(self::style('original-language-audio')['when'] ?? null));
        self::assertSame(0, count($rules) % 2);
        foreach (array_chunk($rules, 2) as $index => [$title, $audio]) {
            self::assertSame(['title', 'original_language', 'eq', 'and'], [$title['source'] ?? null, $title['field'] ?? null, $title['operator'] ?? null, $title['connector'] ?? null]);
            self::assertSame(['audio', 'language_normalized', 'eq', 'same'], [$audio['source'] ?? null, $audio['field'] ?? null, $audio['operator'] ?? null, $audio['track'] ?? null]);
            self::assertSame($index === intdiv(count($rules), 2) - 1 ? 'and' : 'or', $audio['connector'] ?? null);
            foreach (Cast::toList($title['values'] ?? null) as $name) {
                $name = Cast::toString($name);
                self::assertArrayNotHasKey($name, $pairs, "'{$name}' is paired twice.");
                $pairs[$name] = array_map(Cast::toString(...), Cast::toList($audio['values'] ?? null));
            }
        }

        $languages = (new LanguageUtils())->languages();
        foreach ($languages as $code => ['name' => $name]) {
            self::assertContains($code, $pairs[$name] ?? [], "{$name} needs its code {$code}.");
        }
        // The names Sonarr and Radarr give, and the ones a provider's code gives, that no
        // language of the table is named after.
        foreach (['Flemish' => 'NL', 'Portuguese (Brazil)' => 'PT', 'Spanish (Latino)' => 'ES', 'Cantonese' => 'ZH', 'Serbo-Croatian' => 'SR'] as $name => $code) {
            self::assertContains($code, $pairs[$name] ?? [], "{$name} needs the code {$code}.");
        }
        foreach ($pairs as $name => $codes) {
            foreach ($codes as $code) {
                self::assertArrayHasKey($code, $languages, "{$name} names no known code.");
            }
        }
        // The Norwegian Bokmål schema step spells every stored Bokmål with its ring, so the template names the
        // language once, as Tabularr names it.
        self::assertArrayNotHasKey(\App\Core\Database\Migration\Steps\V312NorwegianBokmalName::OLD_NAME, $pairs, 'Bokmål is listed once, with its ring.');
    }

    /** A warning for an ID the kind need not have would stand on nearly every row. */
    public function testMissingIdsMarksAnIdOnTheKindsThatNeedIt(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, title, created_at, updated_at) VALUES (6, '/t6', 'album', 'T6', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (6, 6, 'media', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (6, 6, '/t6/6.flac', '6.flac', 'flac', 10, 0, '2026-01-01')");

        $marked = [];
        foreach (Cast::toList(self::config('style', 'missing-ids')['styles'] ?? null) as $style) {
            $style = Cast::toStringKeyedArray($style);
            $field = Cast::toString(Cast::toStringKeyedArray(Cast::toList($style['columns'] ?? null)[0] ?? null)['field'] ?? null);
            $rows = $this->whenRows($style, 'title', [1, 4, 6]);
            $marked[$field] = array_map(static fn(array $row): int => RowCast::int($row['media_file_id'] ?? null), $rows);
            sort($marked[$field]);
        }

        self::assertSame([
            'tvdb_id' => [4], 'tmdb_id' => [1, 4], 'imdb_id' => [1, 4], 'tvmaze_id' => [4],
            'musicbrainz_artist_id' => [6], 'musicbrainz_release_group_id' => [6], 'musicbrainz_release_id' => [6],
        ], $marked);
    }

    /**
     * The `[file, track]` pairs the one style of a template marks.
     *
     * @return list<array{int, int}>
     */
    private function markedTracks(string $template): array
    {
        $tracks = array_map(static fn(array $row): array => [RowCast::int($row['media_file_id'] ?? null), RowCast::int($row['track'] ?? null)], $this->whenRows(self::style($template), 'audio', [1, 2, 3]));
        sort($tracks);

        return $tracks;
    }

    /**
     * What a style's Only When matches of the given files.
     *
     * @param array<string, mixed> $style
     * @param list<int>            $files
     * @return list<array<string, mixed>>
     */
    private function whenRows(array $style, string $source, array $files): array
    {
        $when = array_map(Cast::toStringKeyedArray(...), Cast::toList($style['when'] ?? null));
        $query = (new StyleWhenQueryBuilder(new FilterConditionBuilder()))->build($when, $source, $files);
        self::assertNotNull($query);
        $result = (new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'template', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return array<string, mixed> */
    private static function style(string $template): array
    {
        $styles = Cast::toList(self::config('style', $template)['styles'] ?? null);
        self::assertCount(1, $styles);

        return Cast::toStringKeyedArray($styles[0]);
    }

    /** @return array<string, mixed> */
    private static function config(string $type, string $template): array
    {
        $file = self::TEMPLATES_DIR . $type . '/' . $template . '.json';
        self::assertFileExists($file);

        return Cast::toStringKeyedArray(Json::decodeArrayOrEmpty((string) file_get_contents($file))['config'] ?? null);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
