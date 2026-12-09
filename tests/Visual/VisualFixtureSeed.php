<?php

declare(strict_types=1);

namespace Tests\Visual;

use App\Config\Writing\ConfigJsonStore;
use App\Core\Process\ExternalTool;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;

/**
 * The row data behind the visual-regression fixture, kept in one place so that
 * {@see \Tests\Unit\Visual\VisualFixtureSeedTest} can run it against a freshly migrated schema.
 *
 * It lives here rather than inline in prepare-fixture.php because of how this fixture rots.
 * The seeder only ever runs from `pretest:visual`, which only ever runs from
 * `npm run test:visual`. A command nobody has cause to type while changing the schema. So a
 * migration that renames a column the fixture writes lands green, and the breakage is found
 * whenever someone next tries to regenerate a snapshot, by which time the baselines have been
 * drifting for however long it has been. That is exactly what happened with V35DurationSeconds:
 * `media_titles.runtime` became `duration`, and nothing noticed until the seeder was next run.
 *
 * Guarding the INSERTs is worth the indirection because the column lists are the part that
 * breaks. The settings writes in the seeder are ordinary bound statements against a table
 * with a far more stable shape. The library statistics come from the real calculator, see
 * {@see seedLibraryStatistics()}.
 *
 * Everything here exists to make a page render NON-empty. An empty-state screenshot proves
 * almost nothing about a layout. The settings section's repeated layout breakages were all in
 * populated cards. So each block below is named for the surface it fills.
 */
final class VisualFixtureSeed
{
    /** The fixture's library id. Also referenced by media_files.library_id below. */
    public const int LIBRARY_ID = 900;

    /** Both media_files ids, as the edit-tracks spec passes them (`file_ids[]=9001&...`). */
    public const array MEDIA_FILE_IDS = [9001, 9002];

    /** The finished job the task-monitor snapshot opens. */
    public const int JOB_ID = 9100;

    /**
     * The two media_files the bulk-rename snapshot opens, and where their files live under the
     * fixture data root.
     *
     * They exist because FileDialogController::loadBulkFiles() calls `is_file()` on every path
     * and drops what is not there. A dialog asked about the two files above answers "No valid
     * files to rename", because their paths (/media/media/media/…) are deliberately synthetic
     * and no such file exists on any machine. Renaming is one of the few surfaces that has to
     * touch the disk to render at all, so these two get real (empty) files, written by
     * prepare-fixture.php under the fixture's own data root.
     *
     * Their rows are inserted there too rather than in {@see insertSql()}: an absolute path
     * under the data root is only known at run time, and it must not end up in this file, where
     * it would be one checkout's path baked into the fixture.
     *
     * The bulk-rename dialog itself renders filenames only. The directory rides along in a
     * `data-dir` attribute, but the Media Table prints the directory of every file it
     * lists as a folder header, so these two rows put the checkout's own path into
     * `media-table.png` and `media-detail-panel.png` all the same. Which is what
     * {@see MEDIA_MOUNT_DIR} and {@see MEDIA_CLIENT_ROOT} are for: every path here must sit
     * under `MEDIA_MOUNT_DIR`, the one directory the fixture aliases to a fixed client root.
     * {@see \Tests\Unit\Visual\VisualFixtureSeedTest} holds the two to each other.
     *
     * @var array<int, string> media_files.id => path relative to the data root
     */
    public const array RENAME_FIXTURE_FILES = [
        9003 => 'media/Series/ANIME/Aster Station/Season 01/Aster Station - S01E03.mkv',
        9004 => 'media/Series/ANIME/Beacon Harbor/Season 02/Beacon Harbor - S02E08.mkv',
    ];

    /**
     * The data-root-relative directory holding every file the fixture writes to disk. The
     * server side of the mount `prepare-fixture.php` declares in the fixture `config.json`.
     */
    public const string MEDIA_MOUNT_DIR = 'media';

    /**
     * The client root that directory is displayed as, with `ui.path_display` pinned to
     * `client` so the app resolves it.
     *
     * A file the bulk-rename dialog can open has to be a file that really exists, and the only
     * directory this fixture may create one in is its own data root, which lives inside the
     * checkout, so its absolute path is different in every worktree. Path Translation is the
     * app's own answer to "show this path as something else" ({@see \App\Web\Presenters\PathDisplay},
     * config.json `path_mappings`), and it makes the folder header read `V:\Series\ANIME\…` on
     * every machine and in every checkout, while `is_file()`, the `data-path` attributes and
     * everything else the app acts on keep the real server path.
     *
     * The fixture's synthetic `/media/media/media` paths have no mapping and are photographed in
     * server form, so one picture carries both path forms.
     */
    public const string MEDIA_CLIENT_ROOT = 'V:';

