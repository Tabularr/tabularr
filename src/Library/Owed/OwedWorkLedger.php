<?php

declare(strict_types=1);

namespace App\Library\Owed;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The ledger of the work a library scan and the background tasks owe, the `scan_owed_work_items` table of the
 * main database, which the repository of each kind of owed work writes and reads by its reason.
 *
 * One row is a subject a later pass owes something: the reason says what and whether the subject is
 * `subject_id` or `subject_path`, the source names who drains it when more than one does, `detail`
 * holds what the reason needs beside the subject, `attempts` counts the tries that failed, and
 * `due_at` is when the next try may run. Each write takes the next number of the ledger's sequence
 * as its `written_seq` inside the same transaction, so a pass that read rows at one number and
 * ends them later ends only the rows no write touched since, whatever the clock says. See
 * {@see \App\Core\Database\Schema\CurrentSchema::owedWorkStatements()}.
 */
final class OwedWorkLedger
{
    /** The titles a library scan owes a read by every source, after a read outside a scan changed them. Subject: the title folder. Detail: the file category. */
    public const string TITLE_READ = 'scan-title-read';

    /**
     * The videos whose subtitle tracks New Subtitles owes a listing. Subject: the media file id. Detail:
     * a JSON object of the subtitle tracks a task added, which are never listed: `places`, counted from 0,
     * and `last`, how many stand at the end, or none, see
     * {@see \App\MediaProcessing\Subtitles\Inventory\TracksATaskAdded}.
     */
    public const string TRACK_LISTING = 'subtitle-track-listing';

    /** The scans whose canonical merge has not committed. Subject: the job id, 0 for a scan with no job and a schema step. */
    public const string CANONICAL_MERGE = 'canonical-merge';

    /** The titles a metadata provider owes an answer. Source: the connection id. Subject: the media title id. Detail: `credits` when the fetch asks for the cast. */
    public const string PROVIDER_FETCH = 'provider-fetch';

    /** The connections whose recent changes a run or a scan could not read, which a run reads once each answers again. Source: the connection's config key. */
    public const string RECENT_CHANGES_READ = 'recent-changes-read';

    /**
     * The titles a source's data was deleted from, or that gained a source's values, and that are not
     * yet merged again. Subject: the media title id. Detail: `1` when data went, `0` when the title
     * only gained values. A merge settles a row only at the number of the write it read.
     */
    public const string TITLE_MERGE = 'title-merge';

    /** The connections turned on or off, deleted, marked missing, or brought back whose titles are not yet owed a merge. Subject: the connection id. */
    public const string CONNECTION_TITLE_MERGES = 'connection-title-merges';

    /** The media server connections turned on or off, or deleted, whose files are not yet dated again. Subject: the connection id. Detail: the last file id dated, `0` before the first. */
    public const string FILE_ADDED_DATES = 'file-added-dates';

    /**
     * The titles whose new folder Sonarr or Radarr has not taken yet. Source: the connection id.
     * Subject: the media title id. Detail: a JSON object of the item's ID at the service
     * (`remote_id`, as text), the folder the service held it at (`from_path`), and the time and error
     * of the last send it did not take (`attempted_at`, `last_error`). Attempts: the sends not taken.
     */
    public const string MEDIA_MANAGER_PATH = 'media-manager-path';

    /**
     * The moves into the trash that no ledger of the trash records yet, written before the move.
     * Source: the run's job id, `0` without one. Subject: the media file id, `0` when unknown. Path:
     * the trash path. Detail: a JSON object of `source_path`, `anchor_path`, `role`, `original_path`,
     * `held_title_path`, `task_key`, `owner_pid`, and `owner_start`.
     */
    public const string TRASH_RECORD = 'trash-record';

    /**
     * The files a scan's relinks moved from one title to another, which the hand-over of an emptied
     * title's matches works. Source: the time the scan started. Subject: the title the files left.
     * Path: the id of the line that holds the files now, as text, because the pair is the subject.
     * Detail: the number of files.
     */
    public const string TITLE_HANDOVER = 'title-handover';

