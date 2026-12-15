<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v331 to v332: a column preset saved from its template and never changed heads its short values with
 * short headers, as the templates now do, in columns as wide as the header or the usual values need.
 *
 * Season and Episode over `1 x 1` is S & E, Audio Tracks over a digit is A:Tracks, and Rotten Tomatoes
 * Critics Rating, which made a column of 240 pixels for two digits, is RT Critics. The short forms are
 * the tags {@see \App\Web\Presenters\HeaderLabelResolver} writes, and the header's tooltip says the
 * column's full name, so a person loses nothing.
 *
 * As in {@see V321RatingColumnsSayTheyAreRatings}, a preset is rewritten only when it has a name its
 * template had and its config is one an install holds of that template after schema steps 275 to 331,
 * compared by the canonical text {@see V313TemplateCopiesTakeTheirFixes::canonical()} writes,
 * because any other preset is one a person made or changed. Every other column keeps its settings and
 * its place, and the name and the description stay. A starter preset that follows its template is left
 * to {@see \App\Web\Services\StarterPresetFollow}.
 */
final class V332ShortHeadersOverShortValues implements MigrationStep
{
    /** The key in a stored source of the record a starter preset keeps. */
    private const string STARTER_KEY = 'starter';

    /**
     * By each name a template had, the template's ID and the SHA-256 of the canonical text of every
     * config an install can hold from a version of it. Each form is the config the import stores of a
     * version git history shipped under that template's file, passed through schema steps 275, 313, 314,
     * 315, 318, and 321. A version from before the Media Manager columns had their present keys is
     * there twice, with those columns under their new keys and without them.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const array SHIPPED_FORMS = [
        'Audio Tracks' => ['audio-tracks', ['b759fe09267320a4eceb1aa763431641193ebf9126d5cc61eadc43db3c0a5e56']],
        'Emby Details' => ['emby-details', ['674afb54e5a706b9cb45798ab12eee829018c993a3c664975fb0c6a47387b02c']],
        'Episode Anomalies' => ['episode-anomalies', [
            'b8c67e90af5b9fdaba605f66bf1e0c3e0197003785fb527cacdab1cf0dbe6308',
            '9c849e89ba6ff621b8cf66685656ad5e6b896e651c5c666250783e6584f5f6cf',
        ]],
        'Episode anomalies' => ['episode-anomalies', ['9c849e89ba6ff621b8cf66685656ad5e6b896e651c5c666250783e6584f5f6cf']],
        'File Basics' => ['file-basics', ['9bc6d0405f6f19dd0f6151f97a4e156cbc3a561bf159631b4b72cb0a919d2d84']],
        'Folder Review' => ['folder-review', [
            '69db5b495cf0dff0e3d251be170e1b9e967a6f17026dfa7143d9ad49ba2b897d',
            '35133284888f84f03bfcbe32152c759c1b4a70eea1072bafd833fba29a1ca36b',
        ]],
        'Folder review' => ['folder-review', ['35133284888f84f03bfcbe32152c759c1b4a70eea1072bafd833fba29a1ca36b']],
        'Jellyfin Details' => ['jellyfin-details', ['804b6fdf66c42ae9397a470d58dfba4e6a8749388e03518dcd256c38df698a95']],
        'Languages Overview' => ['languages-overview', ['f2de55ecb87237e199cb188bffab4d5efd7815c7d25f9db0ea9302637b7a271b']],
        'Library Links' => ['library-links', [
            '6f9b62a783b0b0871ccec4cc1bf4f60cf5727005ee997bfee15525f8157248d0',
            '3bf0592417921a72d781f329964856cd6aee00d7267a2314c387109f880258c5',
        ]],
        'Library links' => ['library-links', [
            '3bf0592417921a72d781f329964856cd6aee00d7267a2314c387109f880258c5',
            'c694b02f10c61f5fec0d05664f675c240ef259d9209bc48223951ece0f4f6896',
        ]],
        'Media Tracks' => ['media-tracks', [
            '1b41222c2883f8fccfdff5b89bcb81385a807abc7dce9aa416928cb4d2e16ced',
            'ae129ec561adc7cc110abb5b5ebd9637bbde8e171323af9b85388977412ff8e5',
        ]],
        'Metadata Compare' => ['metadata-compare', [
            '4a28af9ab8be39268a3c98f7062c01672e9c53ebb3e0f63c406174d02b09375a',
            '74ab58763a4c6ba7c068f90312cf7a8dd261bf02cbef4e58a4dbe862e7f28f06',
        ]],
        'People and Ratings' => ['people-and-ratings', [
            '5b7ee72f83e09b502494cc01cb4a5a796757b92087e3ac2c27035a0a2edccdc2',
            'a7530f708fde01d1fc49b17afc8ab411b8e7c562d9e55c1f18e5d20588e1127a',
        ]],
        'People and ratings' => ['people-and-ratings', ['a7530f708fde01d1fc49b17afc8ab411b8e7c562d9e55c1f18e5d20588e1127a']],
        'Plex Details' => ['plex-details', ['13d57aa542e38eaabd007c9935882243889c8a600db49ddf44198df40c1a40f7']],
        'Plex details' => ['plex-details', ['720366da8bd9cb1e3d5785f916e2d4011bc190805fe9fe59f4d9bcc1d6bda4bc']],
        'Quality Review' => ['quality-review', [
            '5223a23d5bc08840252ecfadbd0f2b5b921795b1bd53e28223415de4f7e4c2ca',
            'fdf9731a08237dda2bc3285fb331b474ac8f8c1ab75c2de5f04b5efdef4fabca',
            'ab7da1ce9b50541dd8bec563590cf657ab5bb66956469450e90b77e6ff8b5d5f',
        ]],
        'Quality review' => ['quality-review', ['ab7da1ce9b50541dd8bec563590cf657ab5bb66956469450e90b77e6ff8b5d5f']],
        'Release Dates Compare' => ['release-dates-compare', [
            '773749270378f22ffd3ce672bd2013e1b8c52a60f9bcdf114f6ad46f6c97dc90',
            '55e467864e687fc357dc32542f84812d86e930cda9d106a931facbc9bad023f1',
        ]],
        'Release Details' => ['release-details', [
            '82f8c4e7fe0217acb994ff8d18e670eb78fc8ee46d4f2bb6c7401a31760dfd3b',
            '662e9aed837311fe7bcad8a2c0a8df928b3f068429f599b6cb2e5b94470ffa67',
        ]],
        'Release details' => ['release-details', [
            '662e9aed837311fe7bcad8a2c0a8df928b3f068429f599b6cb2e5b94470ffa67',
            '372a2a877d35360449cc80aaf699838afccc35ca7fa1dbada81b883fb0b9d5a0',
        ]],
        'Season Consistency' => ['season-consistency', [
            'bd0428787df7d0d216b977d2a06e45290265fcb5058473032a07b4646a7925ee',
            '1992f9ad0c2dca769ca3833e7c22941e98b0ae44a73cbb3c020c2a92752f8723',
            'a4f78610f4ac867641559aaa0aa5c709c0f4b5a5c953ee04ad2acd05d4726af9',
        ]],
        'Season consistency' => ['season-consistency', ['a4f78610f4ac867641559aaa0aa5c709c0f4b5a5c953ee04ad2acd05d4726af9']],
        'Series Completion' => ['series-completion', ['263638cbb79824dc793a495dc797ba375fac57b1830b886e861ecde3d7f76ece']],
        'Series completion' => ['series-completion', ['5cb29ef3df74a89931a015e64df8c9dea92d2628644c6e14f988801e8c5afa5d']],
        'Storage Review' => ['storage-review', [
            '3b6627ed6b513a0fc9ec6f8d010f9a50c541c107849a12c894aa7c2c14246c51',
            '5e013847a3048a706a7dad39a6ca1f9ecefaf22d75eb5e5cd344a0d3b31e3dad',
        ]],
        'Storage review' => ['storage-review', ['5e013847a3048a706a7dad39a6ca1f9ecefaf22d75eb5e5cd344a0d3b31e3dad']],
        'Subtitle Review' => ['subtitle-review', ['99c89a182386ce88f4d87abdeb38d43bd9c66b640d6d7b3acbbe1b5c380815d0']],
        'Subtitle review' => ['subtitle-review', ['99c89a182386ce88f4d87abdeb38d43bd9c66b640d6d7b3acbbe1b5c380815d0']],
        'Subtitle Tracks' => ['subtitle-tracks', ['ae4ede262429cd81b70de8036ee76f65841439d3acfc78f834e0245853f87c5f']],
        'Track Inventory' => ['track-inventory', [
            'ce48e674a567aa8836b1cac31a1b59f018ea020baae3c7b62798b8fe91a5055b',
            '9c50ccfff50fe62c3f5db129af6e3aa075a3dd4aee24c4ec15901a08ec4ff760',
        ]],
        'Track inventory' => ['track-inventory', ['9c50ccfff50fe62c3f5db129af6e3aa075a3dd4aee24c4ec15901a08ec4ff760']],
        'Track Titles' => ['track-titles', [
            '71aee629e63ac517884542ba62820cb5352bf5a5ac314855fc870fae98d1324d',
            'ba457e23c4684bd693fd6b171e80ee0fc2e98834f5b8a04d4d33527ebb9f6722',
        ]],
        'Video Tracks' => ['video-tracks', [
            '95384fd73b2793a1541fafb11f5a0a5c75bc95adb8734cfd04504c94c40d5b47',
            '278f9a4a0f1cef4bd7abdde23f773ab28b5122ce89a3fc651bdf6922a05f8385',
        ]],
    ];

    /**
     * The label and the width each column takes, by the template's ID and the column's key.
     *
     * @var array<string, array<string, array{label: string, width: string}>>
     */
    private const array HEADERS = [
        'audio-tracks' => [
            'general.audio_count' => ['label' => 'A:Tracks', 'width' => 'auto'],
        ],
        'emby-details' => [
            'emby_title.rating_audience' => ['label' => 'Audience', 'width' => '100px'],
        ],
        'episode-anomalies' => [
            'calc_volume.avg_file_size' => ['label' => 'Avg Size', 'width' => '110px'],
            'calc_volume.avg_duration' => ['label' => 'Avg Duration', 'width' => '120px'],
            'calc_volume.avg_bit_rate' => ['label' => 'Avg Bitrate', 'width' => '110px'],
            'calc_entry.file_count' => ['label' => 'Files', 'width' => '70px'],
        ],
        'file-basics' => [
            'entry.volume_plus_entry' => ['label' => 'S & E', 'width' => 'auto'],
        ],
        'folder-review' => [
            'calc_file.directory_file_count' => ['label' => 'Folder Files', 'width' => '120px'],
            'calc_file.directory_extension_count' => ['label' => 'Folder Exts', 'width' => '110px'],
            'calc_title.distinct_extension_count' => ['label' => 'Title Exts', 'width' => '100px'],
            'calc_title.distinct_directory_count' => ['label' => 'Title Folders', 'width' => '120px'],
        ],
        'jellyfin-details' => [
            'jellyfin_title.rating_audience' => ['label' => 'Audience', 'width' => '100px'],
        ],
        'languages-overview' => [
            'calc_audio.language_count' => ['label' => 'A:Languages', 'width' => '120px'],
            'calc_text.language_count' => ['label' => 'S:Languages', 'width' => '120px'],
            'calc_audio.undefined_language_count' => ['label' => 'Undefined', 'width' => '110px'],
            'mediamanager_file.languages' => ['label' => 'MM Languages', 'width' => '150px'],
        ],
        'library-links' => [
            'mediamanager_title.status' => ['label' => 'MM Status', 'width' => '110px'],
            'mediamanager_title.monitored' => ['label' => 'Monitored', 'width' => '110px'],
            'mediamanager_entry.monitored' => ['label' => 'Ep. Monitored', 'width' => '130px'],
            'plex_file.file_exists' => ['label' => 'Plex File', 'width' => '100px'],
            'plex_file.has_preview_thumbnails' => ['label' => 'Plex Thumbs', 'width' => '130px'],
            'jellyfin_file.file_exists' => ['label' => 'Jellyfin File', 'width' => '120px'],
            'jellyfin_file.has_preview_thumbnails' => ['label' => 'Jellyfin Thumbs', 'width' => '140px'],
        ],
        'media-tracks' => [
            'entry.volume_plus_entry' => ['label' => 'S & E', 'width' => 'auto'],
            'general.audio_count' => ['label' => 'A:Tracks', 'width' => 'auto'],
            'general.text_count' => ['label' => 'S:Tracks', 'width' => 'auto'],
            'video.format' => ['label' => 'V:Format', 'width' => 'auto'],
        ],
        'metadata-compare' => [
            'mediamanager_title.year' => ['label' => 'MM Year', 'width' => '100px'],
            'mediamanager_title.original_language' => ['label' => 'MM Language', 'width' => '130px'],
        ],
        'people-and-ratings' => [
            'title.rating_rt_critic' => ['label' => 'RT Critics', 'width' => '100px'],
            'title.rating_rt_audience' => ['label' => 'RT Audience', 'width' => '120px'],
            'title.rating_metacritic' => ['label' => 'Metacritic', 'width' => '110px'],
        ],
        'plex-details' => [
            'plex_title.rating_audience' => ['label' => 'Audience', 'width' => '100px'],
        ],
        'quality-review' => [
            'video.format' => ['label' => 'V:Codec', 'width' => '100px'],
            'video.bit_rate' => ['label' => 'V:Bitrate', 'width' => '100px'],
            'audio.format' => ['label' => 'A:Codec', 'width' => '110px'],
            'general.overall_bit_rate' => ['label' => 'Bitrate', 'width' => '100px'],
        ],
        'release-dates-compare' => [
            'mediamanager_title.release_date' => ['label' => 'MM Release', 'width' => '120px'],
            'mediamanager_entry.release_date' => ['label' => 'MM Air Date', 'width' => '120px'],
            'entry.release_date' => ['label' => 'Air Date', 'width' => '100px'],
        ],
        'release-details' => [
            'mediamanager_file.quality_name' => ['label' => 'MM Quality', 'width' => '120px'],
            'mediamanager_file.quality_source' => ['label' => 'MM Source', 'width' => '110px'],
        ],
        'season-consistency' => [
            'calc_volume.distinct_audio_language_count' => ['label' => 'A:Languages', 'width' => '120px'],
            'calc_volume.distinct_resolution_count' => ['label' => 'Heights', 'width' => '90px'],
            'calc_title.distinct_extension_count' => ['label' => 'Title Exts', 'width' => '100px'],
        ],
        'series-completion' => [
            'calc_title.entry_count' => ['label' => 'Episodes', 'width' => '100px'],
            'calc_title.entry_with_file_count' => ['label' => 'With File', 'width' => '100px'],
            'calc_title.missing_entry_count' => ['label' => 'Missing', 'width' => '90px'],
            'calc_title.completion_percent' => ['label' => 'Title %', 'width' => '90px'],
            'calc_volume.entry_count' => ['label' => 'Season Eps', 'width' => '120px'],
            'calc_volume.completion_percent' => ['label' => 'Season %', 'width' => '100px'],
        ],
        'storage-review' => [
            'calc_file.duplicate_group_size' => ['label' => 'Duplicates', 'width' => '110px'],
            'calc_file.item_file_count' => ['label' => 'Item Files', 'width' => '110px'],
            'calc_file.directory_file_count' => ['label' => 'Folder Files', 'width' => '120px'],
            'calc_title.file_count' => ['label' => 'Title Files', 'width' => '100px'],
        ],
        'subtitle-review' => [
            'text.format' => ['label' => 'S:Format', 'width' => '130px'],
            'calc_text.language_count' => ['label' => 'S:Languages', 'width' => '120px'],
            'calc_text.undefined_language_count' => ['label' => 'Untagged', 'width' => '100px'],
        ],
        'subtitle-tracks' => [
            'general.text_count' => ['label' => 'S:Tracks', 'width' => 'auto'],
        ],
        'track-inventory' => [
            'calc_video.track_count' => ['label' => 'V:Tracks', 'width' => '100px'],
            'calc_audio.language_count' => ['label' => 'A:Languages', 'width' => '120px'],
            'calc_audio.format_count' => ['label' => 'A:Formats', 'width' => '110px'],
            'calc_text.language_count' => ['label' => 'S:Languages', 'width' => '120px'],
            'calc_text.format_count' => ['label' => 'S:Formats', 'width' => '110px'],
        ],
        'track-titles' => [
            'video.track_id' => ['label' => 'V:ID', 'width' => 'auto'],
            'video.title' => ['label' => 'V:Title', 'width' => '160px'],
        ],
        'video-tracks' => [
            'video.format' => ['label' => 'V:Format', 'width' => 'auto'],
        ],
    ];