    /**
     * The `computed_at` stamped on the fixture library's statistics payload.
     *
     * It is fixed so the Libraries settings page prints the same date on every run. It lies in
     * the future because {@see LibraryStatisticsCache::load()} rejects a payload older than the
     * panel TTL, and a rejected payload renders the library panel's stale state.
     */
    public const string STATISTICS_COMPUTED_AT = '2099-01-01T00:00:00+00:00';

    /** The folder under the fixture's data root that every media tool path points into, which the fixture never creates. */
    public const string MISSING_TOOLS_DIR = 'no-tools';

    /**
     * The fixture's config.json, which prepare-fixture.php writes into the data root it resets.
     *
     * @param string $fixtureRoot The fixture's data root, with forward slashes.
     * @param string $fixtureMediaRoot The folder of the fixture's real media files under that root.
     * @param int|null $fixturePort The port the fixture's server answers on, or null when the run names none.
     * @return array<string, mixed>
     */
    public static function configDocument(string $fixtureRoot, string $fixtureMediaRoot, ?int $fixturePort): array
    {
        $document = [
            'schema_version' => ConfigJsonStore::SCHEMA_VERSION,
            'global_config' => [
                'log_dir' => '',
                'db_dir' => '',
                'db_backup_dir' => '',
                'trash_dir' => '',
                'temp_dir' => '',
                'transcode_dir' => '',
                'minimum_log_level' => 'critical',
                'skip_hidden' => false,
                'mediainfo_workers' => 1,
                'tdarr_cache_ttl' => 60,
                'mercure_subscribe_url' => '/.well-known/mercure',
                'mercure_publisher_jwt_key' => '',
                'mercure_subscriber_jwt_key' => '',
                'mercure_jwt' => '',
                // Every media tool path names a file in a folder the fixture never creates. A blank
                // path lets Tabularr find the tools on PATH, and the top bar's health check would then
                // start each one it finds on every page the suite opens. A path that does not exist
                // is reported as missing, so the health check and Settings → Media Tools start no
                // tool. VisualFixtureToolPathsTest holds this.
                ...self::missingToolPaths($fixtureRoot),
                // Photographs the developer-only surfaces with the gate OPEN. `development_mode` is a
                // store=file key that is off by default, and it hides /settings/developer (a clean 404),
                // its sidebar entry, and the runtime internals in the topbar memory panel. With it off,
                // the settings-page walk would find the developer link missing and quietly photograph
                // one page fewer, which is the failure that walk exists to prevent.
                'development_mode' => true,
                // Photographs Settings → Script Tasks with its list, which a new install does not show.
                'script_tasks_enabled' => true,
                // Turns the login page on WITHOUT gating anything else. `GET /login` redirects to `/`
                // whenever the policy is disabled, so a login snapshot needs a method selected; pairing
                // it with "disabled for local addresses" means AuthGuard lets 127.0.0.1 straight through
                // to every other page (AuthGuard step 3, before any session or account check). One
                // server, no shared login state, and the Security page renders configured values
                // instead of its off state.
                'security_authentication_method' => 'forms',
                'security_authentication_required' => 'disabled_for_local_addresses',

            ],
            // The one mount that makes this fixture's on-disk files photographable. The bulk-rename
            // dialog drops any file `is_file()` cannot find, so two of the four media_files have to be
            // real files, and the only place this fixture may create one is its own data root, which
            // sits under the system temp in a folder named for the tree's fixture port and the worker
            // slot. The Media Table prints the directory of every file it lists, so those two rows put
            // `…/Temp/tabularr-visual-fixture/tree-<port>/slot-<n>/…` into media-table.png and
            // media-detail-panel.png, and a baseline carrying it could only ever match on the machine,
            // in the tree, and on the slot that produced it.
            //
            // Path Translation is the app's own single authority for showing a path as something else
            // (App\Web\Presenters\PathDisplay), so the fixture aliases that directory to a fixed client
            // root and pins `ui.path_display` to 'client' below. The folder header then reads
            // `V:\Series\ANIME\…` on every machine and in every checkout, while `data-path`, is_file()
            // and every value the app reads back stay the real server path. Display only, by design.
            //
            // `client_filesystem` is stated rather than left to default, because it decides the
            // separator the translated path is drawn with: unstated, a POSIX host would photograph
            // `V:/Series/…` where Windows photographs `V:\Series\…`.
            //
            // The synthetic `/media/media/media/…` paths are deliberately left unmapped. Mapping them
            // would lose the server form, and one picture carries both path forms and both branches of
            // FolderBreadcrumb.
            'path_mappings' => [
                'client_filesystem' => 'windows',
                'client_mounts'     => [VisualFixtureSeed::MEDIA_CLIENT_ROOT => $fixtureMediaRoot],
            ],
            // Settings → Connections reads ConnectionRegistry, which reads config.json, and
            // prepare-fixture.php writes these into the `connections` table through the same sync an
            // install runs, so the pages that read the table, such as Title Tags, see them too. Addresses are
            // RFC5737 documentation IPs so that nothing here can resolve, let alone be contacted: the
            // page renders from configuration alone, and a fixture that could reach a real Sonarr would
            // be a fixture whose screenshot depends on whether that Sonarr is up.
            'connections' => [
                'sonarr-main' => [
                    'id'      => 'sonarr-main',
                    'name'    => 'Sonarr',
                    'type'    => 'sonarr',
                    'enabled' => true,
                    'address' => '192.0.2.10',
                    'port'    => 8989,
                    'api_key' => '0000000000000000000000000000cafe',
                ],
                'radarr-main' => [
                    'id'      => 'radarr-main',
                    'name'    => 'Radarr',
                    'type'    => 'radarr',
                    'enabled' => true,
                    'address' => '192.0.2.11',
                    'port'    => 7878,
                    'api_key' => '0000000000000000000000000000beef',
                ],
                'plex-main' => [
                    'id'      => 'plex-main',
                    'name'    => 'Plex',
                    'type'    => 'plex',
                    'enabled' => false,
                    'address' => '192.0.2.12',
                    'port'    => 32400,
                    'api_key' => '0000000000000000000000000000feed',
                ],
            ],
            // Declared here as well as seeded into the database below, and the two must describe the
            // same library. config.json owns the library definitions; the pre-seeded
            // config_sync.* signature is only meant to save the first request the work of a sync, not
            // to hide a disagreement. When this list was empty, any sync that did run treated the
            // seeded rows as removed and soft-deleted them. Matching `config_key` makes a sync an
            // idempotent update of library 900 instead.
            'libraries' => [
                [
                    'config_key'  => 'anime-shows',
                    'name'        => 'Anime Shows',
                    'description' => 'Deterministic browser-test library',
                    'paths'       => [
                        [
                            'path'            => '/media/media/media/Series/ANIME',
                            'media_type'      => 'series',
                            'title_depth'     => 1,
                            'inotify_enabled' => false,
                            'media_servers'   => [],
                        ],
                    ],
                ],
            ],
        ];
        // The port the server answers on. LoopbackRelay counts a loopback request for any other port
        // as a relay's, and a relay's visitor signs in, so every page would open the sign-in page.
        if ($fixturePort !== null) {
            $document['global_config']['server.port'] = $fixturePort;
        }

        return $document;
    }

