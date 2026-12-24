<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Database\SqliteConnection;

/**
 * The current shape of runtime.db, as idempotent DDL against the attached `runtime` schema.
 *
 * It builds a fresh runtime.db directly, and it is the final sweep after the versioned
 * steps in {@see \App\Core\Database\Migration\RuntimeSchemaMigrator}. It holds no historical
 * fixup, because a step does that. runtime.db holds what the app produces about itself and
 * can lose without losing user data, so no table here has a foreign key into the main database.
 */
final class RuntimeSchema
{
    /** Creates every `runtime.*` table and index that is missing. */
    public function ensure(SqliteConnection $main): void
    {
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."cache_embedded_subtitle_analyses" (
                media_file_id INTEGER NOT NULL,
                track_key TEXT NOT NULL,
                cache_key TEXT NOT NULL,
                payload_json TEXT NOT NULL,
                PRIMARY KEY (media_file_id, track_key)
            ) WITHOUT ROWID');

        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediamanager_artist_folders" (
                connection_id INTEGER NOT NULL,
                folder_path TEXT NOT NULL,
                remote_artist_id INTEGER NOT NULL,
                checked_at TEXT NOT NULL,
                PRIMARY KEY (connection_id, folder_path, remote_artist_id)
            ) WITHOUT ROWID');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_mediamanager_artist_folders_artist
            ON mediamanager_artist_folders(connection_id, remote_artist_id, checked_at)');

        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."cache_mkvmerge_entries" (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                path TEXT NOT NULL UNIQUE,
                modified INTEGER NOT NULL,
                filesize INTEGER NOT NULL,
                payload_json TEXT NOT NULL
            )');

