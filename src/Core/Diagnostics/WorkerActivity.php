<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\Deployment\MercureHubIdentity;
use App\Core\Net\SecretPath;
use App\Core\Utils\MonotonicClock;

/**
 * One worker's identity, and how long it has been idle.
 *
 * {@see MemoryReclaimer} can only be triggered from outside the process, because a worker
 * runs PHP only while serving a request and an in-process idle timer could fire only on the
 * request that ends the idle period, as that class's docblock says. Something outside has to
 * ask. An outside caller cannot know whether the worker its request landed on is idle,
 * because FrankenPHP routes to whichever worker is free and an idle app is not the same
 * claim as a worker that has served nothing recently. The outside caller therefore supplies
 * the policy, which is a threshold, and the worker supplies the fact, from its own clock. A
 * worker that just served a folder view refuses the release however confidently the caller
 * asserts the app is idle.
 *
 * Activity is a person using the app: opening or reloading a page, a click, typing, a dialog
 * that opens, a scroll that loads rows, or an action. {@see countsAsActivity()} holds the
 * policy, and {@see \App\Web\WebKernel} consults it before calling {@see stampRequest()}.
 * Machines calling are excluded, such as the release probe at {@see RELEASE_PROBE_PATH} and
 * the uptime probe at `/api/health`, and so is every request a page sends by itself, which
 * carries {@see SENT_BY_PAGE_HEADER}: a live update's refresh, a timer's request, and any other
 * request no person started. Each would keep the workers active without anyone using the app,
 * and an open tab whose task activity refreshes with every live update would keep them so for
 * as long as a task runs.
 *
 * A release marker records more than a timestamp could. Idleness is monotonic, so once a
 * worker crosses the threshold it stays across it until traffic returns, and a caller
 * polling every 30 seconds would re-release a worker with nothing left to give.
 * {@see markReleased()} records that this worker has answered, and
 * {@see hasReleasedSinceLastRequest()} makes any further attempt a no-op until real traffic
 * invalidates it. That check lives here for the reason the idle check does: it is a fact
 * about this process and only this process holds it.
 *
 * A worker that has served nothing since it started counts as released already, because it
 * holds only what its start built, which a release or a restart would build again. So a worker
 * that restarted after an idle release refuses the next idle probes until it serves a page, and
 * the idle release does not restart it again and again while Tabularr sits idle.
 *
 * {@see askRestart()} records that the worker restarts once the request it is serving has been
 * answered, which `web/index.php` reads after each request, because only ending the worker's
 * script gives the operating system back the memory the worker holds.
 *
 * It resolves as a singleton. Every field is a process-lifetime fact, the identity and this
 * process's own activity history, rather than request-scoped state, so a long-lived object
 * is correct here. Under a one-request-per-process runtime, whether the CLI, classic mode or
 * the dev server, each request gets a fresh instance that reports itself idle since boot,
 * which is true.
 */
final class WorkerActivity
{
    /**
     * The release probe the idle auto-release sends to each worker, with the internal
     * `system:memory` token. The UI's button has its own route, which releases
     * unconditionally.
     */
    public const string RELEASE_PROBE_PATH = '/ui/system/memory/idle-release';

    /**
     * The presence note a page sends once a minute while a person acts in it and nothing of the
     * person's has reached the server, such as while the person types a long text into a dialog's
     * form or watches a video the browser has already loaded. It answers with nothing and counts as
     * use like any request a person starts. `web/assets/js/app/page-sent-requests.js` sends it.
     */
    public const string PRESENCE_PATH = '/ui/system/presence';

    /**
     * The request header a page sets on a request it sends by itself, with no person acting in
     * it just before. `web/assets/js/app/page-sent-requests.js` sets it on every request HTMX
     * sends and every `fetch()` the page makes, so a request without it is a person's.
     */
    public const string SENT_BY_PAGE_HEADER = 'X-Tabularr-Sent-By-Page';

    /** How many bytes of randomness the worker id carries, which tells a handful of workers apart. */
    private const int WORKER_ID_BYTES = 8;