    /**
     * Every media tool path, each naming a file in {@see MISSING_TOOLS_DIR} under the fixture's
     * data root, keyed as config.json's global section keys them.
     *
     * @return array<string, string>
     */
    public static function missingToolPaths(string $fixtureRoot): array
    {
        $paths = [];
        foreach (ExternalTool::cases() as $tool) {
            $paths[$tool->settingKey()] = $fixtureRoot . '/' . self::MISSING_TOOLS_DIR . '/' . $tool->value . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        }

        return $paths;
    }

    /**
     * Computes the fixture library's statistics with the real calculator and stores them
     * through the real cache, with `computed_at` pinned to {@see STATISTICS_COMPUTED_AT}.
     *
     * The cache stamps its own payload version on save, so a version bump or a new payload key
     * reaches the fixture without an edit here. The database must already hold {@see insertSql()}.
     */
    public static function seedLibraryStatistics(
        LibraryStatisticsCalculator $calculator,
        LibraryStatisticsCache $cache,
    ): void {
        $statistics = $calculator->computeStats(self::LIBRARY_ID);
        $statistics['computed_at'] = self::STATISTICS_COMPUTED_AT;
        $stored = $cache->save(self::LIBRARY_ID, $statistics);
        \PHPUnit\Framework\Assert::assertTrue($stored->isSuccess(), $stored->getMessage());
    }