    /**
     * The titles that files left for another title, which tell a later scan that a title moved to
     * another folder with all of its files. Subject: the title a file left. Path: the id of the file's
     * line, as text. Detail: the id of the last row the file had when its line left, which is a row of
     * the new folder where a run was stopped before it gave the title its folder. Written at: when the
     * line left. See {@see \App\Library\Identity\LeftTitleRepository}.
     */
    public const string TITLE_LEFT = 'title-left';

    /**
     * The title folders whose file set a scan changed and whose media manager has not yet listed
     * every live file. Path: the title folder. Attempts: the reads that did not answer for it. Due:
     * when the next read may run. Detail: a JSON object of the time of the last read (`read_at`),
     * when Tabularr asked the media manager to rescan the folder (`rescan_asked_at`), and when a
     * rescan finished (`rescanned_at`).
     */
    public const string MEDIA_MANAGER_READ = 'media-manager-read';

    /**
     * The files a scan changed that a media server had not listed when the scan read their titles.
     * Source: the connection id. Subject: the media file id. Path: the title folder to read again.
     * Attempts: the reads, or the library scans a library row saw. Due: when a clock row's next read
     * may run. Detail: a JSON object of `rescan_asked_at`, `app_change`, `remote_library_id`,
     * `library_mark`, `scan_mark`, and `first_fill`, with `unanswered` while the last read got no answer
     * and `resumed` where a wait that had ended began again, see
     * {@see \App\MediaServer\Repositories\MediaServerOwedReadRepository}.
     */
    public const string MEDIA_SERVER_READ = 'media-server-read';

    /**
     * The renamed files whose reads ended because the media server gave no answer, so what Tabularr
     * holds of their series on that server is of the old file names until a read answers. No read is
     * planned for such a row. It is the {@see MEDIA_SERVER_READ} row under another reason, with no due
     * time, and a read of the series on that server ends it, or makes it an owed read again while the
     * server does not list the file yet, see
     * {@see \App\MediaServer\Repositories\MediaServerOwedReadRepository::keepUnanswered()}.
     */
    public const string MEDIA_SERVER_UNANSWERED = 'media-server-unanswered';

    /**
     * The sidecars a task wrote down before it moved their video. Subject: the number of the
     * ledger's write that made the row, which names the row to the run and is never given twice.
     * Path: the video's path before the move. Detail: a JSON object of `new_video_path`, `moves`,
     * `by_media_manager`, `worker_pid`, `worker_start_mark`, `written_at` (a Unix time), and what
     * {@see \App\Library\Rename\OwedRenameNote} says of the run and of the attempts to finish the row.
     */
    public const string SIDECAR_MOVE = 'sidecar-move';

    /**
     * The files a task put aside while files trade names, so a run that ends in between leaves
     * Tabularr what it needs to give each file a right name. Subject: the number of the ledger's
     * write that made the row. Path: the folder of the first file. Detail: a JSON object of
     * `members`, `asides`, `back`, `moving`, `planned`, `ended`, `restores`, `worker_pid`,
     * `worker_start_mark`, `written_at` (a Unix time), and what {@see \App\Library\Rename\OwedRenameNote}
     * says of the run and of the attempts to finish the row, see {@see \App\Library\Rename\OwedNameTrade}.
     */
    public const string NAME_TRADE = 'name-trade';

    /**
     * What a media manager recorded for a file before Tabularr renamed it, until the media manager has it
     * again. Source: the title folder. Subject: the number of the ledger's write that made the row. Path:
     * the file's path after the rename. Detail: a JSON object of `old_path`, `place`, `connection_id`,
     * `item_id`, `file`, `own`, `known`, `former`, `worker_pid`, `worker_start_mark`, and what
     * {@see \App\Library\Rename\OwedRenameNote} says of the run and of the attempts to finish the row,
     * see {@see \App\MediaManager\FileRecords\OwedFileRecord}.
     */
    public const string FILE_RECORD = 'file-record';