    /**
     * Whether a request to `$path` counts as activity for the idle clock, where `$sentByPage` is
     * the request's {@see SENT_BY_PAGE_HEADER} and `$accept` its Accept header, each null when the
     * request carries none.
     *
     * A request a page sent by itself is excluded, because nobody started it. The page's own
     * opening, a click, and the other things a person does send their requests without the
     * header, so they count. A picture a page loads is excluded too, such as a title's fanart in
     * a row a live update drew again, because it is part of a page and cannot carry the header,
     * and the page it belongs to already counted when a person opened it. Every browser asks for
     * an image with an Accept header that begins with `image/`, over plain HTTP as well, while
     * the same address opened in a tab of its own asks for HTML and a playing video asks for
     * anything, so both of those count. `Sec-Fetch-Dest` would name the image too, but a browser
     * sends it only to a secure origin, and most installs are reached over plain HTTP.
     *
     * Machines calling rather than people using the app are excluded too:
     *
     *  - {@see RELEASE_PROBE_PATH}. Counting it would make the first call of a fanout mark
     *    whichever worker answered as busy, and no second worker could be released;
     *  - `/api/v1/*` and `/hooks/*`, where scripts and webhooks such as Sonarr's arrive. The
     *    work they start runs in task subprocesses rather than in this worker's caches;
     *  - `/api/health`, the uptime probe listed in
     *    {@see \App\Web\Security\PublicRouteRegistry}. It is public so a monitor can poll it
     *    around the clock, and a 30-second poll would keep every worker active, so the idle
     *    release would never fire on a monitored deployment;
     *  - `/ui/system/tray-activity`, which the Windows tray asks every few seconds for as
     *    long as it runs;
     *  - {@see SecretPath::PREFIX}, which Plex asks for as long as it refreshes a library;
     *  - {@see MercureHubIdentity::RENEW_PATH}, which an open page asks every 20 minutes
     *    whether anybody is looking at it.
     *
     * It is static so the kernel can ask without resolving the singleton on an excluded path.
     */
    public static function countsAsActivity(string $path, ?string $sentByPage, ?string $accept): bool
    {
        return ($sentByPage === null || $sentByPage === '')
            && !str_starts_with(strtolower(ltrim((string) $accept)), 'image/')
            && !str_starts_with($path, '/api/v1/')
            && !str_starts_with($path, '/hooks/')
            && $path !== '/api/health'
            && $path !== '/ui/system/tray-activity'
            && $path !== SecretPath::PREFIX
            && $path !== MercureHubIdentity::RENEW_PATH
            && $path !== self::RELEASE_PROBE_PATH;
    }

    private ?string $workerId = null;

    /** When this process last served a counted request, or null until the first one. */
    private ?float $lastRequestAt = null;

    /**
     * Whether a release has happened with no request since.
     *
     * It is a flag set by one event and cleared by the other, rather than a second timestamp
     * compared against {@see $lastRequestAt}. The two can land in the same clock reading, and
     * a comparison cannot then tell a release followed by a request from a request followed
     * by a release, which are opposite answers. The question is about ordering, so ordering
     * is what is recorded.
     */
    private bool $releasedSinceLastRequest = true;

    /** Whether the worker restarts once the request it is serving has been answered. */
    private bool $restartAsked = false;

    /** The monotonic reading taken at construction, which is the floor for the idle clock. */
    private readonly float $startedAt;

    public function __construct(private readonly MonotonicClock $clock)
    {
        $this->startedAt = $this->clock->now();
    }

    /**
     * A random per-process identifier, stable for the life of the worker.
     *
     * The fanout caller uses it to tell a third worker from the router returning it to the
     * same one, which is the only way to know when every worker in the pool has been asked.
     * It is random rather than a PID, because it has to be meaningful to a caller that cannot
     * see the process table and must not disclose one.
     */
    public function workerId(): string
    {
        if ($this->workerId === null) {
            $this->workerId = bin2hex(random_bytes(self::WORKER_ID_BYTES));
        }

        return $this->workerId;
    }

    /**
     * Records that this worker served a request that counts as activity.
     *
     * It also invalidates any previous release, because the request may have refilled the
     * cache and the worker is a candidate again.
     */
    public function stampRequest(): void
    {
        $this->lastRequestAt = $this->clock->now();
        $this->releasedSinceLastRequest = false;
    }

    /**
     * Records that the worker restarts once the request it is serving has been answered, so the
     * memory it holds goes back to the operating system. FrankenPHP starts the worker's script
     * again, and a request that arrives meanwhile waits for a worker rather than fail.
     */
    public function askRestart(): void
    {
        $this->restartAsked = true;
    }

    /** Whether {@see askRestart()} asked the worker to restart after the request it is serving. */
    public function restartAsked(): bool
    {
        return $this->restartAsked;
    }

    /** Records that this worker has handed its cached memory back. */
    public function markReleased(): void
    {
        $this->releasedSinceLastRequest = true;
    }

    /**
     * The seconds since the last counted request, or since boot for a worker that has never
     * served one.
     *
     * A process that has served nothing has been idle for its whole life, and saying so lets
     * a pool member the router never reaches still be reclaimed.
     */
    public function idleSeconds(): float
    {
        return max(0.0, $this->clock->now() - ($this->lastRequestAt ?? $this->startedAt));
    }

    /**
     * Whether a release has happened with no activity since, which means there is nothing
     * new to give back.
     */
    public function hasReleasedSinceLastRequest(): bool
    {
        return $this->releasedSinceLastRequest;
    }
}
