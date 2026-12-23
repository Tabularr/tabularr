<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

use App\Config\SettingsRegistry;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Http\SystemCertificateStore;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\ServerPortCheck;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PerfTrace;

/**
 * Low-level Mercure transport: JWT signing, loopback resolution, cURL, retry.
 *
 * This is the one place that reads connection settings, from the injected
 * {@see MercureSettings} and never from getenv().
 *
 * The class is resolved as a singleton; see {@see \App\Kernel\Bootstrap}. It holds a
 * persistent cURL handle reused across every publish, so the process keeps a warm
 * keep-alive connection to the hub instead of opening a fresh TCP or TLS connection per
 * event. That is the difference between one connection and thousands during a large scan or
 * batch task. cURL handles are process-local, so each worker keeps its own and nothing is
 * shared across workers.
 *
 * Publishing is best-effort and never slows the work that triggered it. A short connect
 * timeout plus a self-healing circuit breaker degrades an unreachable hub to no live update
 * almost at once, rather than costing up to
 * {@see \App\Config\SettingsRegistry::MERCURE_TRANSPORT_TIMEOUT_SECONDS} seconds per event.
 */
final class MercureTransport
{
    /** Reused cURL handle, kept warm for keep-alive across publishes and replaced as {@see handle()} says. */
    private ?\CurlHandle $curl = null;

    /** When the reused handle was made, on the monotonic clock. */
    private float $curlMadeAt = 0.0;

    /** The {@see SystemCertificateStore::trustedRootsStamp()} the reused handle was made under. */
    private string $curlRootsStamp = '';

    /** Consecutive connectivity failures, meaning a curl error or no response. */
    private int $consecutiveFailures = 0;

    /** When the first of those failures was, on the monotonic clock. */
    private float $firstFailureAt = 0.0;

