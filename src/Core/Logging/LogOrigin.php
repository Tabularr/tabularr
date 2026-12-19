<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * What wrote a log file, read from its name: the application's own processes, a system
 * task, or a user task. Settings → Logs groups its file table by it, in this order.
 *
 * A task log is named after its task's handle, as `library-scan.log` or
 * `remove-subtitles-in-other-languages.log`, and the caller names the system tasks' files. The
 * application's own files are the main log, the two exception logs, and the log each `bin/`
 * entry point and the web process write under their script's name. An archive keeps the
 * origin of the live file it rotated from.
 */
enum LogOrigin: string
{
    case Application = 'app';
    case SystemTask = 'system';
    case UserTask = 'user';

    /**
     * The names the application's own processes write, beside the configured main log.
     *
     * Each process logs to `{script}.log`, so every `bin/` entry point has its name here, and
     * `index.log` is the web process. LogOriginTest holds this list to the scripts in `bin/`.
     */
    public const array APPLICATION_NAMES = [
        'app.log',
        'index.log',
        LogPaths::DATABASE_ERRORS_LOG,
        LogPaths::COMMAND_ERRORS_LOG,
        'background-runner.log',
        'backup-copy.log',
        'check-downgrade.log',
        'check-update-file.log',
        'check-port.log',
        'clean-retired-task-files.log',
        'disk-answer.log',
        'embedded-text-extract.log',
        'install-summary.log',
        'install-tool.log',
        'library-scan.log',
        'mediainfo-sync.log',
        'migrate.log',
        'notification-worker.log',
        'provision.log',
        'render-caddyfile.log',
        'restore-backup.log',
        'restore-in-background.log',
        'run.log',
        'scan-enrich.log',
        'script-task-probe.log',
        'setup-webhook-job.log',
        'subfixer.log',
        'task-worker.log',
        'tool-report.log',
        'trash-survey.log',
        'waveform-read.log',
    ];

    /** @param list<string> $systemTaskLogNames The live log file names of the system tasks. */
    public static function fromName(string $name, string $mainLogName = 'app.log', array $systemTaskLogNames = []): self
    {
        $live = (string) preg_replace('/\.log\..*$/', '.log', $name);
        if (in_array($live, $systemTaskLogNames, true)) {
            return self::SystemTask;
        }
        if ($live === $mainLogName || in_array($live, self::APPLICATION_NAMES, true)) {
            return self::Application;
        }

        return self::UserTask;
    }

    /** The group label the file table shows. */
    public function label(): string
    {
        return match ($this) {
            self::Application => 'Tabularr',
            self::SystemTask => 'System Tasks',
            self::UserTask => 'User Tasks',
        };
    }

    /** The position of the group in the table. */
    public function order(): int
    {
        return match ($this) {
            self::Application => 0,
            self::SystemTask => 1,
            self::UserTask => 2,
        };
    }
}