    /**
     * The runs of the tasks that write an Undo list, from before their first file until they end whole,
     * so a run that is stopped leaves the record that the library may still list some of its renamed
     * files by their old names. Subject: the number of the ledger's write that made the row. Detail: a
     * JSON object of `worker_pid`, `worker_start_mark`, `written_at` (a Unix time), and what
     * {@see \App\Library\Rename\OwedRenameNote} says of the run and of the attempts to finish the row,
     * see {@see \App\Library\Rename\OwedRenameRun}.
     */
    public const string RENAME_RUN = 'rename-run';

    /**
     * The videos whose speech profile something asked for and Read Audio for Subtitle Checks has
     * not read yet. Subject: the media file id. Written at: the time of the ask. Attempts: 1 when the
     * ask could not be read, 0 while it waits. Detail: a JSON object of `subtitle_language`,
     * `audio_stream`, `refused_kind`, and `refused_at`.
     */
    public const string SPEECH_PROFILE = 'speech-profile';

    /**
     * The folders titles left whole when Tabularr moved them, at which a media server may go on
     * listing a file. Source: the connection's config key. Path: the folder the title left. Detail:
     * the folder it is in now. Due: when a read of the server saw a file there, and null until then.
     */
    public const string LEFT_FOLDER = 'left-folder';

    /**
     * The runs of Move Files that may move titles whole and have not told Sonarr and Radarr yet,
     * written before the first file moves and taken away once the run told them. A row whose run is
     * over names a run that was stopped. Subject: the job id. See
     * {@see \App\Tasks\System\StoppedMoveTitles}.
     */
    public const string STOPPED_MOVE = 'stopped-move';

    /**
     * The title folders a run asked Sonarr or Radarr to move, from before the request until the library has
     * the new folder. Subject: the number of the ledger's write that made the row. Path: the title folder
     * before the move. Detail: a JSON object of `new_path`, `worker_pid`, `worker_start_mark`, and what
     * {@see \App\Library\Rename\OwedRenameNote} says of the run and of the attempts to finish the row, see
     * {@see \App\Library\Rename\OwedTitleFolderMove}.
     */
    public const string TITLE_FOLDER_MOVE = 'title-folder-move';

    /**
     * What a person chose in Reorder Files for a series no media manager manages, from before the first
     * choice is kept until the rename that follows is queued. Subject: the number of the ledger's write that
     * made the row. Path: the series' folder. Detail: a JSON object of `title_id`, `service`, `answers`,
     * `chosen_parts`, `worker_pid`, `worker_start_mark`, and `written_at` (a Unix time), see
     * {@see \App\MetadataProvider\EpisodeRename\OwedReorder}.
     */
    public const string REORDER_RENAME = 'reorder-rename';

    /** The name of the ledger's sequence in `scan_owed_sequences`. */
    private const string SEQUENCE = 'scan_owed_work_items';

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Runs one write of the ledger with the next number of its sequence, in one transaction, or in a
     * savepoint of the caller's.
     *
     * @template T
     * @param callable(int): Result<T> $write
     * @return Result<T>
     */
    public function write(callable $write, string $context): Result
    {
        return $this->transactions->runSavepoint(
            function () use ($write, $context): Result {
                $next = $this->runner->executeReturning(
                    'UPDATE scan_owed_sequences SET value = value + 1 WHERE name = :name RETURNING value',
                    [':name' => [self::SEQUENCE, SQLITE3_TEXT]],
                    $context . ' (sequence)',
                    LogCategory::forClass(self::class),
                );
                if ($next->isFailure()) {
                    return $next;
                }
                $row = $next->getValue()[0] ?? null;
                if (!is_array($row)) {
                    return Result::databaseFailure('The owed work ledger has no sequence.')->withCategory(LogCategory::forClass(self::class));
                }

                return $write(RowCast::int($row['value'] ?? null));
            },
            $context,
        );
    }

    /**
     * The number of the ledger's last write, which a pass that reads rows now passes back when it
     * ends them.
     *
     * @return Result<int>
     */
    public function lastWrite(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT value FROM scan_owed_sequences WHERE name = :name',
            [':name' => [self::SEQUENCE, SQLITE3_TEXT]],
            'owed work sequence',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();

        return Result::successWithInt(is_array($value) ? RowCast::int($value['value'] ?? null) : 0, 'Read the owed work sequence.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
