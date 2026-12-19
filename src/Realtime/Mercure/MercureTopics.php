<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

/**
 * Single source of truth for every Mercure topic.
 *
 * Every publisher and every subscribe-URL builder calls this registry. A literal topic
 * string such as '/tasks' or '/mem' belongs nowhere else.
 *
 * Every topic is an exact name. The Mercure 1 hub drops an update for a subscriber that
 * names a URI template, so no topic here holds `{` or `}`.
 */
final class MercureTopics
{
    /**
     * Global task life-cycle events, for every job type.
     */
    public static function tasks(): string
    {
        return '/tasks';
    }

    /**
     * Job-scoped task life-cycle events.
     */
    public static function task(int $jobId): string
    {
        return '/tasks/' . $jobId;
    }

    /**
     * Per-file row-level status events for the task monitor.
     */
    public static function taskFiles(int $jobId): string
    {
        return '/tasks/' . $jobId . '/files';
    }

    /**
     * Worker memory summary events.
     */
    public static function mem(): string
    {
        return '/mem';
    }

    /**
     * Event-history table updates (Settings → Events).
     */
    public static function events(): string
    {
        return '/events';
    }

    /** Script task state changes, which Settings → Script Tasks subscribes to. */
    public static function scriptTasks(): string
    {
        return '/script-tasks';
    }

    /**
     * Media Table row events: the row mutations and the row badges, from a task or a scan.
     *
     * A dedicated topic, so the Media Table is its only subscriber. Presence on this topic
     * therefore says whether a Media Table is open, which lets task-driven row mutations
     * be suppressed when nobody is looking at the table. The global task-summary and per-job
     * monitor streams live on {@see self::tasks()}, {@see self::task()} and
     * {@see self::taskFiles()}.
     */
    public static function mediaRows(): string
    {
        return '/media/rows';
    }

    /**
     * Library statistics computation complete.
     *
     * Published when an update-library-statistics task finishes computing and caching per-library
     * header statistics. A browser subscribed to this topic reloads the library-stats-panel
     * in response.
     */
    public static function libraryStats(): string
    {
        return '/library/stats';
    }

    /**
     * The end of each app's job that writes a webhook Setup adds, which Setup's Automation step and
     * Settings, Status subscribe to.
     */
    public static function setupWebhooks(): string
    {
        return '/setup/webhooks';
    }

    /** Canonical title-tag catalog and effective title membership changes. */
    public static function titleTags(): string
    {
        return '/media/title-tags';
    }

    /**
     * The end of each notification attempt, which Settings → Notifications subscribes to.
     */
    public static function notifications(): string
    {
        return '/notifications';
    }

    /**
     * The end of one video's embedded text extraction.
     *
     * A subtitle editor waiting on a pending track subscribes to its video's topic, and
     * reads the track again when the event arrives.
     */
    public static function embeddedText(int $mediaFileId): string
    {
        return '/subtitles/embedded/' . $mediaFileId;
    }

    /**
     * The end of a check of one of a video's subtitles against its speech.
     *
     * The Sync to Audio step of Edit Subtitles waits on its video's topic while the check runs,
     * shows how many minutes of the video's audio the read has read as each progress event
     * arrives, and draws the step again when the check's end arrives.
     */
    public static function speechChecks(int $mediaFileId): string
    {
        return '/subtitles/speech/' . $mediaFileId;
    }

    /**
     * The read of one of a video's waveforms, which the Edit step of Edit Subtitles draws.
     *
     * Every page that waits for the read subscribes to its video's topic, shows how many minutes of
     * the video's audio the read has read as each progress event arrives, and asks for the waveform
     * again when the read's end arrives.
     */
    public static function waveforms(int $mediaFileId): string
    {
        return '/subtitles/waveform/' . $mediaFileId;
    }

    /**
     * The files whose MediaInfo was just stored, by their IDs.
     *
     * New Subtitles subscribes while a row names its video by the file's name, because nothing
     * gave the video a quality or a resolution yet, and draws that row again when its video is
     * named, so the cell shows the resolution MediaInfo measured without a reload.
     */
    public static function mediaInfoRead(): string
    {
        return '/mediainfo/read';
    }
}
