<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V275ColumnTemplatesLeaveTitle;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\ColumnShowsFor;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationStates;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * V275 takes the Title column out of a column preset that holds exactly what an install saved from
 * a column template, and leaves every other column preset as it is.
 *
 * Each template's form at v274 is the template as it is shipped now with its Title column put back
 * as the second column, where every template had it, and with the labels, the key, and the widths
 * its columns had then. It goes into the database through the
 * repository's own import, the path a new install and Templates take, so the text the step reads is
 * the text a real install stored. A copy of the first Movie Browser, as earlier updates left it with
 * two columns this version no longer knows dropped and two formats rewritten, takes the change too.
 * A preset with one change, a renamed one, and the two templates that keep their Title column keep
 * their text, and a second run changes nothing more.
 */
#[ReadsFolders('web/assets/templates/column')]
final class V275ColumnTemplatesLeaveTitleTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string DIR = __DIR__ . '/../../../../../../web/assets/templates/column/';
    private const string AT_V331 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v331.json';
    private const string AT_V332 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v332.json';

    /** The label each template gave its Title column, where it was not "Title". */
    private const array TITLE_LABELS = ['Episode Anomalies' => 'Series', 'Season Consistency' => 'Series', 'TV Episode Browser' => 'Series'];

    /**
     * The widths a template's columns had at v274 where the template has changed them since, because
     * a copy saved then holds the old width: each Size column was 100 pixels until it became 110 so
     * that "1,023.99 MB" fits, schema step 313 widened each other column listed so its header fits, and
     * schema step 314 widened the Rotten Tomatoes columns of People and Ratings to write the name out,
     * schema step 315 widened the percent columns of Series Completion for their whole-word headers,
     * and schema step 321 widened the rating columns of People and Ratings and Plex Details for headers
     * that say they are ratings.
     */
    private const array WIDTHS_AT_V274 = [
        'Audio Review'               => ['calc_audio.max_channels' => '110px'],
        'Encoding Details'           => ['video.frame_rate_mode' => '110px'],
        'Episode Anomalies'          => ['file.file_size' => '100px', 'calc_volume.avg_file_size' => '130px', 'calc_volume.avg_duration' => '150px', 'calc_volume.avg_bit_rate' => '150px'],
        'Folder Review'              => ['file.file_size' => '100px'],
        'Languages Overview'         => ['calc_audio.language_count' => '120px', 'calc_text.language_count' => '130px', 'calc_audio.undefined_language_count' => '120px', 'mediamanager_file.languages' => '180px'],
        'Library Links'              => ['mediamanager_title.status' => '130px', 'mediamanager_entry.monitored' => '140px'],
        'Metadata Compare'           => ['mediamanager_title.year' => '100px', 'mediamanager_title.original_language' => '140px'],
        'Movie Browser'              => ['file.file_size' => '100px'],
        'Music Browser'              => ['file.file_size' => '100px', 'music.track_position' => '110px'],
        'People and Ratings'         => ['title.rating_imdb' => '100px', 'title.rating_tmdb' => '100px', 'title.rating_rt_critic' => '90px', 'title.rating_rt_audience' => '110px', 'title.rating_metacritic' => '100px'],
        'Plex Details'               => ['plex_title.content_rating' => '90px', 'plex_title.rating_audience' => '90px'],
        'Playback Summary'           => ['file.file_size' => '100px', 'audio.language_normalized' => '120px'],
        'Quality Review'             => ['file.file_size' => '100px', 'audio.language_normalized' => '120px'],
        'Release Dates Compare'      => ['mediamanager_title.release_date' => '160px', 'mediamanager_entry.release_date' => '160px'],
        'Release Details'            => ['mediamanager_file.quality_name' => '160px', 'mediamanager_file.quality_source' => '130px'],
        'Season Consistency'         => ['file.file_size' => '100px', 'calc_volume.distinct_audio_language_count' => '180px'],
        'Series Completion'          => ['calc_title.completion_percent' => '120px', 'calc_volume.completion_percent' => '130px'],
        'Storage Review'             => ['file.file_size' => '100px'],
        'Subtitle Review'            => ['calc_text.language_count' => '140px', 'audio.language_normalized' => '120px', 'calc_text.undefined_language_count' => '120px'],
        'TV Episode Browser'         => ['file.file_size' => '100px'],
        'Tabularr Metadata Provider' => ['title.certification' => '100px'],
        'Track Inventory'            => ['calc_audio.language_count' => '130px'],
    ];

    /**
     * The labels a template's columns had at v274 where the template has changed them since, by the
     * key the column has now, because a copy saved then holds the old label: schema step 313 gave the
     * labels title case and wrote TVDB for TheTVDB, and gave Movie Browser and TV Episode Browser the Resolution column in place
     * of Width, schema step 314 wrote Rotten Tomatoes out, and schema step 321 headed the rating columns as
     * ratings, so such an entry holds the key and the label it had.
     */
    private const array COLUMNS_AT_V274 = [
        'Audio Review' => ['audio.format_commercial_if_any' => 'Commercial name', 'audio.sampling_rate' => 'Sample rate', 'audio.bit_depth' => 'Bit depth', 'audio.title' => 'Track title', 'calc_audio.max_channels' => 'Max channels'],
        'Encoding Details' => ['video.bit_depth' => 'Bit depth', 'video.encoded_library_version' => 'Encoder version', 'video.encoded_library_settings' => 'Encoder settings', 'video.encoded_date' => 'Video encoded', 'general.encoded_date' => 'File encoded', 'video.frame_rate_mode' => 'Frame mode'],
        'Episode Anomalies' => ['entry.name' => 'Episode name', 'calc_volume.avg_file_size' => 'Season avg size', 'calc_volume.file_size_deviation_pct' => 'Size vs season', 'calc_volume.avg_duration' => 'Season avg duration', 'calc_volume.avg_bit_rate' => 'Season avg bitrate', 'calc_entry.file_count' => 'Files on episode'],
        'External IDs' => ['title.sub_type' => 'Sub type', 'title.musicbrainz_release_id' => 'MusicBrainz release', 'entry.musicbrainz_recording_id' => 'Recording id', 'music.musicbrainz_recording_id' => 'Tag recording id', 'music.catalog_number' => 'Catalog number'],
        'Folder Review' => ['calc_file.parse_state' => 'Parse state', 'calc_file.directory_file_count' => 'Files in folder', 'calc_file.directory_extension_count' => 'Extensions in folder', 'calc_title.distinct_extension_count' => 'Extensions in title', 'calc_title.distinct_directory_count' => 'Folders in title'],
        'HDR and Color' => ['video.bit_depth' => 'Bit depth', 'video.hdr_format' => 'HDR format', 'video.hdr_format_compatibility' => 'HDR compatibility', 'video.color_space' => 'Color space'],
        'Library Links' => ['mediamanager_title.status' => 'Media manager status', 'mediamanager_title.monitored' => 'Title monitored', 'mediamanager_title.quality_profile' => 'Quality profile', 'mediamanager_entry.monitored' => 'Episode monitored', 'mediamanager_file.quality_cutoff_not_met' => 'Below cutoff', 'plex_title.library_title' => 'Plex library', 'plex_title.title' => 'Plex title', 'plex_file.file_exists' => 'Plex file exists', 'plex_file.file_accessible' => 'Plex accessible', 'plex_file.has_preview_thumbnails' => 'Plex thumbnails'],
        'Movie Browser' => ['video.resolution' => ['video.width', 'Resolution']],
        'Music Browser' => ['music.album_performer' => 'Album artist', 'music.track_position' => 'Track number', 'audio.bit_depth' => 'Bit depth', 'audio.sampling_rate' => 'Sample rate'],
        'People and Ratings' => ['title.rating_imdb' => 'IMDb', 'title.rating_tmdb' => 'TMDB', 'title.rating_rt_critic' => 'RT critic', 'title.rating_rt_audience' => 'RT audience', 'title.rating_metacritic' => 'Metacritic', 'calc_title.genre_count' => 'Genre count'],
        'Playback Summary' => ['audio.language_normalized' => 'Audio language', 'text.language_normalized' => 'Subtitle language'],
        'Plex Collections and Labels' => ['mediamanager_title.tags' => 'Media manager tags'],
        'Plex Details' => ['plex_title.title' => 'Plex title', 'plex_title.content_rating' => 'Rating', 'plex_title.rating_audience' => 'Audience', 'plex_file.file_exists' => 'File exists'],
        'Quality Review' => ['video.format' => 'Video codec', 'video.bit_depth' => 'Bit depth', 'video.bit_rate' => 'Video bitrate', 'audio.format' => 'Audio codec', 'audio.language_normalized' => 'Audio language', 'general.overall_bit_rate' => 'Overall bitrate'],
        'Release Dates Compare' => ['thetvdb_title.release_date' => 'TheTVDB Release', 'thetvdb_entry.air_date' => 'TheTVDB Air Date'],
        'Release Details' => ['mediamanager_file.quality_name' => 'Media manager quality', 'mediamanager_file.quality_source' => 'Media manager source', 'mediamanager_file.custom_formats' => 'Custom formats', 'mediamanager_file.quality_cutoff_not_met' => 'Below cutoff'],
        'Season Consistency' => ['calc_volume.distinct_resolution_count' => 'Heights in season', 'audio.language_normalized' => 'Audio language', 'calc_volume.distinct_audio_language_count' => 'Audio languages in season', 'calc_title.distinct_extension_count' => 'Extensions in title'],
        'Series Completion' => ['calc_title.entry_count' => 'Episodes defined', 'calc_title.entry_with_file_count' => 'Episodes with a file', 'calc_title.missing_entry_count' => 'Episodes missing', 'calc_title.completion_percent' => 'Title complete', 'calc_volume.entry_count' => 'Season episodes', 'calc_volume.missing_entry_count' => 'Season missing', 'calc_volume.completion_percent' => 'Season complete', 'calc_title.total_duration' => 'Total duration', 'calc_title.total_file_size' => 'Total size'],
        'Storage Review' => ['calc_file.duplicate_group_size' => 'Duplicate copies', 'calc_file.item_file_count' => 'Files on item', 'calc_file.directory_file_count' => 'Files in folder', 'calc_title.file_count' => 'Files in title', 'calc_title.total_file_size' => 'Title size'],
        'Subtitle Review' => ['text.language_normalized' => 'Subtitle language', 'text.format' => 'Subtitle format', 'text.title' => 'Subtitle title', 'calc_text.language_count' => 'Subtitle languages', 'calc_text.sdh_count' => 'SDH tracks', 'audio.language_normalized' => 'Audio language', 'calc_text.undefined_language_count' => 'Untagged subs'],
        'Track Inventory' => ['calc_general.track_count_total' => 'All tracks', 'calc_video.track_count' => 'Video tracks', 'calc_video.hdr_track_count' => 'HDR tracks', 'calc_audio.language_count' => 'Audio languages', 'calc_audio.format_count' => 'Audio formats', 'calc_text.language_count' => 'Subtitle languages', 'calc_text.format_count' => 'Subtitle formats'],
        'TV Episode Browser' => ['video.resolution' => ['video.width', 'Resolution']],
    ];

    /**
     * The columns a template has taken on since v274, which a copy saved then does not hold: schema
     * step 314 gave Library Links and Release Dates Compare the Jellyfin and Emby columns beside Plex's.
     */
    private const array ADDED_SINCE_V274 = [
        'jellyfin_title.library_title', 'jellyfin_title.title', 'jellyfin_file.file_exists', 'jellyfin_file.has_preview_thumbnails',
        'emby_title.library_title', 'emby_title.title', 'jellyfin_title.originally_available_at', 'emby_title.originally_available_at',
        'jellyfin_entry.originally_available_at', 'emby_entry.originally_available_at',
    ];

    /**
     * Movie Browser as the template of 2026-07-11 saved it, after the updates since: its Year and
     * Codec columns named keys this version no longer knows, and its formats became `auto`.
     */
    private const array FIRST_MOVIE_BROWSER = [
        ['key' => 'file.filename', 'label' => 'Filename', 'format' => 'auto', 'width' => 'auto', 'pinned' => true, 'wrap' => false, 'enabled' => true],
        ['key' => 'title.title', 'label' => 'Title', 'format' => 'auto', 'width' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
        ['key' => 'video.width', 'label' => 'Resolution', 'format' => 'auto', 'width' => '100px', 'pinned' => false, 'wrap' => false, 'enabled' => true],
        ['key' => 'general.duration', 'label' => 'Duration', 'format' => 'auto', 'width' => '100px', 'pinned' => false, 'wrap' => false, 'enabled' => true],
        ['key' => 'file.file_size', 'label' => 'Size', 'format' => 'auto', 'width' => '100px', 'pinned' => false, 'wrap' => false, 'enabled' => true],
        ['key' => 'file.file_mtime', 'label' => 'Modified', 'format' => 'datetime', 'width' => '160px', 'pinned' => false, 'wrap' => false, 'enabled' => true],
    ];

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v275-presets'));
        $main = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $main->getDb();
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success());
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success());
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->repo = new UiPresetRepository($main, self::createStub(LoggerInterface::class), new ResultHandler(self::createStub(LoggerInterface::class)), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsTwoHundredSeventyFour(): void
    {
        self::assertSame(275, (new V275ColumnTemplatesLeaveTitle())->targetVersion());
    }

    public function testEveryUnchangedCopyOfATemplateLeavesOutTheTitleAndKeepsEveryOtherColumn(): void
    {
        $names = self::currentNames();
        $this->import(array_map(fn(string $name): array => ['type' => 'column', 'name' => $name, 'config' => self::formAtV274($name)], $names));

        $this->apply();

        foreach ($names as $name) {
            $keys = array_values(array_filter(array_column(self::formAtV274($name), 'key'), static fn(mixed $key): bool => $key !== 'title.title'));
            self::assertSame($keys, array_column($this->stored($name), 'key'), $name);
        }
    }

    public function testACopyOfAnEarlierVersionThatUpdatesChangedLeavesOutTheTitleToo(): void
    {
        $this->import([['type' => 'column', 'name' => 'Movie Browser', 'config' => self::FIRST_MOVIE_BROWSER]]);

        $this->apply();

        $expected = self::FIRST_MOVIE_BROWSER;
        array_splice($expected, 1, 1);
        self::assertSame(array_column($expected, 'key'), array_column($this->stored('Movie Browser'), 'key'));
        self::assertSame('datetime', $this->stored('Movie Browser')[4]['format'] ?? null, 'every other column keeps its settings');
    }

    public function testTheShippedFormsAreTheTemplatesThatShowedTheTitle(): void
    {
        $leaving = [];
        $keeping = [];
        foreach (glob(self::DIR . '*.json') ?: [] as $path) {
            $template = self::template($path);
            $name = Cast::toString($template['name']);
            if (in_array(basename($path), ['metadata-compare.json', 'plex-metadata-provider.json'], true)) {
                $keeping[] = $name;
            } elseif (!in_array('title.title', array_column((array) ($template['config'] ?? []), 'key'), true) && isset(V275ColumnTemplatesLeaveTitle::SHIPPED_FORMS[$name])) {
                $leaving[] = $name;
            }
        }

        self::assertCount(21, $leaving, 'every template that left out the Title column has its shipped forms');
        self::assertSame([], array_intersect($keeping, array_keys(V275ColumnTemplatesLeaveTitle::SHIPPED_FORMS)));
    }

    public function testACopyWithOneChangeARenamedCopyAndTheTemplatesThatKeepTheTitleStay(): void
    {
        $wider = self::formAtV274('Audio Review');
        $wider[2]['width'] = '120px';
        $this->import([
            ['type' => 'column', 'name' => 'Audio Review', 'config' => $wider],
            ['type' => 'column', 'name' => 'My Audio', 'config' => self::formAtV274('Audio Review')],
            ['type' => 'column', 'name' => 'Metadata Compare', 'config' => self::columns(self::template(self::DIR . 'metadata-compare.json'))],
            ['type' => 'column', 'name' => 'Tabularr Metadata Provider', 'config' => self::columns(self::template(self::DIR . 'plex-metadata-provider.json'))],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->import([['type' => 'column', 'name' => 'Movie Browser', 'config' => self::formAtV274('Movie Browser')]]);
        $this->apply();
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->import([['type' => 'column', 'name' => 'Quality Review', 'config' => self::formAtV274('Quality Review')]]);
        $stored = Cast::toString($this->db->querySingle("SELECT config_json FROM ui_presets WHERE kind = 'column' AND name = 'Quality Review'"));
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL, updated_at TEXT NOT NULL DEFAULT '2026-11-25 10:00:00')");
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('column', 'Quality Review', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $stored, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($db);

        $result = $this->runStep($db);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($db));
    }

    private function apply(): void
    {
        $result = $this->runStep($this->db);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function runStep(SqliteConnection $db): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return (new V275ColumnTemplatesLeaveTitle())->apply($db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @param list<array<string, mixed>> $rows */
    private function import(array $rows): void
    {
        $imported = $this->repo->importUserPresets($rows);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(count($rows), $imported->getValue());
    }

    /** @return list<array<string, mixed>> */
    private function stored(string $name): array
    {
        $statement = $this->db->prepare("SELECT config_json FROM ui_presets WHERE kind = 'column' AND name = :name");
        self::assertNotFalse($statement);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $row = $statement->execute();
        self::assertNotFalse($row);
        $config = $row->fetchArray(SQLITE3_ASSOC);
        $statement->close();
        self::assertIsArray($config, $name);
        /** @var list<array<string, mixed>> */
        return json_decode(Cast::toString($config['config_json']), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The columns a template had at v274: the columns {@see byName()} gives, with the Title column
     * second, without the marks of video and music columns, which the templates took on later, and
     * with the labels and keys of COLUMNS_AT_V274 and the widths of WIDTHS_AT_V274.
     *
     * @return list<array<string, mixed>>
     */
    private static function formAtV274(string $name): array
    {
        $columns = array_map(
            static function (array $column) use ($name): array {
                $key = Cast::toString($column['key'] ?? '');
                $width = self::WIDTHS_AT_V274[$name][$key] ?? null;
                $then = self::COLUMNS_AT_V274[$name][$key] ?? null;
                $column = match (true) {
                    is_array($then) => ['key' => $then[0], 'label' => $then[1]] + $column,
                    is_string($then) => ['label' => $then] + $column,
                    default => $column,
                };

                return array_diff_key($width === null ? $column : ['width' => $width] + $column, [ColumnShowsFor::KEY => true]);
            },
            array_values(array_filter(self::columns(self::byName($name)), static fn(array $column): bool => !in_array($column['key'] ?? null, self::ADDED_SINCE_V274, true))),
        );
        array_splice($columns, 1, 0, [[
            'key' => 'title.title', 'label' => self::TITLE_LABELS[$name] ?? 'Title', 'width' => 'auto', 'format' => 'auto',
            'pinned' => false, 'wrap' => false, 'enabled' => true,
        ]]);

        return $columns;
    }

    /** @return list<string> The names of the 21 templates as they ship now. */
    private static function currentNames(): array
    {
        $names = [];
        foreach (glob(self::DIR . '*.json') ?: [] as $path) {
            $name = Cast::toString(self::template($path)['name']);
            if (isset(V275ColumnTemplatesLeaveTitle::SHIPPED_FORMS[$name])) {
                $names[] = $name;
            }
        }
        self::assertCount(21, $names);

        return $names;
    }

    /**
     * The template of a name: its form at v331 that
     * `tests/Fixtures/TemplateCopies/templates-at-v331.json` keeps, where step 332 changed it, or else
     * its form at v332 that `templates-at-v332.json` keeps, where step 333 changed it, or else the file.
     *
     * @return array<string, mixed>
     */
    private static function byName(string $name): array
    {
        foreach ([self::AT_V331, self::AT_V332] as $fixture) {
            foreach (self::template($fixture) as $template) {
                $template = Cast::toStringKeyedArray($template);
                if (($template['name'] ?? null) === $name) {
                    return $template;
                }
            }
        }
        foreach (glob(self::DIR . '*.json') ?: [] as $path) {
            $template = self::template($path);
            if (($template['name'] ?? null) === $name) {
                return $template;
            }
        }
        self::fail('No column template is named ' . $name);
    }

    /** @return array<string, mixed> */
    private static function template(string $path): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $template
     * @return list<array<string, mixed>>
     */
    private static function columns(array $template): array
    {
        /** @var list<array<string, mixed>> */
        return array_values(array_filter(
            (array) ($template['config'] ?? []),
            static fn(mixed $column): bool => is_array($column) && ($column['key'] ?? null) !== 'title.title' || in_array($template['name'] ?? '', ['Metadata Compare', 'Tabularr Metadata Provider'], true),
        ));
    }
}