        // One row per main.jobs row, holding the job-level raw log output.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."job_logs" (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id      INTEGER NOT NULL UNIQUE,
                raw_output  TEXT    NOT NULL,
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )');

        // One row per file in a run, in the order discovery listed it. `seq` numbers the
        // run's files from 1, and the monitor lists them by it. `state` is a JobFileState
        // code. `reason_id` names the run's job_file_reasons row that says why a skipped or
        // unchanged file was left alone. `job_file_id` is the file's job_files row, and NULL
        // when the file has nothing more to keep. A file with no media_files row yet has
        // media_file_id 0 and a job_files row holding its path. docs/TASK_FILE_REPORTS.md
        // "The run's file list" says when a file keeps a job_files row. `unit_id` is the
        // job_data_groups row of the season or title the file belongs to in a run that reports by
        // one, and NULL in a run that reports by file. See R115ReportUnitRows.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."job_listed_files" (
                job_id        INTEGER NOT NULL,
                seq           INTEGER NOT NULL,
                media_file_id INTEGER NOT NULL,
                state         INTEGER NOT NULL DEFAULT 0,
                reason_id     INTEGER,
                job_file_id   INTEGER,
                unit_id       INTEGER,
                PRIMARY KEY (job_id, seq)
            ) WITHOUT ROWID');
        // Unique per run and file, and led by the file, so a lookup across runs by file seeks
        // it too. A lookup by run and file still seeks both columns.
        $main->exec('CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_listed_files_media
            ON job_listed_files(media_file_id, job_id) WHERE media_file_id > 0');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_listed_files_state
            ON job_listed_files(job_id, state, seq)');
        // The few files a run lists by path, found from their job_files row.
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_listed_files_path
            ON job_listed_files(job_id, job_file_id) WHERE media_file_id = 0');
        // A purge unlinks the list rows of the job_files rows it deletes. Only a file with more
        // to keep has a job_files row, so the index holds a few rows of a large table.
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_listed_files_job_file
            ON job_listed_files(job_file_id) WHERE job_file_id IS NOT NULL');

        // Each distinct reason a run gave for leaving a file alone, stored once per run.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."job_file_reasons" (
                job_id    INTEGER NOT NULL,
                reason_id INTEGER NOT NULL,
                summary   TEXT    NOT NULL,
                PRIMARY KEY (job_id, reason_id)
            ) WITHOUT ROWID');
        $main->exec('CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_file_reasons_summary
            ON job_file_reasons(job_id, summary)');

        // The detail of a file in a run that has something to keep: a change, a failure, a
        // staged output, a report with details, a per-file log, Finder data, a produced file or
        // a path with no media_files row.
        //
        // `effect` is what an evaluated file's run accomplished or deferred, and NULL when it
        // accomplished nothing. `resolved_at` is when the row reached its resolution, naive
        // UTC, and NULL while it is queued or being worked on. `report_json` is a FileReport,
        // the words the monitor shows under the file name.
        $main->exec("CREATE TABLE IF NOT EXISTS \"runtime\".\"job_files\" (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id            INTEGER NOT NULL,
                media_file_id     INTEGER NOT NULL,
                file_path         TEXT,
                new_media_file_id INTEGER,
                output_media_file_ids_json TEXT,
                status            TEXT    NOT NULL DEFAULT 'queued',
                matched           INTEGER,
                effect            TEXT,
                resolved_at       TEXT,
                report_json       TEXT,
                data_group_id     INTEGER,
                data_json         TEXT,
                raw_output        TEXT,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )");

        // Two partial unique indexes rather than one on (job_id, media_file_id), so unresolved
        // paths, which carry media_file_id 0, can coexist. A resolved file is unique on
        // (job_id, media_file_id) and an unresolved one on (job_id, file_path).
        $main->exec('CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_files_job_media
            ON job_files(job_id, media_file_id) WHERE media_file_id > 0');
        $main->exec('CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_files_job_path
            ON job_files(job_id, file_path) WHERE media_file_id = 0 AND file_path IS NOT NULL');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_files_job
            ON job_files(job_id)');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_files_media
            ON job_files(media_file_id)');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_files_group
            ON job_files(job_id, data_group_id) WHERE data_group_id IS NOT NULL');
        // A purge finds the rows that produced a purged file. Only a run that made a new file
        // sets the column.
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_files_new_media
            ON job_files(new_media_file_id) WHERE new_media_file_id IS NOT NULL');

        // A job's grouped result data. A row with a `seq` is a unit row of a run that reports by
        // season or title, and the other columns after `created_at` belong to it: `seq` is its
        // place in the run, `state` its worst file's state as a ReportUnitState code, `counts_json`
        // how many of its files are in each task monitor tab, and `report_json` the task's
        // FileReport for the whole unit. A plain group leaves them NULL. See R115ReportUnitRows.
        $main->exec("CREATE TABLE IF NOT EXISTS \"runtime\".\"job_data_groups\" (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id      INTEGER NOT NULL,
                group_key   TEXT    NOT NULL,
                group_label TEXT,
                data_json   TEXT    NOT NULL DEFAULT '{}',
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                seq         INTEGER,
                state       INTEGER,
                counts_json TEXT,
                report_json TEXT
            )");
        $main->exec('CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_data_groups_job_key
            ON job_data_groups(job_id, group_key)');
        foreach (self::reportUnitIndexStatements() as $sql) {
            /* sql-identifier: reportUnitIndexStatements() returns only literal DDL */
            $main->exec($sql);
        }
        foreach (self::groupListItemStatements() as $sql) {
            /* sql-identifier: groupListItemStatements() returns only literal DDL */
            $main->exec($sql);
        }

        // The curated event history. See docs/LOGGING.md "Events".
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."events" (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at   TEXT    NOT NULL,
                last_at      TEXT    NOT NULL,
                level        TEXT    NOT NULL,
                kind         TEXT    NOT NULL,
                message      TEXT    NOT NULL,
                origin       TEXT,
                source_tag   TEXT    NOT NULL,
                pid          INTEGER NOT NULL,
                job_id       INTEGER,
                repeat_count INTEGER NOT NULL DEFAULT 1,
                match_key    TEXT    NOT NULL
            )');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_events_kind ON events(kind, id)');
        // The coalescing lookup finds the newest row of the same identity still inside the window.
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_events_match ON events(kind, match_key, last_at)');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_events_level ON events(level, id)');
        // The retention prune in EventRepository::pruneOlderThan() deletes by latest occurrence.
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_events_last_at ON events(last_at)');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_events_job ON events(job_id) WHERE job_id IS NOT NULL');

        // The background reachability transition ledger. Losing it makes the monitor establish
        // a fresh baseline. The fingerprint is a one-way hash of the endpoint and credential
        // identity, so a reconfigured connection starts clean and no API key is stored here.
        // `failure_message` is the latest failed probe's message, and NULL after a success, and
        // `last_answered_at` is the latest probe that passed, NULL while none has.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."connection_health_states" (
                connection_config_key TEXT PRIMARY KEY,
                fingerprint          TEXT    NOT NULL,
                status               TEXT    NOT NULL,
                consecutive_failures INTEGER NOT NULL DEFAULT 0,
                last_checked_at      TEXT    NOT NULL,
                state_changed_at     TEXT,
                failure_message      TEXT,
                last_answered_at     TEXT
            )');
        foreach (self::connectionOutageStatements() as $sql) {
            /* sql-identifier: connectionOutageStatements() returns only literal DDL */
            $main->exec($sql);
        }

        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."cache_library_statistics" (
                library_id INTEGER PRIMARY KEY,
                payload_json TEXT NOT NULL
            )');

        // What the last scan could not open, behind the unreadable-library-path row on
        // Settings, Status. It is a record rather than a live probe, because a `stat()` on a
        // vanished NFS mount would hang the status page. first_seen_at survives the scans that
        // still cannot read the path, so a row says how long that has been true.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."scan_unreadable_paths" (
                path          TEXT PRIMARY KEY,
                first_seen_at TEXT NOT NULL,
                last_seen_at  TEXT NOT NULL
            )');

        // The files a scan could not stat, with what `lstat()` said about each, so a dangling
        // link warns once and again only when it changes. A scan of a folder forgets the rows
        // under it that it did not report.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."scan_unreadable_files" (
                path          TEXT PRIMARY KEY,
                signature     TEXT NOT NULL,
                first_seen_at TEXT NOT NULL
            ) WITHOUT ROWID');

        // The media-server connections whose last full sync matched no file, behind the
        // media-server row on Settings, Status. The sync writes it because the comparison needs
        // the server's library list, which a health check may not fetch.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_unmatched_syncs" (
                connection_config_key TEXT PRIMARY KEY,
                first_seen_at         TEXT NOT NULL,
                last_seen_at          TEXT NOT NULL
            )');

        // The libraries a scan has settled with each media server, each with when. A library
        // with live files and no row for a server that serves it was never settled with that
        // server, because its first fill was interrupted or the server came later, and the next
        // scan reads all of it from that server. A scan that changes a settled library stamps
        // open_since and clears it at its settle. A stamp is left behind when the scan died, and
        // also by a scan of selected folders that ended well, because such a scan closes no
        // record of a library that reaches outside those folders (MediaServerScanFill::closes()).
        // Either way a later scan reads the files added since filled_at, and a scan of the whole
        // library closes the record. The media manager table
        // records which libraries each media manager has been asked about. A fresh runtime.db
        // over an existing library records a pair as filled when the connection holds a title of
        // the library, as the upgrade to version 52 does, so losing runtime.db never makes a
        // plain scan read every library again.
        $serverFillsExisted = (int) $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'mediaserver_library_fills'") > 0;
        $managerFillsExisted = (int) $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'mediamanager_library_fills'") > 0;
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_library_fills" (
                library_id    INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                filled_at     TEXT    NOT NULL,
                open_since    TEXT,
                PRIMARY KEY (library_id, connection_id)
            ) WITHOUT ROWID');
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediamanager_library_fills" (
                library_id    INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                filled_at     TEXT    NOT NULL,
                PRIMARY KEY (library_id, connection_id)
            ) WITHOUT ROWID');
        $mainReady = (int) $main->querySingle("SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table'
            AND name IN ('libraries', 'library_paths', 'library_path_media_servers', 'connections', 'media_titles', 'mediaserver_titles', 'mediamanager_titles')") === 7;
        if (!$serverFillsExisted && $mainReady) {
            /* sql-identifier: LibraryFillSeeds returns only literal SQL */
            $main->exec(LibraryFillSeeds::mediaServers());
        }
        if (!$managerFillsExisted && $mainReady) {
            /* sql-identifier: LibraryFillSeeds returns only literal SQL */
            $main->exec(LibraryFillSeeds::mediaManagers());
        }

        foreach (self::mediaServerTitleAbsenceStatements() as $sql) {
            /* sql-identifier: mediaServerTitleAbsenceStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::mediaServerFileAbsenceStatements() as $sql) {
            /* sql-identifier: mediaServerFileAbsenceStatements() returns only literal DDL */
            $main->exec($sql);
        }

        // What the last write probe saw in each directory the app writes into, behind the
        // app-directory writability row on Settings, Status. It is a record rather than a live
        // check, because a probe is a write and its readers run on the request path. It keeps
        // one row per directory and no history.
        $main->exec("CREATE TABLE IF NOT EXISTS \"runtime\".\"directory_write_probes\" (
                path      TEXT NOT NULL PRIMARY KEY,
                kind      TEXT NOT NULL,
                status    TEXT NOT NULL,
                detail    TEXT NOT NULL DEFAULT '',
                probed_at TEXT NOT NULL,
                probed_by TEXT NOT NULL
            )");

        // The media-output temp files handed out and not yet consumed, the ledger behind the
        // temp sweeper. `pid` is what the sweeper checks for liveness and `created_at` keeps it
        // from deleting a running task's work. {@see \App\Core\Files\TempFileRegistry} says why
        // a row is a hint rather than the authority.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."temp_files" (
                path          TEXT PRIMARY KEY,
                source_path   TEXT NOT NULL,
                process_token TEXT NOT NULL,
                pid           INTEGER NOT NULL,
                created_at    TEXT NOT NULL
            )');
        $main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_temp_files_created
            ON temp_files(created_at)');

        // Every task's key, handle, label and category, so a query over `jobs` can read a
        // label. {@see \App\Tasks\Execution\TaskCatalogTable} rewrites it from the registry
        // when the web kernel and the task worker boot.
        $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."tasks" (
                task_key TEXT PRIMARY KEY,
                handle   TEXT NOT NULL,
                label    TEXT NOT NULL,
                category TEXT NOT NULL
            ) WITHOUT ROWID');

        foreach (self::triggerReceiptStatements() as $sql) {
            /* sql-identifier: triggerReceiptStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::triggerRefusalStatements() as $sql) {
            /* sql-identifier: triggerRefusalStatements() returns only literal DDL */
            $main->exec($sql);
        }



        foreach (self::subtitleContentFactStatements() as $sql) {
            /* sql-identifier: subtitleContentFactStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::subtitleTimingComparisonStatements() as $sql) {
            /* sql-identifier: subtitleTimingComparisonStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::subtitleManagerRequestStatements() as $sql) {
            /* sql-identifier: subtitleManagerRequestStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::mediaServerFillTryStatements() as $sql) {
            /* sql-identifier: mediaServerFillTryStatements() returns only literal DDL */
            $main->exec($sql);
        }


        foreach (self::subtitleDownloadAskStatements() as $sql) {
            /* sql-identifier: subtitleDownloadAskStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::subtitleDownloadAwayStatements() as $sql) {
            /* sql-identifier: subtitleDownloadAwayStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::episodeOrderReadStatements() as $sql) {
            /* sql-identifier: episodeOrderReadStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::orderFollowUpStatements() as $sql) {
            /* sql-identifier: orderFollowUpStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::sameShowCheckStatements() as $sql) {
            /* sql-identifier: sameShowCheckStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::plexmatchNoLineStatements() as $sql) {
            /* sql-identifier: plexmatchNoLineStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::plexProviderRequestStatements() as $sql) {
            /* sql-identifier: plexProviderRequestStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::plexProviderCallerStatements() as $sql) {
            /* sql-identifier: plexProviderCallerStatements() returns only literal DDL */
            $main->exec($sql);
        }


        foreach (self::providerLaneStateStatements() as $sql) {
            /* sql-identifier: providerLaneStateStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::titleFolderEvidenceStatements() as $sql) {
            /* sql-identifier: titleFolderEvidenceStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::followedLinkStatements() as $sql) {
            /* sql-identifier: followedLinkStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::mountPointStatements() as $sql) {
            /* sql-identifier: mountPointStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::watchScopeStatements() as $sql) {
            /* sql-identifier: watchScopeStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::metadataProviderTokenStatements() as $sql) {
            /* sql-identifier: metadataProviderTokenStatements() returns only literal DDL */
            $main->exec($sql);
        }



        foreach (self::mediaManagerRescanHoldStatements() as $sql) {
            /* sql-identifier: mediaManagerRescanHoldStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::connectionChangeCursorStatements() as $sql) {
            /* sql-identifier: connectionChangeCursorStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::metadataProviderPassStatements() as $sql) {
            /* sql-identifier: metadataProviderPassStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::matcherCalibrationStatements() as $sql) {
            /* sql-identifier: matcherCalibrationStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::metadataProviderMatchStatements() as $sql) {
            /* sql-identifier: metadataProviderMatchStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::metadataProviderConversionAbsenceStatements() as $sql) {
            /* sql-identifier: metadataProviderConversionAbsenceStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::apiIdempotencyKeyStatements() as $sql) {
            /* sql-identifier: apiIdempotencyKeyStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::notificationStatements() as $sql) {
            /* sql-identifier: notificationStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::trackEditLeftStateStatements() as $sql) {
            /* sql-identifier: trackEditLeftStateStatements() returns only literal DDL */
            $main->exec($sql);
        }


        foreach (self::sharedCountStatements() as $sql) {
            /* sql-identifier: sharedCountStatements() returns only literal DDL */
            $main->exec($sql);
        }


        foreach (self::keptFolderViewStatements() as $sql) {
            /* sql-identifier: keptFolderViewStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::sharedTitleSetStatements() as $sql) {
            /* sql-identifier: sharedTitleSetStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::keptFolderViewReadStatements() as $sql) {
            /* sql-identifier: keptFolderViewReadStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::keptFlatOrderStatements() as $sql) {
            /* sql-identifier: keptFlatOrderStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::mediaManagerReadPaceStatements() as $sql) {
            /* sql-identifier: mediaManagerReadPaceStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::titleTagChangeStatements() as $sql) {
            /* sql-identifier: titleTagChangeStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::sharedQuerySetStatements() as $sql) {
            /* sql-identifier: sharedQuerySetStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::newSubtitleAlertStatements() as $sql) {
            /* sql-identifier: newSubtitleAlertStatements() returns only literal DDL */
            $main->exec($sql);
        }

        foreach (self::speechProfileCacheStatements() as $sql) {
            /* sql-identifier: speechProfileCacheStatements() returns only literal DDL */
            $main->exec($sql);
        }
        foreach (self::speechCheckStatements() as $sql) {
            /* sql-identifier: speechCheckStatements() returns only literal DDL */
            $main->exec($sql);
        }
        foreach (self::waveformStatements() as $sql) {
            /* sql-identifier: waveformStatements() returns only literal DDL */
            $main->exec($sql);
        }
        foreach (self::ocrReadingStatements() as $sql) {
            /* sql-identifier: ocrReadingStatements() returns only literal DDL */
            $main->exec($sql);
        }

        // After every table it watches, because a trigger needs its table. See R85TableChangeCounts
        // and R86OwedReadCountsWithoutOldPlexRequests.
        foreach (TableChangeCounts::statements(TableChangeCounts::RUNTIME, 'runtime') as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from its own constants */
            $main->exec($sql);
        }
    }

    /**
     * `runtime.notification_deliveries`, one row per event and target with the body sent,
     * and `runtime.notification_seen_health_issues`, the issues the health detector last saw.
     *
     * A delivery's `state` is a {@see \App\Notifications\NotificationDeliveryState}, and its
     * random `message_id` is the `webhook-id` a receiver reads, the same on every retry.
     * `body_json` is the envelope rendered at flush, so a retry sends the same bytes. A sender
     * claims a row before it sends it, and the claim's token, pid and time are `claim_token`,
     * `claimed_pid` and `claimed_at`. `failing_since` is when the target's attempts began to
     * fail, which the target failing warning reads. {@see \App\Notifications\NotificationDeliveryRepository}
     * and {@see \App\Notifications\NotificationSeenHealthIssueRepository} own them.
     *
     * @return list<string>
     */
    public static function notificationStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS \"runtime\".\"notification_deliveries\" (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id        TEXT    NOT NULL,
                event_kind      TEXT    NOT NULL,
                target_id       INTEGER NOT NULL,
                body_json       TEXT    NOT NULL,
                state           TEXT    NOT NULL DEFAULT 'pending',
                attempts        INTEGER NOT NULL DEFAULT 0,
                next_attempt_at TEXT,
                last_status     INTEGER,
                last_error      TEXT,
                duration_ms     INTEGER,
                created_at      TEXT    NOT NULL,
                finished_at     TEXT,
                claimed_pid     INTEGER,
                claim_token     TEXT,
                claimed_at      TEXT,
                message_id      TEXT,
                failing_since   TEXT,
                UNIQUE (event_id, target_id)
            )",
            // The sender's earliest due delivery and the count of pending rows per target.
            'CREATE INDEX IF NOT EXISTS runtime.idx_notification_deliveries_due
                ON notification_deliveries(state, next_attempt_at)',
            // A target's delivery log, newest first, and its deliveries in order.
            'CREATE INDEX IF NOT EXISTS runtime.idx_notification_deliveries_target
                ON notification_deliveries(target_id, id)',
            'CREATE TABLE IF NOT EXISTS "runtime"."notification_seen_health_issues" (
                issue_key   TEXT PRIMARY KEY,
                fingerprint TEXT NOT NULL,
                seen_at     TEXT NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.api_idempotency_keys`, one row per `Idempotency-Key` a v1 caller sent, with the
     * answer it was given. `status` is null while the first request still runs.
     * {@see \App\Web\Api\V1\Idempotency\IdempotencyStore} owns it.
     *
     * @return list<string>
     */
    public static function apiIdempotencyKeyStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."api_idempotency_keys" (
                caller          TEXT    NOT NULL,
                idempotency_key TEXT    NOT NULL,
                fingerprint     TEXT    NOT NULL,
                created_at      INTEGER NOT NULL,
                status          INTEGER,
                headers_json    TEXT,
                body            TEXT,
                PRIMARY KEY (caller, idempotency_key)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS runtime.idx_api_idempotency_keys_created ON api_idempotency_keys(created_at)',
        ];
    }

    /**
     * `runtime.scan_followed_links`, one row per linked folder a scan entered, with the target
     * the filesystem resolved it to. {@see \App\Library\Scanner\FollowedLinkRecord} owns it.
     *
     * @return list<string>
     */
    public static function followedLinkStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."scan_followed_links" (
                link_path     TEXT PRIMARY KEY,
                target_path   TEXT NOT NULL,
                first_seen_at TEXT NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.scan_mount_points`, one row per mount a scan saw inside a library path, with the
     * filesystem type and source the mount table named. {@see \App\Library\Scanner\MountPointRecord}
     * owns it.
     *
     * @return list<string>
     */
    public static function mountPointStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."scan_mount_points" (
                mount_point   TEXT PRIMARY KEY,
                filesystem    TEXT NOT NULL,
                source        TEXT NOT NULL,
                first_seen_at TEXT NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.mediaserver_title_absences`, the titles a media server has answered it does not
     * hold: two of its library scans, or the age limit, passed without it listing a waiting file.
     * Name matching takes the row as that server's answer, and a later listing of the title
     * deletes it.
     *
     * @return list<string>
     */
    public static function mediaServerTitleAbsenceStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_title_absences" (
                connection_id  INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                answered_at    TEXT    NOT NULL,
                PRIMARY KEY (connection_id, media_title_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.mediaserver_file_absences`, the files a proven filtered walk of a Jellyfin or Emby
     * library found without an item, when the walk started after Tabularr tracked the file and
     * read from a watermark the file was written after. Such a walk proves the server had not
     * scanned the file, and every proven walk since lists what the server saves, so the check of
     * the files tracked since the last full walk leaves the file out until the server lists it.
     * `read_from` is the watermark that walk read from, a Unix time in the server's clock, and a
     * file whose modified time is no longer past it by the clock margin counts again. A row goes
     * when the server lists the file or the file is no longer live, and losing the table costs one
     * full walk of the library.
     *
     * @return list<string>
     */
    public static function mediaServerFileAbsenceStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_file_absences" (
                connection_id INTEGER NOT NULL,
                media_file_id INTEGER NOT NULL,
                read_from     INTEGER NOT NULL,
                proven_at     TEXT    NOT NULL,
                PRIMARY KEY (connection_id, media_file_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.metadataprovider_owed_fetches`, one row per title and metadata provider
     * connection that still owes the title an answer. A source gave the title an id after its
     * last fetch, or a scan found the title and the connection did not answer for it. That
     * connection's answer deletes the row. `failures` counts the fetches the provider answered
     * with a failure, and `next_try_at` holds the row back until its next try. `credits` is 1
     * when the title lost the cast that kept its last fetch from asking for credits, so the
     * next pass fetches it with credits even when its stored answer is current.
     *
     * Only the runtime steps before R121 create it, and R121OwedWorkFromRuntime moves its rows into
     * the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function metadataProviderOwedFetchStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_owed_fetches" (
                connection_id  INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                owed_at        TEXT    NOT NULL,
                failures       INTEGER NOT NULL DEFAULT 0,
                next_try_at    TEXT,
                credits        INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (connection_id, media_title_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.mediamanager_owed_reads`, one row per title folder whose file set a scan changed
     * and whose media manager has not yet listed every live media file of it. The walk writes
     * the row before the title is read, and a read that answers for the title deletes it. A
     * read that does not counts in `reads` and holds the row back until `next_read_at`. The
     * rescan columns record when the app asked the media manager to rescan the folder and
     * when a rescan finished.
     *
     * Only the runtime steps before R125 create it, and R125OwedWorkFromRuntimeIntoTheLedger moves its
     * rows into the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function mediaManagerOwedReadStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediamanager_owed_reads" (
                title_path      TEXT    PRIMARY KEY,
                owed_at         TEXT    NOT NULL,
                reads           INTEGER NOT NULL DEFAULT 0,
                read_at         TEXT,
                next_read_at    TEXT,
                rescan_asked_at TEXT,
                rescanned_at    TEXT
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.mediamanager_rescan_holds`, one row per title folder whose rescan a file in use
     * holds back and per set of connections the rescan asks. `held_since` is when the title was
     * first held, NULL once the hold ended.
     *
     * `runtime.mediamanager_rescan_hold_runs` has the runs that hold such a title or wait to look
     * at it again. `job_created_at` tells the run from a job that took its id after a restore, and
     * `held_at` is when the run last held the title or was asked to. `answer` is 0 while the run
     * still has the rescan to send, 1 while another run sends it at the limit, and 2 once that
     * was sent.
     *
     * @return list<string>
     */
    public static function mediaManagerRescanHoldStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediamanager_rescan_holds" (
                title_path TEXT NOT NULL,
                asks       TEXT NOT NULL,
                held_since TEXT,
                PRIMARY KEY (title_path, asks)
            ) WITHOUT ROWID',
            'CREATE TABLE IF NOT EXISTS "runtime"."mediamanager_rescan_hold_runs" (
                title_path     TEXT    NOT NULL,
                asks           TEXT    NOT NULL,
                job_id         INTEGER NOT NULL,
                job_created_at TEXT    NOT NULL,
                held_at        TEXT    NOT NULL,
                answer         INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (title_path, asks, job_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.connection_change_cursors`, one row per connection that Get Recent Changes from Managers and Servers has read.
     * `since` is the newest change it took in, in the service's own clock as Unix seconds, and
     * `seen_json` lists the keys of the changes it took in at or after `since` minus the overlap,
     * so a repeat inside the overlap counts once. `state_json` holds what the adapter keeps
     * between reads, such as each Plex section's stamps.
     *
     * @return list<string>
     */
    public static function connectionChangeCursorStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS \"runtime\".\"connection_change_cursors\" (
                connection_config_key TEXT    PRIMARY KEY,
                since          INTEGER NOT NULL,
                seen_json      TEXT    NOT NULL DEFAULT '[]',
                state_json     TEXT    NOT NULL DEFAULT '{}',
                read_at        TEXT    NOT NULL
            ) WITHOUT ROWID",
        ];
    }

    /**
     * `runtime.metadataprovider_tokens`, the login token a metadata provider issued for one key,
     * so a process reuses it until it expires rather than logging in again. A row is keyed by the
     * provider type and a hash of the key, never the key itself, so a changed key logs in anew.
     *
     * @return list<string>
     */
    public static function metadataProviderTokenStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_tokens" (
                service    TEXT NOT NULL,
                key_hash   TEXT NOT NULL,
                token      TEXT NOT NULL,
                issued_at  TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                PRIMARY KEY (service, key_hash)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.metadataprovider_passes`, one row per metadata provider connection with how its
     * last pass ended, the answers it got and how many were 429. `fingerprint` is the
     * connection's {@see \App\Connections\Registry\ConnectionHealthLedger::fingerprint()} at
     * that pass. {@see \App\MetadataProvider\Repositories\MetadataProviderPassRepository}
     * owns it.
     *
     * @return list<string>
     */
    public static function metadataProviderPassStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_passes" (
                connection_id     INTEGER PRIMARY KEY,
                fingerprint       TEXT    NOT NULL,
                ended_at          TEXT    NOT NULL,
                outcome_kind      TEXT    NOT NULL,
                answers           INTEGER NOT NULL,
                throttled_answers INTEGER NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * The matcher's state per title and metadata provider connection.
     *
     * `runtime.metadataprovider_match_attempts` holds the last attempt: the hash of what it
     * searched and scored by, its {@see \App\MetadataProvider\Models\MetadataProviderMatchState}
     * and the accepted id and score. `runtime.metadataprovider_match_candidates` holds the
     * candidates of a title waiting in Metadata Matches, best first, each with what it was scored
     * on in `facts_json`.
     * {@see \App\MetadataProvider\Repositories\MetadataProviderMatchRepository} owns both.
     *
     * @return list<string>
     */
    public static function metadataProviderMatchStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_match_attempts" (
                connection_id  INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                inputs_hash    TEXT    NOT NULL,
                state          TEXT    NOT NULL,
                provider_id    TEXT    NOT NULL,
                score          REAL,
                attempted_at   TEXT    NOT NULL,
                PRIMARY KEY (connection_id, media_title_id)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_metadataprovider_match_attempts_state"
                ON "metadataprovider_match_attempts" (state, connection_id)',
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_match_candidates" (
                connection_id     INTEGER NOT NULL,
                media_title_id    INTEGER NOT NULL,
                rank              INTEGER NOT NULL,
                provider_id       TEXT    NOT NULL,
                title             TEXT    NOT NULL,
                original_title    TEXT    NOT NULL,
                year              INTEGER,
                original_language TEXT    NOT NULL,
                poster_path       TEXT    NOT NULL,
                overview          TEXT    NOT NULL,
                score             REAL    NOT NULL,
                signals_json      TEXT    NOT NULL,
                facts_json        TEXT    NOT NULL DEFAULT \'{}\',
                PRIMARY KEY (connection_id, media_title_id, rank)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.metadataprovider_conversion_absences`, each id of another scheme a provider
     * connection was asked to convert and answered that it holds no title under, keyed by
     * {@see \App\MetadataProvider\MetadataProviderAnchors::conversionKey()}.
     * {@see \App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository} owns it.
     *
     * @return list<string>
     */
    public static function metadataProviderConversionAbsenceStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_conversion_absences" (
                connection_id  INTEGER NOT NULL,
                conversion_key TEXT    NOT NULL,
                asked_at       TEXT    NOT NULL,
                PRIMARY KEY (connection_id, conversion_key)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * The developer-only matcher calibration's tables.
     *
     * `runtime.metadataprovider_calibration_answers` records each provider answer by request,
     * so a rescore sends no search. `runtime.metadataprovider_calibration_runs` holds one row per
     * run with its options and the summary its last scoring wrote, and
     * `runtime.metadataprovider_calibration_results` one row per title and name style. The
     * `App\MetadataProvider\Calibration` repositories own them.
     *
     * @return list<string>
     */
    public static function matcherCalibrationStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_calibration_answers" (
                provider    TEXT NOT NULL,
                request_key TEXT NOT NULL,
                answer_json TEXT NOT NULL,
                fetched_at  TEXT NOT NULL,
                PRIMARY KEY (provider, request_key)
            ) WITHOUT ROWID',
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_calibration_runs" (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                provider     TEXT NOT NULL,
                level        TEXT NOT NULL,
                scope        TEXT NOT NULL,
                styles_json  TEXT NOT NULL,
                job_id       INTEGER,
                state        TEXT NOT NULL,
                titles       INTEGER NOT NULL DEFAULT 0,
                sent         INTEGER NOT NULL DEFAULT 0,
                recorded     INTEGER NOT NULL DEFAULT 0,
                missing      INTEGER NOT NULL DEFAULT 0,
                started_at   TEXT NOT NULL,
                finished_at  TEXT,
                scored_at    TEXT,
                summary_json TEXT
            )',
            'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_calibration_results" (
                run_id           INTEGER NOT NULL,
                style            TEXT NOT NULL,
                media_title_id   INTEGER NOT NULL,
                kind             TEXT NOT NULL,
                library_path     TEXT NOT NULL,
                decade           INTEGER,
                language         TEXT NOT NULL,
                folder_name      TEXT NOT NULL,
                query_name       TEXT NOT NULL,
                query_year       INTEGER,
                truth_state      TEXT NOT NULL,
                truth_id         TEXT NOT NULL,
                moved_to         TEXT NOT NULL,
                named_json       TEXT NOT NULL,
                truth_title      TEXT NOT NULL,
                truth_year       INTEGER,
                source_answer    TEXT NOT NULL,
                source_answer_id TEXT NOT NULL,
                answered         INTEGER NOT NULL,
                without_year     INTEGER NOT NULL,
                candidate_count  INTEGER NOT NULL,
                top_id           TEXT NOT NULL,
                top_score        REAL NOT NULL,
                margin           REAL NOT NULL,
                truth_rank       INTEGER NOT NULL,
                signal_tops_json TEXT NOT NULL,
                candidates_json  TEXT NOT NULL,
                outcome          TEXT NOT NULL,
                query_form       TEXT NOT NULL,
                PRIMARY KEY (run_id, style, media_title_id)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_metadataprovider_calibration_results_outcome"
                ON "metadataprovider_calibration_results" (run_id, outcome, style, kind)',
        ];
    }

    /**
     * `runtime.watch_scope_paths`, one row per library path the watcher counted, with the
     * state its last fill gave it and the kernel's watch limit it was filled against.
     * {@see \App\Library\Watch\WatchScopeRecord} owns it.
     *
     * @return list<string>
     */
    public static function watchScopeStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."watch_scope_paths" (
                path        TEXT PRIMARY KEY,
                state       TEXT NOT NULL,
                directories INTEGER NOT NULL,
                complete    INTEGER NOT NULL,
                watch_limit INTEGER NOT NULL,
                measured_at TEXT NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.mediamanager_root_reads` and `runtime.scan_tagged_subfolders`, the facts
     * the title folder warning reads.
     *
     * A root read is one row per Sonarr, Radarr or Lidarr connection, with its root folders as
     * a JSON list of local paths, how many folders below a root it keeps a title, and the plural
     * its items take in a sentence. A tagged subfolder is a folder carrying an id tag inside a
     * title folder that carries none. {@see \App\Library\Libraries\TitleFolderEvidenceRepository}
     * owns both.
     *
     * @return list<string>
     */
    public static function titleFolderEvidenceStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediamanager_root_reads" (
                connection_config_key TEXT PRIMARY KEY,
                connection_name       TEXT NOT NULL,
                item_label            TEXT NOT NULL,
                title_depth           INTEGER NOT NULL,
                root_folders_json          TEXT NOT NULL,
                read_at               TEXT NOT NULL
            ) WITHOUT ROWID',
            'CREATE TABLE IF NOT EXISTS "runtime"."scan_tagged_subfolders" (
                subfolder_path TEXT PRIMARY KEY,
                noted_at       TEXT NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.trigger_receipts`, one row per request that resolved to a trigger.
     *
     * {@see \App\Tasks\Triggers\TriggerReceiptRepository} keeps the newest rows of each
     * trigger and deletes a trigger's rows with it. `job_id` names the queued job, and
     * `reason` says why a request was ignored, tested or rejected.
     *
     * @return list<string>
     */
    public static function triggerReceiptStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS \"runtime\".\"trigger_receipts\" (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                trigger_id  INTEGER NOT NULL,
                received_at TEXT    NOT NULL,
                event       TEXT,
                path_count  INTEGER NOT NULL DEFAULT 0,
                outcome     TEXT    NOT NULL CHECK (outcome IN ('queued', 'skipped', 'ignored', 'test', 'rejected')),
                reason      TEXT,
                job_id      INTEGER
            )",
            'CREATE INDEX IF NOT EXISTS runtime.idx_trigger_receipts_trigger ON trigger_receipts(trigger_id, id)',
        ];
    }

    /**
     * `runtime.trigger_refusals`, one row per trigger, so no caller can grow it.
     *
     * `refused_at` and `reason` are the newest request the API token check refused, which never
     * reaches the trigger and writes no receipt. `counted` is how many refused calls the health
     * list counts since the last accepted one, from `counted_since` to `counted_at`, and `cause`
     * is the newest one's. `warned_at` is when the count last reached the warning, which an
     * accepted call leaves. `accepted_address` is where the trigger last accepted a call from
     * outside the local network.
     *
     * @return list<string>
     */
    public static function triggerRefusalStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."trigger_refusals" (
                trigger_id       INTEGER PRIMARY KEY,
                refused_at       TEXT,
                reason           TEXT,
                counted          INTEGER NOT NULL DEFAULT 0,
                counted_since    TEXT,
                counted_at       TEXT,
                cause            TEXT,
                warned_at        TEXT,
                accepted_address TEXT
            )',
        ];
    }

    /**
     * `runtime.scan_watch_intake_reads`, when each running library scan read the queued watch
     * scans, written when a scan reads the queue. The task list leaves a watch scan changed
     * since out of the scan's line, as the take leaves it whole.
     *
     * Only the runtime steps before R121 create it, and R121OwedWorkFromRuntime moves its rows into
     * the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function scanWatchIntakeStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."scan_watch_intake_reads" (
                job_id  INTEGER PRIMARY KEY,
                read_at TEXT NOT NULL
            )',
        ];
    }

    /**
     * `runtime.scan_joins`, how many launches of each trigger source joined a queued scan,
     * written when a launch adds its folders to a scan of the same kind. The task list names the
     * sources from it. A finished job's rows are forgotten at the next join.
     *
     * Only the runtime steps before R121 create it, and R121OwedWorkFromRuntime moves its rows into
     * the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function scanJoinStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."scan_joins" (
                job_id   INTEGER NOT NULL,
                source   TEXT    NOT NULL,
                launches INTEGER NOT NULL,
                PRIMARY KEY (job_id, source)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.mediaserver_provider_requests`, one row per request Plex made of the metadata provider,
     * newest by `id`. It holds the time as a Unix time, the server's id and the name it gave, what
     * was asked by the app's own title id, season, and episode, the name Plex gave for a match, the
     * outcome, how many items were answered, the key of the Plex connection whose address the
     * request came from, or '' for any other caller, and the ID Plex asked by, which is the key of an
     * item without its signature or the GUID Plex sent with a match. `episodes_json` holds every episode
     * of a match for a file of more than one, as pairs of season and number, and `season` and
     * `episode` then hold the first. It never holds an address, a
     * token, or a body. Each insert keeps the newest rows of its caller up to a cap, so one caller
     * cannot push out another's, and Prune History and Logs deletes rows older than seven days.
     *
     * @return list<string>
     */
    public static function plexProviderRequestStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS \"runtime\".\"mediaserver_provider_requests\" (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                asked_at   INTEGER NOT NULL,
                server_id  TEXT    NOT NULL,
                server     TEXT    NOT NULL,
                kind       TEXT    NOT NULL,
                title_id   INTEGER,
                season     INTEGER,
                episode    INTEGER,
                asked_name TEXT,
                outcome    TEXT    NOT NULL,
                items      INTEGER NOT NULL DEFAULT 0,
                connection_key TEXT NOT NULL DEFAULT '',
                left_out_own_key INTEGER NOT NULL DEFAULT 0,
                asked_id   TEXT,
                episodes_json TEXT
            )",
            'CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_provider_requests_asked ON mediaserver_provider_requests(asked_at)',
            'CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_provider_requests_server ON mediaserver_provider_requests(server_id, id)',
            'CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_provider_requests_outcome ON mediaserver_provider_requests(outcome, id)',
        ];
    }

    /**
     * The index that keeps the rows of each caller of the Tabularr Metadata Provider apart, which
     * `connection_key` names: the key of the Plex connection whose address a request came from, or
     * '' for every other caller. It is its own list, because a step that runs
     * {@see plexProviderRequestStatements()} on a table made before the column exists would fail on
     * an index of a column it does not have yet.
     *
     * @return list<string>
     */
    public static function plexProviderCallerStatements(): array
    {
        return [
            'CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_provider_requests_connection ON mediaserver_provider_requests(connection_key, id)',
        ];
    }

    /**
     * `runtime.media_file_owed_track_listings`, the videos a scan noted for the New Subtitles
     * page whose MediaInfo it could not read, so their subtitle tracks are listed when a later
     * scan's gap fill reads it. `owed_at` is a database time.
     *
     * Only the runtime steps before R121 create it, and R121OwedWorkFromRuntime moves its rows into
     * the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function owedTrackListingStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."media_file_owed_track_listings" (
                media_file_id INTEGER PRIMARY KEY,
                owed_at       TEXT    NOT NULL
            )',
        ];
    }

    /**
     * `runtime.scan_provider_lane_states`, what a library scan's metadata provider lane keeps while
     * its process has ended to wait for the media managers and media servers, one row per scan run
     * and lane. `run_key` names the scan's lane folder, `owner_pid` and `owner_mark` the scanning
     * process, so a later scan deletes the rows of one that is gone, and `state_json` holds the
     * rounds, each connection's pass, and how far the lane read its inbox. The scan deletes its
     * rows when it ends, and a lost row costs the lane its rounds, never a title. See
     * docs/LIBRARY_SCAN_CONTRACT.md "A provider's lane".
     *
     * @return list<string>
     */
    public static function providerLaneStateStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS \"runtime\".\"scan_provider_lane_states\" (
                run_key    TEXT    NOT NULL,
                lane       TEXT    NOT NULL,
                owner_pid  INTEGER NOT NULL DEFAULT 0,
                owner_mark TEXT    NOT NULL DEFAULT '',
                state_json TEXT    NOT NULL,
                saved_at   TEXT    NOT NULL,
                PRIMARY KEY (run_key, lane)
            ) WITHOUT ROWID",
        ];
    }

    /**
     * `runtime.cache_subtitle_timing_comparisons`, what New Subtitles found when it compared a
     * subtitle's timing with a track inside its video, kept by the subtitle's key in the
     * store of checks and the video's file. `video_stamp` is the video's size and modified time
     * as the library holds them, so a replaced video is compared again, and a row whose
     * `rules_key` is not the comparison's current key is compared again too.
     * `status` is `found`, `unsure`, or `no_reference`, `speed` a Basic Sync speed, `method` `text` or
     * `timing` or empty, and `compared_at` a Unix time. `spoken_lines` is the subtitle's spoken
     * lines, each text once, `track_lines` the most of a track inside the video in its
     * language, each -1 when not counted, and `line_gaps` a JSON list of the stretches without
     * lines where that track has many, each `[from_ms, to_ms, lines]`, or empty.
     *
     * @return list<string>
     */
    public static function subtitleTimingComparisonStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_subtitle_timing_comparisons" (
                subtitle_key    TEXT    NOT NULL,
                video_file_id   INTEGER NOT NULL,
                video_stamp     TEXT    NOT NULL,
                rules_key       TEXT    NOT NULL,
                status          TEXT    NOT NULL,
                reference_name  TEXT    NOT NULL,
                reference_key   TEXT    NOT NULL,
                method          TEXT    NOT NULL,
                offset_ms       INTEGER NOT NULL,
                speed           TEXT    NOT NULL,
                agreeing        INTEGER NOT NULL,
                subject_lines   INTEGER NOT NULL,
                reference_lines INTEGER NOT NULL,
                confidence      REAL    NOT NULL,
                compared_at     INTEGER NOT NULL,
                spoken_lines    INTEGER NOT NULL DEFAULT -1,
                track_lines     INTEGER NOT NULL DEFAULT -1,
                line_gaps       TEXT    NOT NULL DEFAULT \'\',
                PRIMARY KEY (subtitle_key, video_file_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.scan_owed_title_reads`, the titles Read Missing MediaInfo changed after the scan
     * that found them, one row per title folder with the `FileTypeService` category of the files
     * that changed it, null when files of more than one category did, and when it was written.
     * The next Library Scan over a title enters it in its changed-title ledger and removes the
     * row once it finished.
     *
     * Only the runtime steps before R121 create it, and R121OwedWorkFromRuntime moves its rows into
     * the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function scanOwedTitleReadStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."scan_owed_title_reads" (
                title_path    TEXT NOT NULL PRIMARY KEY,
                file_category TEXT,
                owed_at       TEXT NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.media_subtitle_download_asks`, the New Subtitles rows an open page drew without a
     * stored read of the subtitle manager's history, one row per New Subtitles row with the time
     * the background reads it, which is when the page asked. The background reads these before the
     * other subtitles that have no read yet, so the page a person looks at fills first, and removes
     * each row once a pass stored a read. A pass that no subtitle manager answered moves its rows'
     * time five minutes ahead instead, so the page says when Tabularr asks again.
     *
     * @return list<string>
     */
    public static function subtitleDownloadAskStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."media_subtitle_download_asks" (
                new_subtitle_id INTEGER NOT NULL PRIMARY KEY,
                asked_at        TEXT    NOT NULL
            )',
        ];
    }

    /**
     * `runtime.media_subtitle_download_failures`, which holds one row with the UTC time of the last pass
     * of the background that no subtitle manager answered, so it stored nothing, and no row once a
     * pass stores a read. For five minutes after that time the background reads only the rows a
     * page asks for, as the asks beside it say, and the row keeps those minutes across a restart of
     * the background runner. A lost row costs one pass against a subtitle manager that is away.
     *
     * @return list<string>
     */
    public static function subtitleDownloadAwayStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."media_subtitle_download_failures" (
                id          INTEGER NOT NULL PRIMARY KEY CHECK (id = 1),
                failed_at   TEXT    NOT NULL
            )',
        ];
    }

    /**
     * `runtime.mediaserver_library_fill_tries`, the scans whose media server pass read no server
     * library over a library's folders while that server's first fill of the library was open,
     * one row per library and server, with how many scans did and when the last one did. A row
     * keeps the fill open until {@see \App\Config\SettingsRegistry::MEDIASERVER_EMPTY_FILL_RETRIES}
     * more scans read nothing, and is removed once a scan reads the library or the fill closes.
     *
     * @return list<string>
     */
    public static function mediaServerFillTryStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_library_fill_tries" (
                library_id    INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                tries         INTEGER NOT NULL,
                last_tried_at TEXT    NOT NULL,
                PRIMARY KEY (library_id, connection_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.media_subtitle_requests`, the requests the New Subtitles page sends a subtitle
     * manager for one of its rows: `reject` is Delete and Blacklist and `resync` is Ask Bazarr to
     * Sync. `state` is `waiting` while a task sends the request and waits for the answer, and
     * `done` or `failed` once it ended, with `message` saying what happened in a whole sentence.
     * A sync that ended keeps the subtitle as it was before it in `before_text`, gzip-compressed,
     * which the row's Compare shows beside the file as it is, and `offset_ms` and `speed`, what
     * Tabularr measured the sync to have moved, as Basic Sync names it. Times are Unix times, and
     * a request is kept {@see \App\Config\SettingsRegistry::SUBTITLE_MANAGER_REQUEST_KEEP_DAYS} days.
     *
     * @return list<string>
     */
    public static function subtitleManagerRequestStatements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS "runtime"."media_subtitle_requests" (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                new_subtitle_id INTEGER NOT NULL,
                media_file_id   INTEGER NOT NULL,
                action          TEXT    NOT NULL CHECK (action IN ('reject', 'resync')),
                state           TEXT    NOT NULL CHECK (state IN ('waiting', 'done', 'failed')),
                asked_at        INTEGER NOT NULL,
                ended_at        INTEGER,
                message         TEXT    NOT NULL DEFAULT '',
                offset_ms       INTEGER,
                speed           TEXT,
                before_text     BLOB,
                extension       TEXT    NOT NULL DEFAULT ''
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_media_subtitle_requests_row" ON "media_subtitle_requests"(new_subtitle_id, id)',
        ];
    }

    /**
     * `runtime.cache_subtitle_content_facts`, what Tabularr read once from each subtitle's
     * content for the New Subtitles page, kept by the hash of the whole content: the cues' count,
     * the first start and the last end, how many cues the cleaner would remove, and the language
     * the text reads as. A row whose `rules_key` is not the reader's current key is read again.
     * `read_at` is a Unix time.
     *
     * The `language` columns hold a `LanguageDetection`: the uppercase two-letter code the text
     * most likely reads as, how sure that is from 0 to 1, the runner-up and its share of the
     * leader's score, and the `LanguageEvidence` behind the confidence. `language_evidence` is
     * empty for a subtitle whose text was not read, such as an image subtitle.
     *
     * `findings_json` holds what each `SubtitleContentCheck` found, as a list of objects with the
     * check's value in `check`, the cues it found in `count`, and one cue's text in `example`.
     *
     * @return list<string>
     */
    public static function subtitleContentFactStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_subtitle_content_facts" (
                content_hash             TEXT    PRIMARY KEY,
                rules_key                TEXT    NOT NULL,
                cue_count                INTEGER NOT NULL,
                first_start_ms           INTEGER,
                last_end_ms              INTEGER,
                clean_removals           INTEGER,
                clean_note               TEXT    NOT NULL,
                unreadable               TEXT    NOT NULL,
                read_at                  INTEGER NOT NULL,
                language                 TEXT,
                language_confidence      REAL,
                language_runner_up       TEXT,
                language_runner_up_ratio REAL,
                language_evidence        TEXT,
                findings_json            TEXT
            ) WITHOUT ROWID',
        ];
    }

    /**
     * What the Set Episode Order in Media Servers dialog read from Plex, kept so a later open shows it without
     * asking again. Tabularr can lose all of it, because a series without a kept read is read again.
     *
     * `runtime.mediaserver_order_reads` holds one row per series and Plex connection: the server's own
     * id, the shows in each library and their episodes as JSON, the summary the dialog counts its
     * filters from for each order it was read in, and a fingerprint of what the server answers cheaply for the shows, which the
     * dialog compares to see whether the series changed. `runtime.mediaserver_order_listings` holds the
     * episodes Plex's metadata service lists for a show in an order. Times are Unix times, and a
     * listing counts only when it was read with or after its series.
     *
     * @return list<string>
     */
    public static function episodeOrderReadStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_order_reads" (
                connection_id  INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                server_id      TEXT    NOT NULL,
                fingerprint    TEXT    NOT NULL,
                remote_ids     TEXT    NOT NULL,
                read_at        INTEGER NOT NULL,
                shows_json     TEXT    NOT NULL,
                episodes_json  TEXT    NOT NULL,
                summaries_json TEXT    NOT NULL DEFAULT \'{}\',
                PRIMARY KEY (connection_id, media_title_id)
            )',
            'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_order_listings" (
                connection_id INTEGER NOT NULL,
                metadata_id   TEXT    NOT NULL,
                order_id      TEXT    NOT NULL,
                read_at       INTEGER NOT NULL,
                episodes_json TEXT    NOT NULL,
                PRIMARY KEY (connection_id, metadata_id, order_id)
            )',
        ];
    }

    /**
     * `runtime.mediaserver_same_show_checks` holds, for each Plex item whose new GUID a sync held back,
     * what the sync's check of Plex's list of its order found: that the GUID names another show, or
     * that the check failed. The row keeps the GUID and, in `ids`, the item's TMDB, TheTVDB, and IMDb
     * IDs and a digest of the series' episode IDs that the answer rests on, so a later sync reads the
     * list again only where one of them changed or the row is old, see
     * {@see \App\MediaServer\EpisodeOrders\SameShowCheck}. Losing a row costs one read of the list at
     * the next sync.
     *
     * @return list<string>
     */
    public static function sameShowCheckStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_same_show_checks" (
                connection_id INTEGER NOT NULL,
                remote_id     TEXT    NOT NULL,
                guid          TEXT    NOT NULL,
                ids           TEXT    NOT NULL,
                answer        TEXT    NOT NULL,
                checked_at    TEXT    NOT NULL,
                PRIMARY KEY (connection_id, remote_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.mediaserver_order_follow_ups` holds one row for each series whose order Set Episode
     * Order set while the server still showed some of its files as before: the server's own id, the
     * show's GUID, the files that wait, each with the episode the server's list of the order gives it,
     * and whether two reads in a row found the same files waiting, as one JSON object, and the rest of
     * the series' outcome, which Finish Media Server Reads keeps when it reads the series again at the
     * times of {@see \App\Config\SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS}.
     * Losing a row loses only that last check, because the series' other reads still follow it.
     *
     * @return list<string>
     */
    public static function orderFollowUpStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_order_follow_ups" (
                connection_id  INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                server_id      TEXT    NOT NULL,
                guid           TEXT    NOT NULL,
                set_at         TEXT    NOT NULL,
                reads          INTEGER NOT NULL DEFAULT 0,
                next_read_at   TEXT    NOT NULL,
                waiting_json   TEXT    NOT NULL,
                outcome_rest   TEXT    NOT NULL DEFAULT \'\',
                outcome_kind   TEXT    NOT NULL DEFAULT \'\',
                PRIMARY KEY (connection_id, media_title_id)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_order_follow_ups_next ON mediaserver_order_follow_ups(next_read_at)',
        ];
    }

    /**
     * The indexes over the unit rows of a run that reports by season or title: two over
     * `job_data_groups` for the task monitor's chips and pages, and one over the files of each unit
     * in `job_listed_files`. Each is partial, so a run that reports by file adds nothing to them.
     *
     * @return list<string>
     */
    public static function reportUnitIndexStatements(): array
    {
        return [
            // The task monitor pages, counts and filters a run's units by state in their order,
            // so its chips need no GROUP BY over the run's files.
            'CREATE INDEX IF NOT EXISTS runtime.idx_job_data_groups_units
                ON job_data_groups(job_id, state, seq) WHERE seq IS NOT NULL',
            // The All chip pages every unit in order, which the index by state cannot give.
            'CREATE INDEX IF NOT EXISTS runtime.idx_job_data_groups_unit_order
                ON job_data_groups(job_id, seq) WHERE seq IS NOT NULL',
            // A unit row opens to list its files, and a search finds a unit by its files' names.
            'CREATE INDEX IF NOT EXISTS runtime.idx_job_listed_files_unit
                ON job_listed_files(job_id, unit_id, seq) WHERE unit_id IS NOT NULL',
        ];
    }

    /**
     * `runtime.mediaserver_plexmatch_no_lines` holds one row for each series and Plex connection
     * that a run of Write .plexmatch Files found no line for: the cause, as a value of
     * {@see \App\MediaServer\Plexmatch\PlexmatchNoLine}, the name of the order Plex shows the
     * series in, and a fingerprint of what the run planned from, which is what the connection's last
     * sync stored of the series and the episode each file holds. The card of the series then shows
     * Write .plexmatch Files off with that cause, until the fingerprint no longer matches, which a
     * sync that changes the series or a new episode answer does, or a later run decides otherwise.
     * Losing a row only turns the button on again.
     *
     * @return list<string>
     */
    public static function plexmatchNoLineStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_plexmatch_no_lines" (
                media_title_id INTEGER NOT NULL,
                connection_id  INTEGER NOT NULL,
                cause          TEXT    NOT NULL,
                order_name     TEXT    NOT NULL,
                fingerprint    TEXT    NOT NULL,
                found_at       TEXT    NOT NULL,
                PRIMARY KEY (media_title_id, connection_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.task_track_edit_left_states`, one row for each way a run of Edit Tracks from a schedule or a
     * trigger left a file's tracks while its presets would change them again at every run. A row
     * holds the key of the presets, which their recipes make, and the key of the tracks, which
     * {@see \App\Tasks\TrackEdit\TrackEditSecondRun::stateKey()} makes, and a later run skips a
     * file whose tracks have that key. Tabularr can lose every row, because a lost row costs one more
     * change of a file that then has a row again.
     *
     * @return list<string>
     */
    public static function trackEditLeftStateStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."task_track_edit_left_states" (
                preset_key TEXT    NOT NULL,
                state_key  TEXT    NOT NULL,
                left_at    INTEGER NOT NULL,
                PRIMARY KEY (preset_key, state_key)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.media_file_owed_sidecar_moves`, one row for each video whose sidecars a task is
     * about to rename or move with it. A task writes the row before the video moves and deletes
     * it once the sidecars followed, so a row that stays names the sidecars of a run that ended
     * between the two, and the next run of a task that writes files moves them to the video, see
     * {@see \App\Library\Rename\OwedSidecarMoveRepository}. The worker columns name the process
     * that wrote the row, so a run that is still at work keeps its row. `unfinished_since` is the
     * Unix time at which a run first could not finish the row, or 0, so a row whose folder is gone
     * for good is dropped after 30 days, see R91OwedSidecarMovesUnfinishedSince. Tabularr can lose
     * every row, because a lost row costs only the sidecars of a run that was stopped at that moment.
     *
     * Only the runtime steps before R125 create it, and R125OwedWorkFromRuntimeIntoTheLedger moves its
     * rows into the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function owedSidecarMoveStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."media_file_owed_sidecar_moves" (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                video_path        TEXT    NOT NULL,
                new_video_path    TEXT    NOT NULL,
                moves_json        TEXT    NOT NULL,
                worker_pid        INTEGER NOT NULL,
                worker_start_mark TEXT    NOT NULL,
                written_at        INTEGER NOT NULL,
                unfinished_since  INTEGER NOT NULL DEFAULT 0
            )',
        ];
    }

    /**
     * `runtime.cache_shared_counts`, one row for each count every page shows, such as the moved
     * titles that wait for a decision, with the change count of each table the count read, so
     * every web worker reads the one stored value and a page never counts it again itself.
     * `watched_json` holds those change counts as they were before the count was read, so a write
     * that landed during the read leaves the row stale rather than wrong, and `counted_at` is the
     * Unix time of the count. {@see \App\Core\Database\Changes\SharedCounts} owns it, and the
     * process that wrote the tables a count reads counts it again before it finishes. Tabularr can
     * lose every row, because a missing row is counted on the next page that shows it.
     *
     * @return list<string>
     */
    public static function sharedCountStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_shared_counts" (
                count_key    TEXT    NOT NULL PRIMARY KEY,
                value_json   TEXT    NOT NULL,
                watched_json TEXT    NOT NULL,
                counted_at   INTEGER NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.cache_title_sets` and `runtime.cache_title_set_positions`, the sets of titles the
     * Posters view lists, stored once for every web worker, see {@see \App\Web\Query\SharedTitleSets}.
     * A row of the first is one view in one order, named by `set_key`, with the totals its footer
     * shows, the stamp of its files and the change count of each table its build read, which say
     * whether it still holds, and `filled_at`, the Unix time it was built. The second holds the
     * view's titles in that order, one row for each position. A key can have two rows while a
     * newer build replaces an older one, so a block that read the older row's id reads its titles
     * to the end. Tabularr can lose every row, because the next page that misses one builds it.
     *
     * @return list<string>
     */
    public static function sharedTitleSetStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_title_sets" (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                set_key      TEXT    NOT NULL,
                titles       INTEGER NOT NULL,
                matches      INTEGER NOT NULL,
                untitled     INTEGER NOT NULL,
                albums_only  INTEGER NOT NULL,
                stamp        INTEGER,
                watched_json TEXT,
                filled_at    INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_title_sets_key" ON "cache_title_sets" (set_key, id)',
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_title_set_positions" (
                set_id   INTEGER NOT NULL,
                position INTEGER NOT NULL,
                title_id INTEGER NOT NULL,
                matches  INTEGER NOT NULL,
                PRIMARY KEY (set_id, position)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.scan_owed_handovers`, one row for each pair of items a scan's relinks moved files
     * between, with the start of that scan and the files it moved. The relink writes its row in
     * the transaction that moves the file, and the hand-over of an emptied title's matches works
     * the rows and deletes each one whose first title holds no file any more, so a scan that was
     * killed or a hand-over that failed leaves its rows for the next scan, see
     * {@see \App\Library\Identity\EmptiedTitleHandover}. A row whose first title still holds a
     * file waits for a scan that walks its folder to the end. Tabularr can lose every row, because
     * a lost row costs only the hand-over of a scan that was stopped at that moment.
     *
     * Only the runtime steps before R125 create it, and R125OwedWorkFromRuntimeIntoTheLedger moves its
     * rows into the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function scanOwedHandoverStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."scan_owed_handovers" (
                from_item_id    INTEGER NOT NULL,
                to_item_id      INTEGER NOT NULL,
                scan_started_at TEXT    NOT NULL,
                files           INTEGER NOT NULL,
                PRIMARY KEY (from_item_id, to_item_id, scan_started_at)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * The Folder views whose counts Tabularr keeps across a scan's writes, with the folders and
     * the files of each, see {@see \App\Web\Query\KeptFolderViews}. A view's row names the
     * journal's token, the journal number and the highest file id it applied, and the change counts of the tables its
     * filter reads that the journal does not cover. Its folders are counted byte for byte, and
     * each file names its folder's row, so a file that leaves the view, or moves to another folder,
     * is taken off the folder it was counted in. The folders are also indexed in the order a Folder
     * view lists them, with their files, so a page reads its window of folders from the index.
     *
     * @return list<string>
     */
    public static function keptFolderViewStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_folder_views" (
                id          INTEGER PRIMARY KEY,
                view_key    TEXT    NOT NULL UNIQUE,
                query_hash  TEXT    NOT NULL,
                fixed_json  TEXT    NOT NULL,
                journal_token TEXT  NOT NULL,
                journal_seq INTEGER NOT NULL,
                file_seq    INTEGER NOT NULL,
                total_files INTEGER NOT NULL,
                total_dirs  INTEGER NOT NULL,
                stale       INTEGER NOT NULL DEFAULT 0,
                built_at    INTEGER NOT NULL,
                read_at     INTEGER NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_folder_view_dirs" (
                id        INTEGER PRIMARY KEY,
                view_id   INTEGER NOT NULL,
                directory TEXT    NOT NULL,
                files     INTEGER NOT NULL,
                UNIQUE (view_id, directory)
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."cache_folder_view_dirs_group" ON "cache_folder_view_dirs" (view_id, directory COLLATE NOCASE, files)',
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_folder_view_members" (
                view_id INTEGER NOT NULL,
                file_id INTEGER NOT NULL,
                dir_id  INTEGER NOT NULL,
                PRIMARY KEY (view_id, file_id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * The Folder views a page read, each with the query of every file its filter keeps and of the
     * files that changed, and when a page last read it, so a task run builds the views read in the
     * last day as it starts, before its writes do, and no page pays a view's build, see
     * {@see \App\Web\Query\KeptFolderViews::buildBeforeRun()}. A page writes its view's row once an
     * hour at most, and the queries keep their bound values as JSON.
     *
     * @return list<string>
     */
    public static function keptFolderViewReadStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_folder_view_reads" (
                view_key              TEXT    NOT NULL PRIMARY KEY,
                full_sql              TEXT    NOT NULL,
                full_bindings_json    TEXT    NOT NULL,
                changed_sql           TEXT    NOT NULL,
                changed_bindings_json TEXT    NOT NULL,
                read_at               INTEGER NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * The orders of the Flat views Tabularr keeps across a scan's writes, each the ids of every file
     * the view shows by their position in its order, see {@see \App\Web\Query\KeptFlatOrders}. An
     * order's row names the journal's token, the journal number and the highest file id it applied,
     * and the change counts of the tables its query reads that the journal does not cover, so a
     * block of the view reads its files by position, and a file of the order can be found by its id.
     *
     * @return list<string>
     */
    public static function keptFlatOrderStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_flat_orders" (
                id            INTEGER PRIMARY KEY,
                view_key      TEXT    NOT NULL UNIQUE,
                query_hash    TEXT    NOT NULL,
                fixed_json    TEXT    NOT NULL,
                journal_token TEXT    NOT NULL,
                journal_seq   INTEGER NOT NULL,
                file_seq      INTEGER NOT NULL,
                total_files   INTEGER NOT NULL,
                built_at      INTEGER NOT NULL,
                read_at       INTEGER NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_flat_order_files" (
                order_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                file_id  INTEGER NOT NULL,
                PRIMARY KEY (order_id, position)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS "runtime"."cache_flat_order_files_file" ON "cache_flat_order_files" (order_id, file_id)',
        ];
    }

    /**
     * `runtime.cache_new_subtitle_alerts`, the kinds of alert each row of New Subtitles shows, as
     * the bits {@see \App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind::maskOf()} gives,
     * written when Read New Subtitles or the page's own read has read the row's subtitle. A row
     * holds while the subtitle row keeps the `subtitle_hash` and the `listed_at` it was read with
     * and the facts' rules key is `rules_key`, so a subtitle listed again, or an update that
     * changes the rules, is read again. The Alerts filter of the page finds rows by `alert_kinds`,
     * and a row with no kinds that hold is not read yet. Tabularr can lose every row, because
     * Read New Subtitles reads the subtitles again.
     *
     * @return list<string>
     */
    public static function newSubtitleAlertStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_new_subtitle_alerts" (
                new_subtitle_id INTEGER NOT NULL PRIMARY KEY,
                subtitle_hash   TEXT    NOT NULL,
                listed_at       TEXT    NOT NULL,
                rules_key       TEXT    NOT NULL,
                alert_kinds     INTEGER NOT NULL
            )',
        ];
    }

    /**
     * `runtime.cache_speech_profiles`, the speech profile of each video read for a subtitle sync,
     * see {@see \App\MediaProcessing\Subtitles\Speech\SpeechProfileStore}. The videos whose profile
     * something asked for are rows of the owed work ledger, see
     * {@see \App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks}.
     *
     * A profile holds while the file's row keeps `file_size` and `file_mtime`, so a replaced or
     * edited file reads again. `audio_stream` is the track's place among the file's audio tracks,
     * with its language, layout, codec, and name, `track_reason` why it was chosen, and
     * `original_language` and `has_original_track` what was known of the film's original language
     * then. `channel` is `center` or `downmix`, `top_db` the loudest level, and `profile` one byte
     * for each hundredth of a second compressed with `gzcompress()`. `read_ms` is how long the read
     * took, and `used_at` when a sync last used it, which the prune of Audio Reading Retention reads.
     *
     * Tabularr can lose every row, because a lost profile is read again when it is asked for.
     *
     * @return list<string>
     */
    public static function speechProfileCacheStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_speech_profiles" (
                media_file_id      INTEGER NOT NULL PRIMARY KEY,
                file_size          INTEGER NOT NULL,
                file_mtime         INTEGER NOT NULL,
                audio_stream       INTEGER NOT NULL,
                audio_language     TEXT,
                audio_layout       TEXT    NOT NULL,
                audio_codec        TEXT    NOT NULL,
                audio_title        TEXT    NOT NULL,
                track_reason       TEXT    NOT NULL,
                original_language  TEXT,
                has_original_track INTEGER,
                channel            TEXT    NOT NULL CHECK (channel IN (\'center\', \'downmix\')),
                top_db             REAL    NOT NULL,
                profile            BLOB    NOT NULL,
                read_at            TEXT    NOT NULL,
                read_ms            INTEGER NOT NULL,
                used_at            TEXT    NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_speech_profiles_used_at" ON "cache_speech_profiles" (used_at)',
        ];
    }

    /**
     * The two tables R107SpeechProfiles makes, {@see speechProfileCacheStatements()} and
     * {@see owedSpeechProfileStatements()}, because a version that shipped R107 runs it as it is.
     *
     * @return list<string>
     */
    public static function speechProfileStatements(): array
    {
        return [...self::speechProfileCacheStatements(), ...self::owedSpeechProfileStatements()];
    }

    /**
     * `runtime.media_file_owed_speech_profiles`, the videos whose profile something asked for and Read
     * Audio for Subtitle Checks has not read yet. An ask that cannot be read, such as a file with only
     * dubs, keeps its row with `refused_kind` and `refused_at`, so it is not read again until something
     * asks again.
     *
     * Only the runtime steps before R125 create it, and R125OwedWorkFromRuntimeIntoTheLedger moves its
     * rows into the main database and drops it, so a fresh runtime.db never has it.
     *
     * @return list<string>
     */
    public static function owedSpeechProfileStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."media_file_owed_speech_profiles" (
                media_file_id     INTEGER NOT NULL PRIMARY KEY,
                subtitle_language TEXT,
                audio_stream      INTEGER,
                asked_at          TEXT    NOT NULL,
                refused_kind      TEXT,
                refused_at        TEXT
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_media_file_owed_speech_profiles_next" ON "media_file_owed_speech_profiles" (asked_at, media_file_id) WHERE refused_kind IS NULL',
        ];
    }

    /**
     * `runtime.job_data_group_items`, the items of the lists a job keeps in one of its groups, such as
     * the moves a rename or a move wrote down for its Undo, one row each, in the order they were
     * appended. An item is a row of its own, so an append writes that row alone however long the list
     * is, and the group's `data_json` holds no list. `position` counts the items of one list from 0,
     * and the list's index serves both an append, which takes the next position, and a read of every
     * job's list, oldest job first. The job's index serves a prune and a delete of a job's rows.
     *
     * @return list<string>
     */
    public static function groupListItemStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."job_data_group_items" (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id    INTEGER NOT NULL,
                group_key TEXT    NOT NULL,
                list_key  TEXT    NOT NULL,
                position  INTEGER NOT NULL,
                item_json TEXT    NOT NULL
            )',
            'CREATE UNIQUE INDEX IF NOT EXISTS "runtime"."idx_job_data_group_items_list" ON "job_data_group_items" (group_key, list_key, job_id, position)',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_job_data_group_items_job" ON "job_data_group_items" (job_id, group_key)',
        ];
    }

    /**
     * `runtime.connection_outages`, each outage the connection monitor found, and
     * `runtime.job_awaited_outages`, the connections a run could not read that the monitor did not
     * hold unavailable when the run ended.
     *
     * An outage runs from `answered_before`, the last probe the connection answered before it and ''
     * when it had answered none, to `ended_at`, the probe that saw it answer again, NULL while it
     * lasts. `found_at` is the probe that held the connection unavailable. A run met the outage when
     * its `met_at` lies in that span and both rows have one fingerprint, which is the hash
     * `connection_health_states` keeps, so a run that asked another address or key met another one.
     *
     * @return list<string>
     */
    public static function connectionOutageStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."connection_outages" (
                id                    INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_config_key TEXT    NOT NULL,
                fingerprint           TEXT    NOT NULL,
                answered_before       TEXT    NOT NULL DEFAULT \'\',
                found_at              TEXT    NOT NULL,
                ended_at              TEXT
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_connection_outages_key" ON "connection_outages" (connection_config_key, ended_at)',
            'CREATE TABLE IF NOT EXISTS "runtime"."job_awaited_outages" (
                job_id                INTEGER NOT NULL,
                connection_config_key TEXT    NOT NULL,
                fingerprint           TEXT    NOT NULL,
                met_at                TEXT    NOT NULL,
                PRIMARY KEY (job_id, connection_config_key)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.cache_waveforms`, the waveform of each video whose Edit step showed one: one byte for
     * each hundredth of a second of its audio track, the mean level from -60 to 0 dB in 255 steps,
     * with the file's size and modified time when it was read, so a changed file is read again.
     *
     * @return list<string>
     */
    public static function waveformStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_waveforms" (
                media_file_id INTEGER NOT NULL PRIMARY KEY,
                file_size     INTEGER NOT NULL,
                file_mtime    INTEGER NOT NULL,
                audio_stream  INTEGER NOT NULL,
                levels        BLOB    NOT NULL,
                read_at       TEXT    NOT NULL,
                read_ms       INTEGER NOT NULL,
                used_at       TEXT    NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_waveforms_used_at" ON "cache_waveforms" (used_at)',
        ];
    }

    /**
     * `runtime.cache_ocr_readings`, what Tesseract read of each image-based subtitle track, and
     * `runtime.cache_ocr_reading_starts`, the few cue starts of each that a subtitle finds its reading by.
     *
     * `track_key` names the track by its pictures and its language, never by a file, `cues` is the
     * compressed JSON {@see \App\MediaProcessing\Subtitles\Ocr\OcrReading} writes and reads, and
     * `bytes` its length, which the index holds too, so the space all of them take is added up without
     * reading one. Tabularr can lose every row, because a subtitle without its reading only has no
     * confidence for its words.
     *
     * @return list<string>
     */
    public static function ocrReadingStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_ocr_readings" (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                track_key TEXT    NOT NULL UNIQUE,
                language  TEXT    NOT NULL,
                cue_count INTEGER NOT NULL,
                cues      BLOB    NOT NULL,
                bytes     INTEGER NOT NULL,
                read_at   TEXT    NOT NULL,
                used_at   TEXT    NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_ocr_readings_used_at" ON "cache_ocr_readings" (used_at, bytes)',
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_ocr_reading_starts" (
                start_ms   INTEGER NOT NULL,
                reading_id INTEGER NOT NULL,
                PRIMARY KEY (start_ms, reading_id)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_ocr_reading_starts_reading" ON "cache_ocr_reading_starts" (reading_id)',
        ];
    }

    /**
     * `runtime.cache_speech_checks`, what a check of one subtitle against the speech of its video
     * found, one row for each subtitle as it is now. `subject_key` names the subtitle with its
     * video's size and modified time, and a file with its own too, so a subtitle or a video that
     * changed is checked again under a new key. `media_file_id` is the video, `subtitle_path` the subtitle
     * file, or null for a track with its `stream_order` and `unique_id`, and `audio_stream` the
     * audio track a person chose, or null when the language chooses it. `new_subtitle_id` is the
     * row of New Subtitles that asked, whose alerts are drawn again when the check ends, and
     * `asked_by_person` whether a person asked rather than a setting. A row waits while
     * `checked_at` is null, and `result_json` then holds the answer, which
     * {@see \App\MediaProcessing\Subtitles\Speech\SpeechCheck} reads. Tabularr can lose every
     * row, because a lost check is asked for again.
     *
     * @return list<string>
     */
    public static function speechCheckStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_speech_checks" (
                subject_key       TEXT    NOT NULL PRIMARY KEY,
                media_file_id     INTEGER NOT NULL,
                video_stamp       TEXT    NOT NULL,
                subtitle_path     TEXT,
                stream_order      INTEGER,
                unique_id         TEXT,
                subtitle_language TEXT,
                audio_stream      INTEGER,
                new_subtitle_id   INTEGER,
                asked_by_person   INTEGER NOT NULL DEFAULT 0,
                asked_at          TEXT    NOT NULL,
                checked_at        TEXT,
                result_json       TEXT
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_speech_checks_owed" ON "cache_speech_checks" (asked_at, media_file_id) WHERE checked_at IS NULL',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_speech_checks_video" ON "cache_speech_checks" (media_file_id)',
        ];
    }

    /**
     * The sets, rollups, and folder structures the Media table builds for a request, stored once
     * for every web worker, see {@see \App\Web\Query\SharedQuerySets}. A row of `cache_query_sets`
     * is one build of one kind under one key, with the change journal's token and the change count
     * of each table its statements read, which say whether it still holds, and what the kind keeps
     * beside its rows in `meta_json`. The keys of a filter set or of the titles Additional Files
     * reads are rows of `cache_query_set_keys`, the folder and title groups of Additional Files
     * rows of `cache_query_set_groups`, and the folders of a Folder view rows of
     * `cache_query_set_folders`, each under the build's id. A rollup is a table of its own,
     * named in `meta_json`, because each rollup has its own columns. Tabularr can lose every row,
     * because the next request that misses one builds it.
     *
     * @return list<string>
     */
    public static function sharedQuerySetStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_query_sets" (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                kind          TEXT    NOT NULL,
                set_key       TEXT    NOT NULL,
                journal_token TEXT    NOT NULL,
                watched_json  TEXT    NOT NULL,
                meta_json     TEXT    NOT NULL,
                built_at      INTEGER NOT NULL,
                read_at       INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_query_sets_key" ON "cache_query_sets" (kind, set_key, id)',
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_query_set_keys" (
                set_id INTEGER NOT NULL,
                id     INTEGER
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_query_set_keys" ON "cache_query_set_keys" (set_id, id)',
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_query_set_groups" (
                set_id         INTEGER NOT NULL,
                directory      TEXT    NOT NULL,
                media_title_id INTEGER,
                match_count    INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_query_set_groups" ON "cache_query_set_groups" (set_id, directory, media_title_id)',
            'CREATE TABLE IF NOT EXISTS "runtime"."cache_query_set_folders" (
                set_id      INTEGER NOT NULL,
                n           INTEGER NOT NULL,
                group_label TEXT    NOT NULL,
                cnt         INTEGER NOT NULL,
                spellings   INTEGER NOT NULL,
                ends        INTEGER NOT NULL,
                PRIMARY KEY (set_id, n)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS "runtime"."idx_cache_query_set_folders_ends" ON "cache_query_set_folders" (set_id, ends)',
        ];
    }

    /**
     * `runtime.mediamanager_read_paces`, one row per Lidarr connection with the pace its last pass
     * that walked artists measured, in microseconds an artist, an album, and the artist list,
     * which a scan's bar prices that connection's owed reads by.
     * {@see \App\MediaManager\Repositories\MediaManagerReadPaceRepository} owns it. A connection
     * with no row is priced at its type's constants, and the table starts empty, so a pass after
     * the update measures the first pace.
     *
     * @return list<string>
     */
    public static function mediaManagerReadPaceStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "runtime"."mediamanager_read_paces" (
                connection_id            INTEGER NOT NULL PRIMARY KEY,
                artist_microseconds      INTEGER NOT NULL,
                album_microseconds       INTEGER NOT NULL,
                artist_list_microseconds INTEGER NOT NULL,
                measured_at              INTEGER NOT NULL
            ) WITHOUT ROWID',
        ];
    }

    /**
     * `runtime.title_tag_changes`, one row for each change of a tag on a title: `change_kind` is
     * `added` or `removed`, and the source is a person, a connection, a rule, or Tabularr itself,
     * as `media_title_tags` names it. `conflict_with` is the change a read found opposite to it
     * between two syncs, which it won or lost against. The history is something Tabularr can lose
     * without losing a tag, so it lives here, and it keeps a year of changes and always the latest
     * change of each title and tag. {@see \App\Library\TitleTags\State\TitleTagChanges} writes it.
     *
     * @return list<string>
     */
    public static function titleTagChangeStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS \"runtime\".\"title_tag_changes\" (
                id                INTEGER PRIMARY KEY,
                media_title_id    INTEGER NOT NULL,
                tag_id            INTEGER NOT NULL,
                change_kind       TEXT NOT NULL CHECK (change_kind IN ('added', 'removed')),
                source_kind       TEXT NOT NULL,
                source_key        TEXT NOT NULL DEFAULT '',
                via_connection_id INTEGER,
                conflict_with     INTEGER,
                at                TEXT NOT NULL
            )",
            'CREATE INDEX IF NOT EXISTS runtime.idx_title_tag_changes_title ON title_tag_changes(media_title_id, at)',
            'CREATE INDEX IF NOT EXISTS runtime.idx_title_tag_changes_at ON title_tag_changes(at)',
        ];
    }
}
