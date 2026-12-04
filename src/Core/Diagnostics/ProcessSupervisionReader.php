<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Lifecycle\LifecycleSupervision;

/**
 * Which systemd unit owns this process, read from its cgroup.
 *
 * The detached processes this app spawns, through
 * {@see \App\Core\Background\BackgroundLauncher} and
 * {@see \App\Tasks\Execution\TaskWorkerLauncher}, inherit the cgroup of whoever spawned them
 * and nothing moves them out of it. Spawned from a web worker they land in the app's own
 * service and a `systemctl restart` cycles them with it. Spawned from an interactive
 * session, by hand or by a recycle descended from one, since `BackgroundRunner::recycle()`
 * execs its successor as its own child, they land in `ssh.service` and restarting the app
 * cannot reach them, so they keep serving the deployment with the code they started with.
 *
 * That failure is invisible from inside. The process runs, ticks, logs, holds its lease and
 * looks healthy, and the only symptom is that new code never takes effect, which reads as a
 * broken feature. It cost a full debugging session on 2026-07-27, where a scheduler in
 * `ssh.service` had outlived every restart of the day. Naming the owning unit in the startup
 * log turns that into one `grep`.
 *
 * It is Linux-only by nature, and everywhere else {@see owningUnit()} reports `unknown`,
 * which is the answer rather than a guess.
 */
final class ProcessSupervisionReader
{
    /** The cgroup file for the current process. */
    private const string DEFAULT_CGROUP_PATH = '/proc/self/cgroup';

    /** Reported when there is no cgroup to read, on Windows, macOS or a hidden procfs. */
    public const string UNKNOWN_UNIT = 'unknown';

    /**
     * Reported off Linux when the supervisor's marker is in the environment.
     *
     * There is no cgroup to consult on Windows, so whether restarting the app takes this
     * process with it is answered from the other end. The supervisor exports
     * {@see \App\Core\Lifecycle\LifecycleSupervision::SUPERVISED_ENV} before launching the
     * server, and a detached child inherits it, because
     * {@see \App\Core\Process\DetachedProcess} layers its extras over the parent's
     * environment. The marker's presence therefore means the supervised app spawned this
     * process, and its absence means it was started by hand.
     *
     * Only the reporting uses it. {@see isInteractiveSession()} stays Linux-only, because on
     * Windows a bare `php -S` run is the normal development shape and warning on every one
     * of those would report a fault at developers rather than catching the ghost on the
     * deployment.
     */
    public const string SUPERVISED_UNIT = 'supervised';

    /**
     * The units that mean this process descends from somebody's login rather than a managed
     * service: the ssh daemon, a systemd user manager, and the per-session scopes logind
     * creates.
     *
     * The match is conservative, because a false positive would report a fault on every
     * start. {@see UNKNOWN_UNIT} does not match, because no cgroup at all is the normal case
     * off Linux and says nothing about how the process was started.
     */
    private const array SESSION_UNIT_PATTERNS = [
        '/^ssh(d)?\.service$/',
        '/^user@\d+\.service$/',
        '/^session-\d+\.scope$/',
    ];

    public function __construct(
        private readonly string $cgroupPath = self::DEFAULT_CGROUP_PATH,
    ) {}

    /**
     * The systemd unit whose cgroup contains this process, such as `scripts.service` or
     * `ssh.service`, or {@see UNKNOWN_UNIT}.
     *
     * cgroup v2 writes a single `0::<path>` line and v1 writes several
     * `<id>:<ctrl>:<path>` lines. Both end in a path whose last `*.service` or `*.scope`
     * segment is the unit, so the last such segment is taken from whichever line is
     * available. A nested path such as `/system.slice/foo.service/bar.scope` names the
     * innermost owner, which a `systemctl restart` of `foo` still kills.
     */
    public function owningUnit(): string
    {
        if (!is_readable($this->cgroupPath)) {
            return $this->supervisorMarkerPresent() ? self::SUPERVISED_UNIT : self::UNKNOWN_UNIT;
        }

        $contents = @file_get_contents($this->cgroupPath);
        if ($contents === false || trim($contents) === '') {
            return $this->supervisorMarkerPresent() ? self::SUPERVISED_UNIT : self::UNKNOWN_UNIT;
        }

        $unit = self::UNKNOWN_UNIT;
        foreach (explode("\n", $contents) as $line) {
            foreach (explode('/', trim($line)) as $segment) {
                if (str_ends_with($segment, '.service') || str_ends_with($segment, '.scope')) {
                    $unit = $segment;
                }
            }
        }

        return $unit;
    }

    /**
     * Whether the supervisor advertised itself in this process's environment.
     *
     * It is read from the environment on every call rather than memoized. This class is
     * resolved once per container and a FrankenPHP worker never dies, so a cached answer
     * would outlive the fact it describes.
     */
    private function supervisorMarkerPresent(): bool
    {
        return trim((string) getenv(LifecycleSupervision::SUPERVISED_ENV)) !== '';
    }

    /**
     * Whether this process hangs off somebody's login session rather than a managed service.
     *
     * For a long-lived background process that is a defect. It outlives every restart of the
     * application it serves, because the application's unit cannot kill what is not in its
     * cgroup, and it keeps working, serving the deployment with the code it started with,
     * with no symptom other than deploys ceasing to take effect.
     *
     * Recovering needs a `kill`, and the app spawns the replacement, which puts it back in
     * the app's own unit. A hand-start from a session recreates the ghost, and
     * `BackgroundRunner::recycle()` then hands the session cgroup down to every successor.
     */
    public function isInteractiveSession(): bool
    {
        $unit = $this->owningUnit();
        foreach (self::SESSION_UNIT_PATTERNS as $pattern) {
            if (preg_match($pattern, $unit) === 1) {
                return true;
            }
        }

        return false;
    }
}
