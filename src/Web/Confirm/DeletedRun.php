<?php

declare(strict_types=1);

namespace App\Web\Confirm;

use App\Core\Utils\NameMark;

/** What Delete Runs takes, as its dialog lists it. */
enum DeletedRun implements Consequence
{
    case Run;
    case FileResults;
    case Log;
    case Settings;
    case Links;
    case Locks;

    public function text(): string
    {
        return match ($this) {
            self::Run => NameMark::fromStars('The runs, from the *Tasks* page and every report of past runs, and the file each *Export Table View as CSV* run saved'),
            self::FileResults => NameMark::fromStars('Their result for each file, and with it *Undo Rename*'),
            self::Log => 'Their logs',
            self::Settings => 'The options and presets they ran with',
            self::Links => NameMark::fromStars('The link to them from file history, *Title History*, schedules, and other runs'),
            self::Locks => NameMark::fromStars('*Undo Lock* of what they locked in Plex, which stays locked'),
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::Run => ['jobs', 'job_inputs', 'job_plan_entries', 'job_held_folders', 'runtime.job_awaited_outages'],
            self::FileResults => ['runtime.job_data_groups', 'runtime.job_data_group_items', 'runtime.job_listed_files', 'runtime.job_file_reasons', 'runtime.job_files'],
            self::Log => ['runtime.job_logs'],
            self::Settings => ['job_preset_snapshots', 'job_settings'],
            self::Locks => ['mediaserver_field_locks.job_id'],
            self::Links => ['jobs.real_run_of_job_id', 'jobs.retry_of_job_id', 'media_file_events.job_id', 'media_title_events.job_id', 'schedules.last_job_id', 'task_processed_files.job_id'],
        };
    }
}
