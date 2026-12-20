<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * One warning naming each script task that changed on disk, and one naming each that failed,
 * whether its check refused it or a built-in task holds its key or name.
 *
 * It reads the rows through {@see ScriptTaskCatalog}, which caches them, and stores nothing.
 * Each warning clears when no row is in its state, and links to Settings → Script Tasks. While
 * {@see ScriptTaskMasterSwitch} is off it raises none, because nothing about a script can be fixed.
 */
final class ScriptTaskHealthCheck implements HealthCheck
{
    public const string KEY_CHANGED = 'script_tasks.changed';
    public const string KEY_FAILED = 'script_tasks.failed';

    /** Settings → Script Tasks, where both are fixed. */
    private const string PAGE_URL = '/settings/script-tasks';

    public function __construct(
        private readonly ScriptTaskCatalog $catalog,
        private readonly ScriptTaskMasterSwitch $masterSwitch,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        if (!$this->masterSwitch->isOn()) {
            return [];
        }

        $changed = [];
        $failed = [];
        $rows = $this->catalog->rowsIfRead();
        if ($rows === null) {
            return [HealthIssue::notChecked(self::KEY_FAILED, 'Could not check the script tasks', 'its list of the script tasks', 'a script task failed or changed on disk')];
        }
        foreach ($rows as $row) {
            if ($row->state === ScriptTaskState::Changed) {
                $changed[] = $row->fileName;
            } elseif ($row->state === ScriptTaskState::Failed) {
                $failed[] = $row->fileName;
            }
        }

        $issues = [];
        if ($changed !== []) {
            $issues[] = $this->issue(
                self::KEY_CHANGED,
                count($changed) === 1 ? 'A script task changed on disk' : CountFormatter::format(count($changed)) . ' script tasks changed on disk',
                count($changed) === 1
                    ? $changed[0] . ' changed after it was switched on, so it is switched off. Switch it on again to run the new version.'
                    : ListWords::joined($changed) . ' changed after they were switched on, so they are switched off. Switch each on again to run its new version.',
            );
        }
        if ($failed !== []) {
            $issues[] = $this->issue(
                self::KEY_FAILED,
                count($failed) === 1 ? 'A script task failed' : CountFormatter::format(count($failed)) . ' script tasks failed',
                count($failed) === 1
                    ? $failed[0] . ' cannot run. ' . NameMark::of(SettingsPath::ScriptTasks->value) . ' shows why.'
                    : ListWords::joined($failed) . ' cannot run. ' . NameMark::of(SettingsPath::ScriptTasks->value) . ' shows why.',
            );
        }

        return $issues;
    }

    private function issue(string $key, string $title, string $message): HealthIssue
    {
        return new HealthIssue(
            key        : $key,
            severity   : HealthSeverity::Warning,
            title      : $title,
            message    : $message,
            actionUrl  : self::PAGE_URL,
            actionLabel: 'Open Script Tasks',
        );
    }
}