    /** Unix timestamp until which the circuit stays open. 0.0 means closed. */
    private float $circuitOpenUntil = 0.0;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly MercureSettings $settings,
        private readonly LoggerInterface $logger,
        private readonly ServerPortCheck $portCheck,
        /** The file of trusted roots whose changes replace the handle, and null is the ini's `curl.cainfo`. */
        private readonly ?string $trustedRootsFile = null,
    ) {}

    /**
     * Closes the kept connection to the hub. The hub closes an idle keep-alive connection from
     * its side, and the socket then waits in CLOSE-WAIT until this side closes it too, so a task
     * worker closes it after each run. The next publish opens a new one.
     */
    public function closeConnection(): void
    {
        $this->curl = null;
    }

    /**
     * Publish an event payload to every topic that shares it.
     *
     * A Mercure update carries a list of topics, and the hub delivers it to a subscriber
     * once however many of them that subscriber is subscribed to. Sending the same payload
     * again per topic is what delivered it twice to a page holding both, which a task
     * monitor does: it subscribes to the job's topic and to the global one at the same
     * time.
     *
     * @param list<string> $topics
     * @param array<string, mixed> $event
     * @return Result<null>
     */
    public function publish(array $topics, array $event): Result
    {
        $perfMark = PerfTrace::mark();
        try {
            return $this->publishInner($topics, $event);
        } finally {
            PerfTrace::add('mercure_publish', $perfMark);
        }
    }

    /**
     * @param list<string> $topics
     * @param array<string, mixed> $event
     * @return Result<null>
     */
    private function publishInner(array $topics, array $event): Result
    {
        if ($topics === []) {
            return Result::noOp('No topic to publish to.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if (!$this->settings->enabled) {
            return Result::noOp('Publishing disabled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $topicLabel = implode(', ', $topics);

        $hubUrl = $this->settings->hubUrl;
        $eventType = Cast::toString($event['event_type'] ?? '');
        $eventTypeLabel = $eventType !== '' ? $eventType : 'message';

        if ($hubUrl === '') {
            $this->logger->warning('Skipping publish: hub URL is empty (topic=' . LogText::name($topicLabel) . ', event_type=' . LogText::name($eventTypeLabel) . ').', LogChannel::MERCURE_DIAGNOSTICS);
            return Result::noOp('Hub URL not configured; skipping publish.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Circuit breaker: a hub that has been failing is skipped fast, so a scan or task is
        // never throttled by a dead hub. It self-heals after the cooldown.
        if ($this->isCircuitOpen()) {
            return Result::noOp('Circuit open (hub unreachable); skipping publish.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $jwt = $this->acquireJwt();
        if ($jwt === '') {
            $this->logger->warning('Skipping publish: no JWT or publisher key (topic=' . LogText::name($topicLabel) . ', event_type=' . LogText::name($eventTypeLabel) . ').', LogChannel::MERCURE_DIAGNOSTICS);
            return Result::noOp('No JWT or publisher key; skipping publish.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // An update is shown, and a file's name that is not UTF-8 would stop all of it.
        $payload = Json::encodeDisplayValue($event);
        if ($payload === null) {
            return Result::invalidJsonFailure('Failed to encode event payload.')->withCategory(LogCategory::forClass(self::class));
        }

        // Built by hand rather than with http_build_query, which indexes a repeated field
        // as topic[0]=. The hub reads a repeated bare `topic`, which is what carries more
        // than one topic on one update.
        $fields = [];
        foreach ($topics as $topic) {
            $fields[] = 'topic=' . urlencode($topic);
        }
        $fields[] = 'data=' . urlencode($payload);
        if ($eventType !== '') {
            $fields[] = 'type=' . urlencode($eventType);
        }
        $postFields = implode('&', $fields);
        if ($postFields === '') {
            return Result::runtimeFailure('Empty publish payload.')->withCategory(LogCategory::forClass(self::class));
        }

        $outcome = $this->executeRequest($hubUrl, $postFields, $jwt);
        if ($outcome === null) {
            return Result::runtimeFailure('Failed to initialize cURL.')->withCategory(LogCategory::forClass(self::class));
        }

        // A transport-level failure means the hub could not be reached, so it counts toward
        // the circuit breaker and repeated unreachability trips it.
        // A refusal from the server's own hub is a start or a stop, and only the breaker
        // warns when it lasts. See MercureSettings::ownHubIsNotListening().
        if ($outcome['response'] === false || $outcome['error'] !== '') {
            $ownHubIsNotListening = $this->settings->ownHubIsNotListening($outcome['errno']);
            $this->recordConnectivityFailure($ownHubIsNotListening);
            $level = $ownHubIsNotListening ? LogLevel::Debug : LogLevel::Warning;
            $this->logger->log($level, 'cURL publish failure (topic=' . LogText::name($topicLabel) . ', event_type=' . LogText::name($eventTypeLabel) . '): ' . $outcome['error'], LogChannel::MERCURE_DIAGNOSTICS);
            return Result::runtimeFailure('Publish failed: ' . $outcome['error'], $level)->withCategory(LogCategory::forClass(self::class));
        }

        $code = $outcome['code'];

        // A 404 or 405 is retried with the slash variant of the hub URL.
        if ($code === 404 || $code === 405) {
            $alternateUrl = str_ends_with($hubUrl, '/') ? rtrim($hubUrl, '/') : ($hubUrl . '/');
            if ($alternateUrl !== '' && $alternateUrl !== $hubUrl) {
                $retry = $this->executeRequest($alternateUrl, $postFields, $jwt);
                if ($retry !== null && $retry['response'] !== false && $retry['error'] === '') {
                    if ($retry['code'] < 400) {
                        $this->resetCircuit();
                        return Result::success('Event published to topic ' . LogText::name($topicLabel) . ' (slash retry).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                    }
                    $code = $retry['code'];
                }
            }
        }

        // The hub answered, even with an error code, so connectivity is healthy and the
        // breaker resets. A 4xx or 5xx is a configuration or routing problem rather than an
        // outage, and stays visible in the diagnostics.
        $this->resetCircuit();

        if ($code >= 400) {
            $response = $outcome['response'];
            $bodySnippet = is_string($response) ? trim(substr($response, 0, 500)) : '';
            $this->logger->warning('Hub rejected publish (url=' . UrlRedactor::redact($hubUrl) . ', topic=' . LogText::name($topicLabel) . ', event_type=' . LogText::name($eventTypeLabel) . ', http=' . $code . ', body=' . ($bodySnippet !== '' ? $bodySnippet : 'empty') . ').', LogChannel::MERCURE_DIAGNOSTICS);
            return Result::runtimeFailure('Hub rejected event with HTTP ' . $code, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Event published to topic ' . LogText::name($topicLabel) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Perform one HTTP publish over the reused cURL handle.
     *
     * @param non-empty-string $url target hub URL
     * @param non-empty-string $postFields url-encoded POST body
     * @return array{response: string|false, error: string, errno: int, code: int}|null null only when a cURL handle could not be created.
     */
    private function executeRequest(string $url, string $postFields, #[\SensitiveParameter] string $jwt): ?array
    {
        $ch = $this->handle();
        if ($ch === null) {
            return null;
        }

        // Reset per-request options but keep the handle's connection cache, so the
        // keep-alive connection to the hub is reused across calls.
        curl_reset($ch);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $jwt,
            'Content-Type: application/x-www-form-urlencoded',
        ]);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, SettingsRegistry::MERCURE_TRANSPORT_CONNECT_TIMEOUT_MS);
        curl_setopt($ch, CURLOPT_TIMEOUT, SettingsRegistry::MERCURE_TRANSPORT_TIMEOUT_SECONDS);
        // A hub at an https address trusts what Windows trusts, as every handle does.
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, SystemCertificateStore::sslOptions());
        // The handle serves every publish, so it reads the trusted roots again as often as the
        // supervisor writes them, rather than keeping what it read for libcurl's 24 hours.
        curl_setopt($ch, CURLOPT_CA_CACHE_TIMEOUT, SystemCertificateStore::CA_CACHE_SECONDS);
        $refusal = null;
        curl_setopt($ch, CURLOPT_PREREQFUNCTION, $this->portCheck->hook(OutboundDestinationPolicy::alwaysRefusedHook($refusal), $refusal));

        if ($this->settings->isLoopbackHub()) {
            curl_setopt($ch, CURLOPT_PROXY, '');
            if (defined('CURLOPT_NOPROXY')) {
                curl_setopt($ch, CURLOPT_NOPROXY, 'localhost,127.0.0.1,::1');
            }
        }

        $response = curl_exec($ch);
        $error = $refusal ?? curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return [
            'response' => is_string($response) ? $response : false,
            'error'    => $error,
            'errno'    => curl_errno($ch),
            'code'     => $code,
        ];
    }

    /**
     * The reused cURL handle, replaced with a new one once it is
     * {@see SystemCertificateStore::CA_CACHE_SECONDS} old, and as soon as the file of trusted roots
     * was written again, which {@see SystemCertificateStore::trustedRootsStamp()} tells.
     *
     * libcurl resumes the TLS session the handle holds with a hub at an https address, and a
     * resumed session is not checked against the trusted roots again, so a hub whose root was
     * removed from Windows would stay trusted on this handle for as long as libcurl resumes it.
     * A new handle makes the full handshake, which checks the hub against the roots as they are
     * then. The supervisor writes the file within a minute of the change, and the next publish
     * after that write makes a new handle, so a removed root stops the hub within about a minute.
     * The age keeps the same bound where no supervisor writes the file, at the cost of one full
     * handshake a minute. Turning the session cache off would cost one on every publish. A hub at
     * an http address gets a new handle on the same schedule, which costs one new connection a
     * minute and keeps one rule for every hub.
     */
    private function handle(): ?\CurlHandle
    {
        $now = $this->monotonicClock->now();
        $rootsStamp = SystemCertificateStore::trustedRootsStamp($this->trustedRootsFile);
        if ($this->curl instanceof \CurlHandle
            && $now - $this->curlMadeAt < SystemCertificateStore::CA_CACHE_SECONDS
            && $rootsStamp === $this->curlRootsStamp
        ) {
            return $this->curl;
        }

        $this->curl = null;
        $ch = curl_init();
        if ($ch === false) {
            return null;
        }

        $this->curl = $ch;
        $this->curlMadeAt = $now;
        $this->curlRootsStamp = $rootsStamp;
        return $this->curl;
    }

    /**
     * Whether the breaker is suppressing publishes. It closes itself and resets the failure
     * count once the cooldown window elapses, so the next publish probes the hub again.
     */
    private function isCircuitOpen(): bool
    {
        if ($this->circuitOpenUntil === 0.0) {
            return false;
        }

        if ($this->monotonicClock->now() >= $this->circuitOpenUntil) {
            $this->circuitOpenUntil = 0.0;
            $this->consecutiveFailures = 0;
            return false;
        }

        return true;
    }

    /**
     * Counts one failure to reach the hub, and opens the circuit at the threshold. The server's own
     * hub refuses connections until the server listens, which several updates in one moment of a
     * start would count as an outage, so its refusals open the circuit only once they have lasted
     * {@see SettingsRegistry::MERCURE_TRANSPORT_OWN_HUB_START_SECONDS}.
     */
    private function recordConnectivityFailure(bool $ownHubIsNotListening): void
    {
        $now = $this->monotonicClock->now();
        if ($this->consecutiveFailures === 0) {
            $this->firstFailureAt = $now;
        }
        $this->consecutiveFailures++;
        if ($this->consecutiveFailures < SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD) {
            return;
        }
        if ($ownHubIsNotListening && $now - $this->firstFailureAt < SettingsRegistry::MERCURE_TRANSPORT_OWN_HUB_START_SECONDS) {
            return;
        }

        $this->circuitOpenUntil = $now + SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_COOLDOWN_SECONDS;
        $this->logger->warning(sprintf(
            'Circuit opened after %d consecutive publish failures; suppressing publishes for %s.',
            $this->consecutiveFailures,
            DurationFormatter::elapsed(SettingsRegistry::MERCURE_TRANSPORT_CIRCUIT_COOLDOWN_SECONDS),
        ), LogChannel::MERCURE_DIAGNOSTICS);
    }

    private function resetCircuit(): void
    {
        $this->consecutiveFailures = 0;
        $this->circuitOpenUntil = 0.0;
    }

    /**
     * A valid JWT, pre-built where one is available and signed here otherwise.
     */
    private function acquireJwt(): string
    {
        $jwt = trim((string) $this->settings->jwt);
        if ($jwt !== '') {
            return $jwt;
        }

        // MercureJwtSigner is the single authority for minting these.
        return MercureJwtSigner::signPublisher((string) $this->settings->publisherKey);
    }
}
