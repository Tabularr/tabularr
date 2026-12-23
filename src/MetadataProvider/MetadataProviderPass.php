<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Utils\Cast;
use App\MetadataProvider\Repositories\MetadataProviderPassRepository;

/**
 * One pass of a metadata provider over its titles, which a refused key, a run of network
 * failures, a run of server errors, or a run of requests still rate limited after their retries
 * ends.
 *
 * The caller makes one per pass and hands it to every port call, so the count starts over
 * with each pass rather than living on a long-lived service. An ended pass stays ended. The pass
 * also holds the failures that came while a run of server errors was open, see
 * {@see failuresToCount()}.
 * An adapter records every answer it gets, a 429 it retries included, so the pass also counts
 * the answers and the 429s that {@see MetadataProviderPassRepository} keeps per connection.
 */
final class MetadataProviderPass
{
    private int $answers = 0;

    private int $throttledAnswers = 0;

    private int $consecutiveNetworkFailures = 0;

    private int $consecutiveRateLimited = 0;

    private int $consecutiveServerErrors = 0;

    private ?MetadataProviderFailure $endedBy = null;

    /** Why the latest request that got no answer failed, or null when every request was answered. */
    private ?ConnectionFailure $networkFailure = null;

    /** @var list<int> The titles answered with a failure while a run of server errors was open. */
    private array $heldFailures = [];

    private bool $stopped = false;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $stopWhen = null;

    /**
     * Records an answer of any status, which breaks a run of network failures. A status other
     * than 429 also breaks a run of rate-limited requests.
     *
     * A status of 500 or higher is the provider failing rather than answering for a title, so a
     * run of them as long as the registry's limit ends the pass as a provider that stopped
     * answering, and the titles not yet asked stay owed without a failure counted against them.
     * A 429 neither adds to that run nor breaks it, because it says only that the provider is busy.
     */
    public function recordAnswer(int $status = 200): void
    {
        $this->answers++;
        $this->consecutiveNetworkFailures = 0;
        if ($status === 429) {
            $this->throttledAnswers++;

            return;
        }
        $this->consecutiveRateLimited = 0;
        if ($status < 500) {
            $this->consecutiveServerErrors = 0;

            return;
        }
        $this->consecutiveServerErrors++;
        if ($this->consecutiveServerErrors >= SettingsRegistry::METADATA_PROVIDER_SERVER_ERROR_LIMIT) {
            $this->endedBy ??= MetadataProviderFailure::Unreachable;
        }
    }

    /**
     * Takes the titles the provider just answered with a failure and gives back the ones whose
     * failure counts now.
     *
     * A failure that comes while a run of server errors is open is held, because the run may grow
     * until it ends the pass, and then the provider failed rather than the title, so those titles stay
     * owed with no failure counted, as the titles the pass never asked do. A held failure counts once
     * an answer breaks the run, when the pass ends for any other reason, or when `$passEnds` says the
     * pass ran to its end. A pass that ends because the provider stopped answering counts none.
     *
     * @param list<int> $titleIds
     * @return list<int>
     */
    public function failuresToCount(array $titleIds, bool $passEnds = false): array
    {
        $this->heldFailures = array_values(array_unique([...$this->heldFailures, ...$titleIds]));
        if ($this->endedBy === MetadataProviderFailure::Unreachable) {
            $this->heldFailures = [];

            return [];
        }
        if (!$passEnds && $this->consecutiveServerErrors > 0 && !$this->isOver()) {
            return [];
        }
        $count = $this->heldFailures;
        $this->heldFailures = [];

        return $count;
    }

    /** Records a request still answered 429 after its retries, and ends the pass at the limit. */
    public function recordRateLimited(): void
    {
        $this->consecutiveRateLimited++;
        if ($this->consecutiveRateLimited >= SettingsRegistry::METADATA_PROVIDER_RATE_LIMITED_REQUEST_LIMIT) {
            $this->endedBy ??= MetadataProviderFailure::RateLimited;
        }
    }

    /**
     * Records a request that got no answer, and ends the pass at the limit. The kind says why,
     * such as nothing accepting connections at the provider's address, which a task's message
     * names when the pass ended because the provider did not answer.
     */
    public function recordNetworkFailure(?ConnectionFailure $kind = null): void
    {
        $this->networkFailure = $kind ?? ConnectionFailure::NoAnswer;
        $this->consecutiveNetworkFailures++;
        if ($this->consecutiveNetworkFailures >= SettingsRegistry::METADATA_PROVIDER_NETWORK_FAILURE_LIMIT) {
            $this->endedBy ??= MetadataProviderFailure::Unreachable;
        }
    }

    /** Records a 401 or 403, which ends the pass because every later request would get one. */
    public function recordKeyRefused(): void
    {
        $this->endedBy ??= MetadataProviderFailure::KeyRefused;
    }