    /**
     * Every INSERT the fixture makes into the main database, as one script for SQLite3::exec().
     *
     * Timestamps are literal rather than bound so the whole thing stays a single exec() and
     * every run produces byte-identical rows. A snapshot suite cannot afford CURRENT_TIMESTAMP.
     */
    public static function insertSql(): string
    {
        return <<<'SQL'
            INSERT INTO libraries (id, config_key, name, description, deleted_at, created_at, updated_at)
            VALUES (900, 'anime-shows', 'Anime Shows', 'Deterministic browser-test library', NULL,
                    '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            INSERT INTO library_paths (id, library_id, path, media_type, title_depth, deleted_at, created_at, updated_at,
                                       first_scan_started_at, first_scanned_at)
            VALUES (900, 900, '/media/media/media/Series/ANIME', 'series', 1, NULL,
                    '2026-01-15 12:00:00', '2026-01-15 12:00:00', '2026-01-15 12:00:00', '2026-01-15 12:05:00');

            INSERT INTO media_titles
                (id, title, title_normalized, title_path, release_year, tvdb_id, tmdb_id, imdb_id, kind,
                 created_at, updated_at)
            VALUES
                (9001, 'Aster Station', 'aster station', '/media/media/media/Series/ANIME/Aster Station',
                 2024, 490001, 990001, 'tt9000001', 'series', '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 'Beacon Harbor', 'beacon harbor', '/media/media/media/Series/ANIME/Beacon Harbor',
                 2023, 490002, 990002, 'tt9000002', 'series', '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            INSERT INTO media_title_details
                (media_title_id, release_date, original_language, status, duration, certification, genres_json,
                 studio, rating_imdb, rating_tmdb)
            VALUES
                (9001, '2024-04-08', 'en', 'Continuing', 2820.0, 'TV-14', '["Drama","Science Fiction"]',
                 'Northstar Studio', 8.4, 8.1),
                (9002, '2023-09-19', 'ja', 'Ended', 3120.0, 'TV-PG', '["Mystery","Adventure"]',
                 'Harbor Works', 7.9, 7.7);

            INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at)
            VALUES
                (9001, 9001, 1, '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 9002, 1, '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            INSERT INTO media_files
                (id, media_item_id, library_id, file_path, filename, file_extension, file_size,
                 file_mtime, deleted_at, deleted_reason, created_at)
            VALUES
                (9001, 9001, 900, '/media/media/media/Series/ANIME/Aster Station/Season 01/Aster Station - S01E01.mkv',
                 'Aster Station - S01E01.mkv', 'mkv', 4294967296, 1736942400, NULL, NULL, '2026-01-15 12:00:00'),
                (9002, 9002, 900, '/media/media/media/Series/ANIME/Beacon Harbor/Season 02/Beacon Harbor - S02E07.mkv',
                 'Beacon Harbor - S02E07.mkv', 'mkv', 3221225472, 1736942400, NULL, NULL, '2026-01-15 12:00:00'),
                (9009, 9001, 900, '/media/media/media/Series/ANIME/Aster Station/Season 01/Aster Station - Earlier Cut.mkv',
                 'Aster Station - Earlier Cut.mkv', 'mkv', 1073741824, 1736942400, '2026-01-15 10:00:00', 'trashed', '2026-01-15 09:00:00');

            INSERT INTO media_file_trash_entries (media_file_id, trashed_path, deleted_at, deleted_reason)
            VALUES (9009, '/media/media/media/Trash/Aster Station - Earlier Cut.mkv', '2026-01-15 11:00:00', 'emptied');

            INSERT INTO mediainfo_general_tracks
                (media_file_id, source_mtime, source_size, mediainfo_version, video_count, audio_count,
                 text_count, file_extension, format, file_size, duration, overall_bit_rate, frame_rate,
                 is_streamable, title, created_at, updated_at)
            VALUES
                (9001, 1736942400, 4294967296, '24.12', 1, 2, 2, 'mkv', 'Matroska', 4294967296,
                 2820.0, 12184300, 23.976, 1, 'Aster Station - Episode 1', '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 1736942400, 3221225472, '24.12', 1, 2, 2, 'mkv', 'Matroska', 3221225472,
                 3120.0, 8259552, 24.0, 1, 'Beacon Harbor - Episode 7', '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            INSERT INTO mediainfo_video_tracks
                (media_file_id, stream_order, stream_kind_order, track_id, unique_id, format, codec_id,
                 duration, bit_rate, width, height, frame_rate_mode, frame_rate, bit_depth, hdr_format,
                 language, language_normalized, "default", forced)
            VALUES
                (9001, 0, 0, 1, 'v-9001', 'HEVC', 'V_MPEGH/ISO/HEVC', 2820.0, 9000000, 3840, 2160,
                 'CFR', 23.976, 10, 'HDR10', 'en', 'en', 1, 0),
                (9002, 0, 0, 1, 'v-9002', 'AVC', 'V_MPEG4/ISO/AVC', 3120.0, 6200000, 1920, 1080,
                 'CFR', 24.0, 8, '', 'ja', 'ja', 1, 0);

            INSERT INTO mediainfo_audio_tracks
                (media_file_id, stream_order, stream_kind_order, track_id, unique_id, format,
                 format_commercial_if_any, codec_id, duration, bit_rate, channels, channel_layout,
                 sampling_rate, bit_depth, title, language, language_normalized, "default", forced)
            VALUES
                (9001, 1, 0, 2, 'a-9001-en', 'E-AC-3', 'Dolby Digital Plus', 'A_EAC3', 2820.0,
                 768000, 6, 'L R C LFE Ls Rs', 48000, 24, 'English 5.1', 'en', 'en', 1, 0),
                (9001, 2, 1, 3, 'a-9001-ja', 'AAC', '', 'A_AAC-2', 2820.0,
                 256000, 2, 'L R', 48000, 24, 'Japanese Stereo', 'ja', 'ja', 0, 0),
                (9002, 1, 0, 2, 'a-9002-ja', 'FLAC', '', 'A_FLAC', 3120.0,
                 1100000, 6, 'L R C LFE Ls Rs', 48000, 24, 'Japanese 5.1', 'ja', 'ja', 1, 0),
                (9002, 2, 1, 3, 'a-9002-en', 'AAC', '', 'A_AAC-2', 3120.0,
                 256000, 2, 'L R', 48000, 24, 'English Stereo', 'en', 'en', 0, 0);

            INSERT INTO mediainfo_text_tracks
                (media_file_id, stream_order, stream_kind_order, track_id, unique_id, format, codec_id,
                 duration, element_count, title, language, language_normalized, "default", forced)
            VALUES
                (9001, 3, 0, 4, 's-9001-en', 'ASS', 'S_TEXT/ASS', 2820.0, 721,
                 'English Full', 'en', 'en', 1, 0),
                (9001, 4, 1, 5, 's-9001-signs', 'ASS', 'S_TEXT/ASS', 2820.0, 104,
                 'Signs & Songs', 'en', 'en', 0, 1),
                (9002, 3, 0, 4, 's-9002-en', 'UTF-8', 'S_TEXT/UTF8', 3120.0, 804,
                 'English Full', 'en', 'en', 1, 0),
                (9002, 4, 1, 5, 's-9002-ja', 'PGS', 'S_HDMV/PGS', 3120.0, 122,
                 'Japanese Signs', 'ja', 'ja', 0, 1);

            INSERT INTO task_presets (id, preset_name, task_key, description, options_json, created_at, updated_at)
            VALUES (9001, 'Keep preferred audio', 'c89a360c' /* Edit Tracks */, 'Stable visual-test preset',
                    '{"track_recipe":{"version":2,"audio":{"default":{"mode":"position","position":1}}}}',
                    '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            -- The migrator stamps its built-in presets with the seeding time, which the Task
            -- presets page shows in its Changed column.
            UPDATE task_presets SET created_at = '2026-01-15 12:00:00', updated_at = '2026-01-15 12:00:00'
            WHERE id <> 9001;

            -- The Media Table's three preset combos, and the bodies the column builder, the
            -- filter builder and the bulk-rename preset bar open with. Without a row of each
            -- type those three modals photograph an empty "new preset" draft, which is the one
            -- state their layout cannot go wrong in.
            INSERT INTO ui_presets (id, kind, name, is_system, is_hidden, config_json, created_at, updated_at)
            VALUES
                (9001, 'column', 'Codec Audit', 0, 0,
                 '[{"key":"file.filename","label":"Filename","format":"auto","width":"auto","pinned":true,"wrap":false,"enabled":true},{"key":"video.format","label":"Video Codec","format":"auto","width":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"audio.format","label":"Audio Codec","format":"auto","width":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"file.file_size","label":"File Size","format":"auto","width":"auto","pinned":false,"wrap":false,"enabled":true}]',
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 'column', 'Subtitle Audit', 0, 0,
                 '[{"key":"file.filename","label":"Filename","format":"auto","width":"auto","pinned":true,"wrap":false,"enabled":true},{"key":"text.format","label":"Subtitle Format","format":"auto","width":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"text.language","label":"Subtitle Language","format":"auto","width":"auto","pinned":false,"wrap":false,"enabled":true}]',
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9003, 'filter', 'HEVC only', 0, 0,
                 '{"rules":[{"id":"rule_visual0001","source":"video","field":"format","operator":"eq","values":["HEVC"],"enabled":true}],"additional_files":""}',
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9004, 'filter', 'Dual audio', 0, 0,
                 '{"rules":[{"id":"rule_visual0002","source":"calc_audio","field":"language_count","operator":"gt","values":["1"],"enabled":true},{"id":"rule_visual0003","source":"file","field":"file_extension","operator":"eq","values":["mkv"],"enabled":true}],"additional_files":""}',
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9005, 'rename', 'Dot to space', 0, 0,
                 '{"version":1,"mode":"current_name","rules":{"find":".","replace_with":" ","case_sensitive":false,"match_mode":"literal","occurrence":"all","cleanup_collapse_spaces":true,"cleanup_trim":true}}',
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9006, 'style', 'Flag HEVC', 0, 0,
                 '{"version":2,"styles":[{"id":"style_visual0001","enabled":true,"columns":[{"source":"video","field":"format"}],"operator":"eq","values":["HEVC"],"when":[],"decoration":{"icon":"fa-film","iconColor":"style-slate","borderColor":"","textColor":""}}]}',
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                -- The Track Inventory and Movie Browser templates' columns, which
                -- media-table-widths.spec.js opens at four window widths: the Filename, an Auto
                -- column, beside fourteen and six fixed ones.
                (9007, 'column', 'Track Inventory', 0, 0,
                 '[{"key":"file.filename","label":"Filename","width":"auto","format":"auto","pinned":true,"wrap":false,"enabled":true},{"key":"general.video_count","label":"Video","width":"80px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"general.audio_count","label":"Audio","width":"80px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"general.text_count","label":"Subtitles","width":"100px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"general.image_count","label":"Images","width":"80px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"general.menu_count","label":"Menus","width":"80px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_general.track_count_total","label":"All tracks","width":"100px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_video.track_count","label":"Video tracks","width":"110px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_video.hdr_track_count","label":"HDR tracks","width":"100px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_audio.language_count","label":"Audio languages","width":"130px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_audio.format_count","label":"Audio formats","width":"120px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_text.language_count","label":"Subtitle languages","width":"150px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_text.format_count","label":"Subtitle formats","width":"140px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_general.language_count_all","label":"Languages","width":"100px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"calc_general.container_overhead_bytes","label":"Overhead","width":"110px","format":"auto","pinned":false,"wrap":false,"enabled":true}]',
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9008, 'column', 'Movie Browser', 0, 0,
                 '[{"key":"file.filename","label":"Filename","width":"auto","format":"auto","pinned":true,"wrap":false,"enabled":true},{"key":"title.release_year","label":"Year","width":"80px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"video.format","label":"Codec","width":"100px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"video.width","label":"Resolution","width":"100px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"general.duration","label":"Duration","width":"100px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"file.file_size","label":"Size","width":"110px","format":"auto","pinned":false,"wrap":false,"enabled":true},{"key":"file.file_mtime","label":"Modified","width":"160px","format":"datetime","pinned":false,"wrap":false,"enabled":true}]',
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            -- Settings → Schedules. next_due_at is far enough out that the background runner
            -- cannot decide either row is due and enqueue a job mid-run — a schedule that fires
            -- would put a live job on the dashboard and change what the task snapshots see.
            INSERT INTO schedules
                (id, schedule_name, kind, system_key, task_key, options_json, target_paths_json,
                 interval_value, interval_unit, anchor_time, enabled, next_due_at, last_run_at,
                 last_job_id, created_at, updated_at)
            VALUES
                (9001, 'Nightly library scan', 'user', NULL, 'bb3ab062' /* Library Scan */, '{}', '[]',
                 1, 'days', '03:00', 1, '2099-01-01 03:00:00', '2026-01-15 03:00:00', NULL,
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 'Weekly subtitle cleanup', 'user', NULL, 'd306d14d' /* Clean Embedded Subtitles */, '{}',
                 '["/media/media/media/Series/ANIME"]',
                 7, 'days', '04:30', 0, '2099-01-08 04:30:00', NULL, NULL,
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            -- Settings → Security: the account card and the API-token table.
            INSERT INTO users (id, username, password_hash, session_generation, last_login_at, created_at, updated_at)
            VALUES (9001, 'visual', '$2y$10$0000000000000000000000000000000000000000000000000000', 1,
                    '2026-01-15 09:30:00', '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            INSERT INTO api_tokens (id, label, token, scopes, path_mappings_json, revoked_at, last_used_at, created_at, updated_at)
            VALUES
                (9001, 'Sonarr webhook', 'visual-fixture-token-sonarr', 'tasks:read,tasks:write', '', NULL,
                 '2026-01-15 10:15:00', '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 'Retired script', 'visual-fixture-token-retired', 'tasks:read', '', '2026-01-15 11:00:00',
                 NULL, '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            -- Settings → Title Tags: the catalog, one rule, one policy, and two assignments so
            -- the usage counts are not all zero.
            INSERT INTO tags (id, tag_key, label, label_normalized, description, color, icon, is_archived, sort_order, created_at, updated_at)
            VALUES
                -- Real palette tokens, checked against TitleTag::COLOR_TOKENS. `style-emerald`
                -- sat here for months and is not one of them: an unknown token resolves to
                -- nothing, every color-mix() built on it is invalid, and the chip photographed
                -- with no background and no border at all. The suite was blind to the recipe.
                (9001, 'keep-forever', 'Keep Forever', 'keep forever', 'Never proposed for cleanup.', 'style-green', 'fa-lock', 0, 1,
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 'needs-subs', 'Needs Subtitles', 'needs subtitles', 'Missing an English subtitle track.', 'style-amber', 'fa-closed-captioning', 0, 2,
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9003, 'archived-tag', 'Retired Label', 'retired label', 'Kept for history only.', 'style-slate', 'fa-box-archive', 1, 3,
                 '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json, stats_json, created_at, updated_at)
            VALUES
                (9001, 'rule', 'Tag ended series', 'tag ended series', 1,
                 '{"conditions":[{"id":"cond_visual0001","source":"title","field":"status","operator":"eq","values":["Ended"],"enabled":true}]}',
                 '{"matched":1}', '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 'policy', 'Sonarr tag sync', 'sonarr tag sync', 1,
                 '{"direction":"inbound"}', '{}', '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (9001, 9001);

            INSERT INTO media_title_tags
                (media_title_id, tag_id, source_kind, source_key, assigned_by_user_id, reason, created_at, updated_at)
            VALUES
                (9001, 9001, 'manual', 'manual', NULL, NULL, '2026-01-15 12:00:00', '2026-01-15 12:00:00'),
                (9002, 9002, 'rule', '9001', NULL, 'Matched "Tag ended series"', '2026-01-15 12:00:00', '2026-01-15 12:00:00');

            -- The job the task-monitor snapshot opens. Seeded FINISHED, and that matters: a
            -- queued or running row is claimable, and any worktree's task worker that happens
            -- to be draining the queue would pick it up and rewrite the very rows being
            -- photographed. A completed job is inert.
            INSERT INTO jobs
                (id, task_key, status, percent, target_paths_json, trigger_source, latest_log_line,
                 error_message, scope_file_count, result_total, result_evaluated, result_failed,
                 result_skipped, result_changed, result_matched, result_would_change, options_json,
                 worker_pid, queued_at, started_at, finished_at, created_at, updated_at)
            VALUES
                (9100, 'd306d14d' /* Clean Embedded Subtitles */, 'completed', 100, '["/media/media/media/Series/ANIME"]',
                 'manual', 'Finished: 1 changed, 1 skipped, 1 failed.', NULL,
                 3, 3, 1, 1, 1, 1, 0, 0, '{"skip_processed":false}',
                 NULL, '2026-01-15 12:00:00', '2026-01-15 12:00:05', '2026-01-15 12:02:41',
                 '2026-01-15 12:00:00', '2026-01-15 12:02:41');
            SQL;
    }

    /**
     * The INSERTs that belong to runtime.db, which the app ATTACHes as schema `runtime`.
     *
     * Separate from {@see insertSql()} because it is a separate database file: the seeder has to
     * ATTACH it before running this, and a caller that has not cannot run it at all. Placement
     * follows the rule in AGENTS.md. Produced by the app at runtime and losable without losing
     * user data, so `job_files`, `job_logs` and `events` live here while `jobs` itself does not.
     */
    public static function runtimeInsertSql(): string
    {
        return <<<'SQL'
            -- The task monitor's file table: one row per outcome group, so the status chips,
            -- the badges and the per-row layout are all exercised by one screenshot.
            INSERT INTO runtime.job_files
                (id, job_id, media_file_id, file_path, new_media_file_id, status,
                 data_group_id, data_json, raw_output, created_at)
            VALUES
                (9101, 9100, 9001, '/media/media/media/Series/ANIME/Aster Station/Season 01/Aster Station - S01E01.mkv',
                 NULL, 'changed', NULL, '{"removed_tracks":2}', 'Removed 2 subtitle tracks.', '2026-01-15 12:01:12'),
                (9102, 9100, 9002, '/media/media/media/Series/ANIME/Beacon Harbor/Season 02/Beacon Harbor - S02E07.mkv',
                 NULL, 'skipped', NULL, '{"reason":"already clean"}', 'Nothing to do.', '2026-01-15 12:01:48'),
                -- media_file_id 9003 is a rename fixture file that prepare-fixture.php writes, and
                -- the monitor names the row from that media_files row. It also cannot be 9001 a
                -- second time — job_files is UNIQUE (job_id, media_file_id).
                (9103, 9100, 9003, '/media/media/media/Series/ANIME/Aster Station/Season 01/Aster Station - S01E02.mkv',
                 NULL, 'failed', NULL, '{"error":"mkvpropedit exited 2"}', 'mkvpropedit exited 2.', '2026-01-15 12:02:33');

            -- The run lists its files in path order, which is the order the monitor shows them.
            INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state, job_file_id)
            VALUES (9100, 1, 9001, 2, 9101), (9100, 2, 9003, 5, 9103), (9100, 3, 9002, 4, 9102);

            INSERT INTO runtime.job_logs (id, job_id, raw_output, created_at)
            VALUES (9100, 9100,
                    '[12:00:05] Starting clean-embedded-subtitles over 3 files.' || char(10) ||
                    '[12:01:12] Aster Station - S01E01.mkv: removed 2 subtitle tracks.' || char(10) ||
                    '[12:01:48] Beacon Harbor - S02E07.mkv: already clean, skipped.' || char(10) ||
                    '[12:02:33] Aster Station - S01E02.mkv: mkvpropedit exited 2.' || char(10) ||
                    '[12:02:41] Finished: 1 changed, 1 skipped, 1 failed.',
                    '2026-01-15 12:02:41');

            -- Settings → Events. Seeded at warning and above because that is the level the
            -- events snapshot filters to: the app writes an `app.started` info event on every
            -- single request, so an info-level view photographs a repeat count that has already
            -- moved by the time the shutter opens.
            INSERT INTO runtime.events
                (id, created_at, last_at, level, kind, message, origin, source_tag, pid, job_id, repeat_count, match_key)
            VALUES
                (9001, '2026-01-15 12:02:33', '2026-01-15 12:02:33', 'error', 'task.failed',
                 'Clean Embedded Subtitles failed on 1 of 3 files.', 'task-worker', 'TaskWorker', 4242, 9100, 1,
                 'visual-fixture-task-failed'),
                (9002, '2026-01-15 11:41:07', '2026-01-15 11:58:12', 'warning', 'connection.lost',
                 'Sonarr at 192.168.1.10:8989 did not answer; retrying on the next sync.', 'servarr', 'ServarrClient', 4242, NULL, 3,
                 'visual-fixture-connection-lost'),
                (9003, '2026-01-15 09:12:44', '2026-01-15 09:12:44', 'warning', 'settings.changed',
                 'Minimum log level changed from info to critical.', 'web', 'SettingsController', 4242, NULL, 1,
                 'visual-fixture-settings-changed');
            SQL;
    }

    /**
     * Row counts the INSERTs above are expected to produce, as table => [predicate, count].
     *
     * A drifted column list is the loud failure. Exec() raises. These catch the quiet one:
     * a table gaining a constraint that silently rejects a row, or the SQL being edited without
     * the spec's expectations moving with it (css-architecture.spec.js asserts 2 files and
     * 10 tracks in the edit-tracks modal, which is these video + audio + text counts).
     *
     * Each count is scoped to the fixture's own ids rather than being a whole-table count,
     * because the app seeds rows of its own. Task_presets also holds every built-in preset, so
     * `SELECT COUNT(1) FROM task_presets` answers something else each time a built-in is added
     * or removed.
     *
     * @return array<string, array{string, int}>
     */
    public static function expectedRowCounts(): array
    {
        return [
            'libraries'          => ['id = 900', 1],
            'library_paths'      => ['library_id = 900', 1],
            'media_titles'       => ['id IN (9001, 9002)', 2],
            'media_title_details' => ['media_title_id IN (9001, 9002)', 2],
            'media_items'        => ['id IN (9001, 9002)', 2],
            'media_files'        => ['id IN (9001, 9002)', 2],
            'media_file_trash_entries'   => ['media_file_id = 9009', 1],
            'mediainfo_general_tracks'  => ['media_file_id IN (9001, 9002)', 2],
            'mediainfo_video_tracks'    => ['media_file_id IN (9001, 9002)', 2],
            'mediainfo_audio_tracks'    => ['media_file_id IN (9001, 9002)', 4],
            'mediainfo_text_tracks'     => ['media_file_id IN (9001, 9002)', 4],
            'task_presets'       => ['id = 9001', 1],
            'ui_presets'         => ['id BETWEEN 9001 AND 9008', 8],
            'schedules'          => ['id IN (9001, 9002)', 2],
            'users'              => ['id = 9001', 1],
            'api_tokens'         => ['id IN (9001, 9002)', 2],
            'tags'               => ['id IN (9001, 9002, 9003)', 3],
            'tag_definitions'    => ['id IN (9001, 9002)', 2],
            'tag_definition_tags' => ['definition_id = 9001', 1],
            'media_title_tags'   => ['media_title_id IN (9001, 9002)', 2],
            'jobs'               => ['id = 9100', 1],
            // media_files 9003/9004 are NOT here: prepare-fixture.php writes them with bound
            // statements once it knows the data root, so they are not part of this script and a
            // caller running only insertSql() will not have them.
        ];
    }

    /**
     * The same, for the tables in the ATTACHed `runtime` schema.
     *
     * Kept apart from {@see expectedRowCounts()} for the same reason the SQL is: a caller
     * without runtime.db attached can check the main database and skip these.
     *
     * @return array<string, array{string, int}>
     */
    public static function expectedRuntimeRowCounts(): array
    {
        return [
            'runtime.job_listed_files' => ['job_id = 9100', 3],
            'runtime.job_files' => ['job_id = 9100', 3],
            'runtime.job_logs'  => ['job_id = 9100', 1],
            'runtime.events'    => ['id IN (9001, 9002, 9003)', 3],
        ];
    }
}
