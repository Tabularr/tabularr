<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

/**
 * Single source of truth for every Mercure event-type string.
 *
 * Every producer and every topic-specific helper references these constants. A literal
 * event-type string such as 'task.progress' or 'row.mutation' belongs nowhere else in PHP.
 */
final class MercureEvents
{
    /** Task progress and life-cycle, emitted on /tasks and /tasks/{id}. */
    public const string TASK_PROGRESS = 'task.progress';

    /**
     * The job list itself changed out of band, through a bulk status override or a bulk
     * delete, rather than one job progressing. Emitted on /tasks so every open dashboard
     * reloads its regions, including tabs that did not act.
     */
    public const string TASK_JOBS_MUTATED = 'task.jobs.mutated';

    /**
     * Whether a running run's worker is still working, from the background runner every
     * {@see \App\Config\SettingsRegistry::RUN_WORKER_PULSE_SECONDS}, emitted on /tasks so the
     * Task Dashboard's card can say whether a quiet run works or may be stuck.
     */
    public const string TASK_WORKER = 'task.worker';

    /** Per-file row-level status update in the task monitor. */
    public const string TASK_FILE_UPDATED = 'task.file.updated';

    /** One season or title of a run that reports by one changed its state or its counts. */
    public const string TASK_UNIT_UPDATED = 'task.unit.updated';

    /** Batch discovery: the discovered media_file_ids for a task. */
    public const string TASK_FILES_DISCOVERED = 'task.files.discovered';

    /** Scanner: work has started for this file, which shows a spinner icon. */
    public const string FILE_SCANNING = 'file.scanning';

    /** One batched status of a task or a scan for many ids. */
    public const string FILE_STATUS = 'file.status';

    /** Row-level DOM mutation: the browser replaces, inserts or removes a <tr>. */
    public const string ROW_MUTATION = 'row.mutation';

    /** Worker memory changed by 1 MB or more. */
    public const string MEM_SUMMARY = 'mem.summary';

    /** Batched rows after a runtime.events flush. */
    public const string EVENTS_FLUSHED = 'events.flushed';

    /** A script task's row changed state, or a check recorded an answer, emitted on /script-tasks. */
    public const string SCRIPT_TASKS_UPDATED = 'script_tasks.updated';

    /** An app's job that writes a webhook Setup adds ended, emitted on /setup/webhooks. */
    public const string SETUP_WEBHOOKS_UPDATED = 'setup.webhooks.updated';

    /** Library statistics computation finished, so the panel reloads. */
    public const string LIBRARY_STATS_READY = 'library.stats.ready';

    /** Canonical title-tag catalog or effective title membership changed. */
    public const string TITLE_TAGS_CHANGED = 'title.tags.changed';

    /** The number of files waiting in Staged Files changed. */
    public const string STAGED_OUTPUTS_CHANGED = 'staged.outputs.changed';

    /** Bazarr downloaded a subtitle that waits on the New Subtitles page, which raises a toast with a Review button. */
    public const string SUBTITLE_ARRIVED = 'subtitle.arrived';

    /** A request to the subtitle manager did not end as asked, which raises a toast that says why. */
    public const string SUBTITLE_REQUEST_FAILED = 'subtitle.request.failed';

    /** The run that sent requests to the subtitle manager ended, which tells New Subtitles' line what happened. */
    public const string SUBTITLE_REQUESTS_ENDED = 'subtitle.requests.ended';

    /** The number of subtitles waiting on the New Subtitles page changed, or a row of it did. */
    public const string NEW_SUBTITLES_CHANGED = 'subtitles.new.changed';

    /** The background read a subtitle manager's history for rows of the New Subtitles page, which draw again. */
    public const string SUBTITLE_DOWNLOADS_READ = 'subtitles.downloads.read';

    /** Read New Subtitles read the subtitles of rows of the New Subtitles page and kept their alerts, so the rows draw again. */
    public const string NEW_SUBTITLES_READ = 'subtitles.new.read';

    /** A feature switch changed which pages the top bar and its Pages menu show, so each open page fetches its bar again. */
    public const string TOPBAR_PAGES_CHANGED = 'topbar.pages.changed';

    /** A connection was added, removed, turned on or off, or changed, so each open page that says what a piece of work needs reads it again. */
    public const string CONNECTIONS_CHANGED = 'connections.changed';

    /** A check of the connection monitor changed what Settings → Status shows, so the page and the top bar's count read it again. */
    public const string HEALTH_CHANGED = 'health.changed';

    /** A decision on Metadata Matches changed what its views and the top bar count, so each open page fetches its counts again. */
    public const string PROVIDER_MATCHES_CHANGED = 'provider.matches.changed';

    /** One notification attempt ended, emitted on /notifications. */
    public const string NOTIFICATION_DELIVERED = 'notification.delivered';

    /** A video's embedded text extraction finished or failed, emitted on /subtitles/embedded/{id}. */
    public const string EMBEDDED_TEXT_EXTRACTED = 'embedded.text.extracted';

    /** A check of one of a video's subtitles against its speech ended, emitted on /subtitles/speech/{id}. */
    public const string SPEECH_CHECKED = 'subtitles.speech.checked';

    /** How many minutes of a video's audio a speech profile read has read, emitted on /subtitles/speech/{id}. */
    public const string SPEECH_READ_PROGRESS = 'subtitles.speech.read.progress';

    /** How many minutes of a video's audio track a waveform read has read, emitted on /subtitles/waveform/{id}. */
    public const string WAVEFORM_READ_PROGRESS = 'subtitles.waveform.read.progress';

    /** A waveform read of a video's audio track ended, read or failed, emitted on /subtitles/waveform/{id}. */
    public const string WAVEFORM_READ_ENDED = 'subtitles.waveform.read.ended';

    /** The MediaInfo of some files was stored, emitted on /mediainfo/read with their IDs. */
    public const string MEDIAINFO_READ = 'mediainfo.read';
}