    /**
     * Ends the pass for a reason that says nothing about the provider: its scan stopped, or the
     * database refused to write its answers, as it does on a full disk. The pass sends nothing
     * more, and its end is not recorded.
     */
    public function stop(): void
    {
        $this->stopped = true;
    }

    /**
     * Stops the pass as {@see stop()} does once the condition holds, which every check of
     * {@see isOver()} asks. A scan's provider lane passes whether its scan was canceled.
     *
     * @param \Closure(): bool $condition
     */
    public function stopWhen(\Closure $condition): void
    {
        $this->stopWhen = $condition;
    }

    /**
     * Whether the pass asks for no more. The answer changes as requests are answered and as the
     * scan that runs it is stopped.
     *
     * @phpstan-impure
     */
    public function isOver(): bool
    {
        if (!$this->stopped && $this->stopWhen !== null && ($this->stopWhen)()) {
            $this->stopped = true;
        }

        return $this->endedBy !== null || $this->stopped;
    }

    /** Whether {@see stop()} ended the pass, rather than the provider. */
    public function isStopped(): bool
    {
        return $this->stopped;
    }

    /** The answers the provider gave in this pass, of any status. */
    public function answers(): int
    {
        return $this->answers;
    }

    /**
     * The answers that were not 429, so a request a retry outlasted counts once. A pass counts
     * the requests an adapter sends on its own, such as a feed's pages, by this count's growth.
     */
    public function answeredRequests(): int
    {
        return $this->answers - $this->throttledAnswers;
    }

    /** The answers that were 429, each retry's answer counted on its own. */
    public function throttledAnswers(): int
    {
        return $this->throttledAnswers;
    }

    /** What ended the pass, or null while it runs. */
    public function endedBy(): ?MetadataProviderFailure
    {
        return $this->endedBy;
    }

    /**
     * Why the provider could not be read, when it ended the pass by not answering or by refusing
     * the key, as the sentence every connection uses words it, or null when the pass runs or
     * ended another way. A pass a run of server errors ended answered with errors of its own.
     */
    public function connectionFailure(): ?ConnectionFailure
    {
        return match ($this->endedBy) {
            MetadataProviderFailure::KeyRefused => ConnectionFailure::CredentialRefused,
            MetadataProviderFailure::Unreachable => $this->consecutiveNetworkFailures > 0 ? ($this->networkFailure ?? ConnectionFailure::NoAnswer) : ConnectionFailure::ServiceError,
            default => null,
        };
    }

    /**
     * {@see connectionFailure()}, and also why the provider could not be read when the pass has
     * not ended but none of its requests got an answer, which is how a few requests to a provider
     * that is down end before they reach the count that ends a pass.
     */
    public function unansweredFailure(): ?ConnectionFailure
    {
        return $this->connectionFailure()
            ?? ($this->answers === 0 && $this->consecutiveNetworkFailures > 0 ? ($this->networkFailure ?? ConnectionFailure::NoAnswer) : null);
    }

    /**
     * The pass's counts and how it ended, which a scan's provider lane saves when it ends its
     * process to wait, so the lane that starts again counts on from them. The condition
     * {@see stopWhen()} set is not saved, because it belongs to the process that set it.
     *
     * @return array{answers: int, throttled: int, networkFailures: int, rateLimited: int, serverErrors: int, endedBy: ?string, stopped: bool, heldFailures: list<int>}
     */
    public function toSaved(): array
    {
        return [
            'answers' => $this->answers,
            'throttled' => $this->throttledAnswers,
            'networkFailures' => $this->consecutiveNetworkFailures,
            'rateLimited' => $this->consecutiveRateLimited,
            'serverErrors' => $this->consecutiveServerErrors,
            'endedBy' => $this->endedBy?->name,
            'stopped' => $this->stopped,
            'heldFailures' => $this->heldFailures,
        ];
    }

    /**
     * The pass {@see toSaved()} saved.
     *
     * @param array<array-key, mixed> $saved
     */
    public static function fromSaved(array $saved): self
    {
        $pass = new self();
        $pass->answers = max(0, Cast::toInt($saved['answers'] ?? 0));
        $pass->throttledAnswers = max(0, Cast::toInt($saved['throttled'] ?? 0));
        $pass->consecutiveNetworkFailures = max(0, Cast::toInt($saved['networkFailures'] ?? 0));
        $pass->consecutiveRateLimited = max(0, Cast::toInt($saved['rateLimited'] ?? 0));
        $pass->consecutiveServerErrors = max(0, Cast::toInt($saved['serverErrors'] ?? 0));
        $pass->endedBy = MetadataProviderFailure::named(Cast::toString($saved['endedBy'] ?? ''));
        $pass->stopped = ($saved['stopped'] ?? false) === true;
        $pass->heldFailures = Cast::toPositiveIntList($saved['heldFailures'] ?? []);

        return $pass;
    }
}
