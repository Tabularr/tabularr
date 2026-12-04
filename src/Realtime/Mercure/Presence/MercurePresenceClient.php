<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Presence;

use App\Config\SettingsRegistry;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Http\SystemCertificateStore;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\ServerPortCheck;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PerfTrace;
use App\Realtime\Mercure\MercureJwtSigner;
use App\Realtime\Mercure\MercureSettings;

/**
 * Adapter over the official Mercure active-subscriptions API.
 *
 * One of the two sanctioned JWT-signing sites inside the Mercure adapter boundary, the other
 * being {@see \App\Realtime\Mercure\MercureTransport}. It signs a short-lived subscriber JWT
 * authorized to inspect subscriptions and issues a GET to `<hub>/subscriptions/exact/<topic>`. A
 * non-empty active-subscription list means the topic has a live consumer.
 *
 * A presence query never slows the work that triggered it, so it uses a short connect
 * timeout and turns every transport, authorization and decoding problem into a failure
 * {@see Result}. {@see CachedMercurePresence} maps that failure to
 * {@see PresenceState::Unknown} and amortizes the outcome over a TTL, so a dead hub costs at
 * most one fast-failing probe per window rather than one per event.
 *
 * Holds a reused cURL handle for keep-alive to the hub, mirroring the transport. Resolve as
 * a singleton. Handles are process-local, so nothing is shared across workers.
 */
final class MercurePresenceClient implements MercurePresenceProbe
{
    /** Reused cURL handle, kept warm for keep-alive across presence queries and replaced as {@see handle()} says. */
    private ?\CurlHandle $curl = null;

    /** When the reused handle was made, on the monotonic clock. */
    private float $curlMadeAt = 0.0;

    /** The {@see SystemCertificateStore::trustedRootsStamp()} the reused handle was made under. */
    private string $curlRootsStamp = '';

    public function __construct(
        private readonly MercureSettings $settings,
        private readonly ServerPortCheck $portCheck,
        private readonly MonotonicClock $monotonicClock,
        /** The file of trusted roots whose changes replace the handle, and null is the ini's `curl.cainfo`. */
        private readonly ?string $trustedRootsFile = null,
    ) {}

    #[\Override]
    public function closeConnection(): void
    {
        $this->curl = null;
    }

    public function hasSubscribers(string $topic): Result
    {
        $perfMark = PerfTrace::mark();
        try {
            return $this->hasSubscribersInner($topic);
        } finally {
            PerfTrace::add('mercure_presence', $perfMark);
        }
    }

    /**
     * @return Result<bool>
     */
    private function hasSubscribersInner(string $topic): Result
    {
        if (!$this->settings->canQueryPresence()) {
            return Result::runtimeFailure(
                'Active-subscription presence not configured; treating as unknown.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $apiBase = $this->settings->subscriptionsApiUrl();
        if ($apiBase === '') {
            return Result::runtimeFailure('No subscriptions API URL.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $jwt = $this->signSubscriberJwt();
        if ($jwt === '') {
            return Result::runtimeFailure('Could not sign subscriber JWT.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Mercure 1 files each subscription under its match type, and the app subscribes
        // to exact topics only.
        $url = $apiBase . '/exact/' . rawurlencode($topic);

        $outcome = $this->executeGet($url, $jwt);
        if ($outcome === null) {
            return Result::runtimeFailure('Failed to initialize cURL.')->withCategory(LogCategory::forClass(self::class));
        }

        // A refusal from the server's own hub is a start or a stop, when nobody can be
        // subscribed. See MercureSettings::ownHubIsNotListening().
        if ($outcome['response'] === false || $outcome['error'] !== '') {
            return Result::runtimeFailure(
                'Presence query failed (topic=' . $topic . '): ' . $outcome['error'],
                $this->settings->ownHubIsNotListening($outcome['errno']) ? LogLevel::Debug : LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $code = $outcome['code'];
        if ($code >= 400) {
            return Result::runtimeFailure(
                'Hub rejected presence query (topic=' . $topic . ', http=' . $code . ').',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return $this->parseHasActive($outcome['response'], $topic);
    }

    /**
     * @return Result<bool>
     */
    private function parseHasActive(string $body, string $topic): Result
    {
        /** @var mixed $decoded */
        $decoded = Json::decodeValue($body, $jsonError);
        if (!is_array($decoded) || !isset($decoded['subscriptions']) || !is_array($decoded['subscriptions'])) {
            return Result::invalidJsonFailure(
                'Malformed subscriptions response (topic=' . $topic . ').',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        foreach ($decoded['subscriptions'] as $subscription) {
            if (is_array($subscription) && ($subscription['active'] ?? false) === true) {
                return Result::successWithBool(
                    true,
                    'Topic has an active subscriber (topic=' . $topic . ').',
                    LogLevel::Debug,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::successWithBool(
            false,
            'Topic has no active subscriber (topic=' . $topic . ').',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Perform one HTTP GET over the reused cURL handle.
     *
     * @param non-empty-string $url target subscriptions-API URL
     * @return array{response: string|false, error: string, errno: int, code: int}|null null only when a cURL handle could not be created.
     */
    private function executeGet(string $url, #[\SensitiveParameter] string $jwt): ?array
    {
        $ch = $this->handle();
        if ($ch === null) {
            return null;
        }

        curl_reset($ch);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPGET, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $jwt]);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, SettingsRegistry::MERCURE_PRESENCE_CONNECT_TIMEOUT_MS);
        curl_setopt($ch, CURLOPT_TIMEOUT, SettingsRegistry::MERCURE_PRESENCE_TIMEOUT_SECONDS);
        // A hub at an https address trusts what Windows trusts, as every handle does.
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, SystemCertificateStore::sslOptions());
        // The handle serves every presence query, so it reads the trusted roots again as often as
        // the supervisor writes them, rather than keeping what it read for libcurl's 24 hours.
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
     * was written again, for the reason {@see \App\Realtime\Mercure\MercureTransport} gives: a
     * resumed TLS session is not checked against the trusted roots again, and a new handle makes the
     * full handshake that is.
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
     * Sign a short-lived subscriber JWT authorized to inspect all topics.
     *
     * The subscriptions API requires a `mercure.subscribe` claim covering the queried topic,
     * and `['*']` authorizes inspection of every topic.
     */
    private function signSubscriberJwt(): string
    {
        // MercureJwtSigner is the single authority for minting these.
        return MercureJwtSigner::signSubscriber((string) $this->settings->subscriberKey);
    }
}