    public function targetVersion(): int
    {
        return 332;
    }

    public function describe(): string
    {
        return 'Shortening the headers over short values in the unchanged column presets saved from their templates';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin shortening the headers of the saved column presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the short headers of the saved column presets: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $count = $changed->getValue();
            $logger->info($count === 1
                ? 'A column preset saved from its template has the template\'s short column headers, because nobody changed it.'
                : $count . ' column presets saved from their templates have the templates\' short column headers, because nobody changed them.', $category);
        }

        return Result::success('The column presets saved from their templates have the short column headers, or what a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Rewrites each unchanged column preset saved from a template with a new header and returns how
     * many it rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, name, config_json, source_json FROM ui_presets WHERE kind = 'column' ORDER BY id",
            [],
            'Read the column presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }

        $changed = 0;
        foreach ($read->getValue() as $row) {
            $stored = RowCast::string($row['config_json'] ?? null);
            $fixed = self::fixed(RowCast::string($row['name'] ?? null), $stored, RowCast::string($row['source_json'] ?? null));
            if ($fixed === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$fixed, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save a column preset with its template\'s short headers',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Shortened the headers over short values in the unchanged column presets.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The config a preset takes, or null for a preset this step leaves as it is: one whose config is
     * no form an install holds of its template, and a starter preset that follows its template.
     */
    private static function fixed(string $name, string $stored, string $source): ?string
    {
        $shipped = self::SHIPPED_FORMS[$name] ?? null;
        if ($shipped === null || self::isFollowingStarter($source)) {
            return null;
        }
        [$template, $forms] = $shipped;
        $config = Json::decodeValue($stored, $problem);
        if (!is_array($config) || !in_array(hash('sha256', V313TemplateCopiesTakeTheirFixes::canonical('column', $config)), $forms, true)) {
            return null;
        }

        return Json::encodeValue(self::withShortHeaders($config, self::HEADERS[$template]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The columns with each new label and width, every column in its place, and every other setting
     * as it was.
     *
     * @param array<array-key, mixed> $columns
     * @param array<string, array{label: string, width: string}> $headers
     * @return list<mixed>
     */
    private static function withShortHeaders(array $columns, array $headers): array
    {
        $fixed = [];
        foreach ($columns as $column) {
            $key = is_array($column) && is_string($column['key'] ?? null) ? $column['key'] : null;
            $fixed[] = $key !== null && is_array($column) && isset($headers[$key]) ? array_merge($column, $headers[$key]) : $column;
        }

        return $fixed;
    }

    /** Whether the stored source holds a starter record, which {@see \App\Web\Services\StarterPresetFollow} reads. */
    private static function isFollowingStarter(string $source): bool
    {
        $decoded = $source === '' ? null : Json::decodeValue($source, $problem);

        return is_array($decoded) && is_array($decoded[self::STARTER_KEY] ?? null);
    }
}
