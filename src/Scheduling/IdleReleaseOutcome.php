<?php

declare(strict_types=1);

namespace App\Scheduling;

/**
 * What one {@see IdleMemoryReleaser::releaseIfIdle()} pass did, which is usually nothing.
 *
 * The common outcome is a skip, and the reason for the skip carries the diagnostic value.
 * "Someone used the app a minute ago", "the web tier could not be reached" and "every
 * worker is already empty" are three different accounts of why an idle app still holds
 * 600 MB, and a bare "did not release" tells them apart in none of the three.
 */
final readonly class IdleReleaseOutcome
{
    /** The feature is switched off in Settings. */
    public const string REASON_DISABLED = 'disabled';
    /** A classic deployment, where the process dies with the request and nothing accumulates. */
    public const string REASON_NOT_WORKER_MODE = 'not-worker-mode';
    /**
     * No server of this install serves the data root, because no Caddyfile is rendered into it,
     * as on a development data root. The default port such a root names is the port of a
     * Tabularr installed on the same computer, whose workers are not this install's to release.
     */
    public const string REASON_NO_SERVER = 'no-server';
    /** The install waits for its claim code, so no worker has served the app to anyone. */
    public const string REASON_UNCLAIMED = 'unclaimed';
    /** The web tier served a counted request inside the idle window. */
    public const string REASON_RECENT_ACTIVITY = 'recent-activity';
    /** The tier is past its idle window and at least one worker was asked. */
    public const string REASON_FANNED_OUT = 'fanned-out';
    /**
     * A previous pass drained every worker and the tier has served nothing since, so
     * there is nothing to ask. This is the steady state of an idle night. Without it
     * every 30-second tick fans out anyway, and each probe costs a loopback request and
     * a `last_used_at` write.
     */
    public const string REASON_DRAINED = 'drained';
    /**
     * The last pass could not reach the web tier at all, and the stand-down that failure
     * earned has not elapsed. It differs from "drained", which means every worker
     * answered and had nothing left to give. This one means nobody answered.
     */
    public const string REASON_UNREACHABLE = 'unreachable';

    public function __construct(
        public string $reason,
        /** Distinct workers that answered at all. */
        public int $workersAsked = 0,
        /** How many of those workers handed memory back. */
        public int $workersReleased = 0,
        /** Calls that failed outright, such as a web tier that is down or a rejected token. */
        public int $errors = 0,
        /**
         * Release calls made. The gap between this and {@see $workersAsked} is the
         * diagnostic, because a probe count far above the distinct worker count is the
         * signature of a fanout that cannot reach past the worker answering it.
         */
        public int $probes = 0,
        /**
         * How many of the workers that released restart once they answer, which gives back the
         * memory the trim cannot, an amount no worker can measure of itself.
         */
        public int $workersRestarting = 0,
        /**
         * The web server's memory in bytes before the first probe, or null where it could not be
         * read. It is the whole process, which holds every worker, so it is the one figure no
         * worker's own answer can give, because the workers release at the same moment.
         */
        public ?int $webBytesBefore = null,
        /**
         * The web server's memory in bytes once the workers that restart are back, or null where
         * it could not be read.
         */
        public ?int $webBytesAfter = null,
    ) {}

    /** Whether this pass got anything back, which is the one test for something happening. */
    public function didRelease(): bool
    {
        return $this->workersReleased > 0;
    }
}
