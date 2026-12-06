<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Presence;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;

/**
 * Per-process, TTL-cached front end to the Mercure subscriptions API, which reports presence.
 *
 * A publish decision gated on whether anyone is watching a topic goes through here rather
 * than probing the hub directly. One probe result is cached per exact topic and reused until
 * its {@see PresenceTopicClass} TTL elapses, so a task that emits thousands of would-be
 * events for an unwatched topic performs at most one presence query per TTL window and no
 * publishes.
 *
 * A probe that cannot answer resolves to {@see PresenceState::Unknown}, and the caller's
 * {@see PresencePolicy} decides whether unknown means publish or suppress. The unknown state
 * is cached for {@see SettingsRegistry::MERCURE_PRESENCE_FAILURE_WINDOW_SECONDS}, stamped after
 * the probe returns, so a hub that does not answer costs one timed-out probe per topic per
 * window rather than one per event.
 *
 * Resolve as a singleton. The cache and the metric counters are per topic and are reset at
 * each run boundary through {@see resetForRun()}, so nothing leaks across jobs in a
 * long-lived worker.
 */
final class CachedMercurePresence
{
    /** @var array<string, array{state: PresenceState, at: float}> */
    private array $cache = [];

    private int $cacheHits = 0;
    private int $cacheMisses = 0;
    private int $queries = 0;
    private int $failures = 0;
    private int $published = 0;
    private int $suppressed = 0;

    public function __construct(
        private readonly MercurePresenceProbe $probe,
        private readonly MonotonicClock       $clock,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
    ) {}

    /** Closes the probe's kept connection to the hub, which the next query opens again. */
    public function closeConnection(): void
    {
        $this->probe->closeConnection();
    }

    /**
     * Whether an event for this topic should be published, given the topic's TTL class and
     * the caller's failure policy.
     */
    public function shouldPublish(string $topic, PresenceTopicClass $class, PresencePolicy $policy): bool
    {
        $permit = $policy->permitsPublish($this->presenceOf($topic, $class));

        if ($permit) {
            $this->published++;
        } else {
            $this->suppressed++;
        }

        return $permit;
    }

    /**
     * The cached presence state for an exact topic.
     */
    public function presenceOf(string $topic, PresenceTopicClass $class): PresenceState
    {
        $now = $this->clock->now();

        $entry = $this->cache[$topic] ?? null;
        if ($entry !== null && ($now - $entry['at']) < $this->ttlFor($entry['state'], $class)) {
            $this->cacheHits++;
            return $entry['state'];
        }

        $this->cacheMisses++;
        $state = $this->query($topic);

        // A failed probe is stamped when it returns. Stamped before, it would carry the
        // timeout it just waited out and could expire before the next event asks.
        $this->cache[$topic] = [
            'state' => $state,
            'at'    => $state === PresenceState::Unknown ? $this->clock->now() : $now,
        ];

        return $state;
    }

    /** How long a cached state answers, in seconds: the failure window for an unknown one. */
    private function ttlFor(PresenceState $state, PresenceTopicClass $class): float
    {
        return $state === PresenceState::Unknown
            ? (float) SettingsRegistry::MERCURE_PRESENCE_FAILURE_WINDOW_SECONDS
            : $class->ttlSeconds();
    }

    private function query(string $topic): PresenceState
    {
        $this->queries++;

        $result = $this->probe->hasSubscribers($topic)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->failures++;
            return PresenceState::Unknown;
        }

        return $result->getValue() === true ? PresenceState::Present : PresenceState::Absent;
    }

    /**
     * Clear all cached presence and reset metric counters at a run boundary.
     *
     * A long-lived worker reuses this singleton across jobs, so without the reset one job's
     * presence snapshot and counters reach the next.
     */
    public function resetForRun(): void
    {
        $this->cache = [];
        $this->cacheHits = 0;
        $this->cacheMisses = 0;
        $this->queries = 0;
        $this->failures = 0;
        $this->published = 0;
        $this->suppressed = 0;
    }

    /**
     * Emit one aggregated debug line for the counters and reset them.
     *
     * Called at run boundaries, so a whole job contributes one presence-metrics summary
     * rather than a line per event. The cache is left intact.
     */
    public function flushMetrics(string $context = ''): void
    {
        $snapshot = $this->metricsSnapshot();
        if (array_sum($snapshot) === 0) {
            return;
        }

        $label = $context !== '' ? ' (' . $context . ')' : '';
        $this->logger->debug(sprintf(
            'Metrics%s: hits=%d misses=%d queries=%d failures=%d published=%d suppressed=%d.',
            LogText::name($label),
            $snapshot['cache_hits'],
            $snapshot['cache_misses'],
            $snapshot['queries'],
            $snapshot['failures'],
            $snapshot['published'],
            $snapshot['suppressed'],
        ), LogCategory::forClass(self::class));

        $this->cacheHits = 0;
        $this->cacheMisses = 0;
        $this->queries = 0;
        $this->failures = 0;
        $this->published = 0;
        $this->suppressed = 0;
    }

    /**
     * @return array{cache_hits: int, cache_misses: int, queries: int, failures: int, published: int, suppressed: int}
     */
    public function metricsSnapshot(): array
    {
        return [
            'cache_hits'   => $this->cacheHits,
            'cache_misses' => $this->cacheMisses,
            'queries'      => $this->queries,
            'failures'     => $this->failures,
            'published'    => $this->published,
            'suppressed'   => $this->suppressed,
        ];
    }
}
