<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\AsciiHostUrl;
use App\Core\Net\IpRange;
use App\Core\Net\PlexDirectName;
use App\Core\Net\UrlRedactor;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use JsonException;

/**
 * The single HTTP transport for the app.
 *
 * Every outbound call goes through here, so timeout, TLS, redirect and decode policy has
 * one home rather than a `curl_init` block per client. The Servarr and Plex APIs, the
 * cover and artwork downloads and Tdarr all use it. This and
 * {@see \App\Realtime\Mercure\MercureTransport} are the two sanctioned places raw cURL
 * lives. A host reaches cURL in its ASCII form, through {@see AsciiHostUrl}, because the
 * Linux runtime's libcurl is built without international domain names.
 *
 * Request `$headers` are {@see \SensitiveParameter}, because Servarr, Plex and Jellyfin
 * pass the live credential as `X-Api-Key`, `X-Plex-Token` or `Authorization` in that
 * array, and this is the deepest frame of every outbound call. A POST's `$jsonBody` is too,
 * because TheTVDB's login sends its key in the body.
 *
 * Every handle carries {@see OutboundDestinationPolicy}, which refuses a connection to an
 * address no request may reach. `this_app` lets a request reach this app's own port, and
 * only {@see \App\Scheduling\IdleMemoryReleaser} and {@see \App\Web\Setup\AppReachCheck::reachFromHere()}
 * pass it.
 *
 * {@see ProcessSwitch::OutboundRequests} refuses every request of a preview before a handle
 * connects, except to an address {@see StandInServices} lists. `public_catalog` passes it too,
 * and only {@see \App\Web\Controllers\IconProxyController} sets that, for the two fixed public
 * hosts its icons come from.
 *
 * @phpstan-type HttpOptions array{connect_timeout?: int, timeout?: int, stall_seconds?: int, follow_location?: bool, max_bytes?: int, progress?: null|callable(int, int): void, secure_transport?: bool, log_failure?: bool, this_app?: bool, public_catalog?: bool}
 * @phpstan-type HttpResponse array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string, headers?: array<string, string>, duration_ms?: int, connected?: bool}
 */
class HttpClient
{
    /** The most redirects one request follows. */
    private const int MAX_REDIRECTS = 10;

    /** The error of a request whose redirect left the first server, when it is not sent on. */
    private const string MOVED_ELSEWHERE = 'The server sent the request on to another server, and Tabularr does not send it there.';

    /** @var \WeakMap<\CurlHandle, int> The limit installed on each handle, for the message of an answer past it. */
    private readonly \WeakMap $limits;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly TlsVerificationPolicy $tlsVerificationPolicy,
        private readonly OutboundDestinationPolicy $destinationPolicy,
        private readonly ?HttpAnswerListener $answers = null,
    ) {
        $this->limits = new \WeakMap();
    }

    // The libcurl seam.
    //
    // Every decision this class makes is expressed by setting an option on a handle, and a
    // cURL handle is write-only: there is no `curl_getopt`, so nothing in this process can
    // read back what a handle was configured to do. Without a seam the policy surface of
    // the app's single HTTP transport cannot be asserted at all, and `secure_transport`
    // could stop pinning https, the loopback proxy bypass could stop being applied, a HEAD
    // could stop going out as NOBODY, or the byte cap could stop being installed, with
    // every test green. The branches that matter are the ones a development host cannot
    // enter, such as a proxied environment, a redirect chain and a 4xx from a real server,
    // per CODING_STANDARDS § "Never let the development machine decide what a test
    // covers".
    //
    // The five points where a single-handle transfer meets libcurl are therefore methods.
    // A test double overrides them and plays cURL's part, recording options, replaying the
    // header and progress callbacks, and returning a scripted body, status and error
    // number. Production runs the same five libcurl calls, one indirection deeper.
    //
    // The multi-handle paths are not seamed. Their loops are about real concurrency, and
    // Tests\Unit\Core\Http\HttpClient*ConcurrentTest drives them against a real local
    // server, which is a better instrument than a fake for that question.

    /** @param \CurlHandle $handle */
    protected function setOption(\CurlHandle $handle, int $option, mixed $value): void
    {
        curl_setopt($handle, $option, $value);
    }

    /** @param \CurlHandle $handle */
    protected function execute(\CurlHandle $handle): string|bool
    {
        return curl_exec($handle);
    }

    /**
     * The HTTP status of a finished transfer; 0 when there was not one.
     *
     * The method is named rather than exposing libcurl's key space, so the seam says what
     * this class reads off a handle instead of how. The cast lives here because
     * `curl_getinfo()` answers `mixed` for a variable key, and these two are the only keys
     * ever asked for.
     *
     * @param \CurlHandle $handle
     */
    protected function statusOf(\CurlHandle $handle): int
    {
        return (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    }

    /** @param \CurlHandle $handle */
    protected function contentTypeOf(\CurlHandle $handle): string
    {
        return (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
    }

    /**
     * How long a finished transfer took, in milliseconds, from the handle's own clock.
     *
     * @param \CurlHandle $handle
     */
    protected function durationMsOf(\CurlHandle $handle): int
    {
        return intdiv((int) curl_getinfo($handle, CURLINFO_TOTAL_TIME_T), 1000);
    }

    /**
     * Whether the server was connected to, so a time limit that ran out afterwards ran out while
     * the server prepared or sent its answer.
     */
    protected function connectedOf(\CurlHandle $handle): bool
    {
        return self::connectedFrom(curl_getinfo($handle));
    }

    /**
     * Whether a transfer's details, as `curl_getinfo()` gives them, show the server was connected
     * to: libcurl timed the connection, or names the address it connected to.
     *
     * The time before the transfer is no sign of it. libcurl 8.23 counts the time it spent trying
     * to connect there, so a connection a firewall dropped until the 3 s connect limit showed
     * 3,001,204 microseconds of it on a Debian guest, and was taken for a server that accepted the
     * connection and sent nothing back.
     *
     * @param array<string, mixed> $info
     */
    public static function connectedFrom(array $info): bool
    {
        $time = $info['connect_time_us'] ?? 0;
        $ip = $info['primary_ip'] ?? '';

        return (is_int($time) && $time > 0) || (is_string($ip) && $ip !== '');
    }

    /**
     * The URL a handle is requesting now, which after a redirect is the hop's URL.
     *
     * @param \CurlHandle $handle
     */
    protected function effectiveUrlOf(\CurlHandle $handle): string
    {
        return (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
    }

    /**
     * The proxy variables of the environment, which decide where libcurl sends a request.
     *
     * It is a seam because the branch it opens, a request through a proxy, is one a
     * development host does not enter.
     */
    protected function environmentProxy(): EnvironmentProxy
    {
        return EnvironmentProxy::ofThisProcess();
    }

    /**
     * How many redirects a finished transfer followed, the hop it was aborted on included.
     *
     * @param \CurlHandle $handle
     */
    protected function redirectCountOf(\CurlHandle $handle): int
    {
        return (int) curl_getinfo($handle, CURLINFO_REDIRECT_COUNT);
    }

    /** @param \CurlHandle $handle */
    protected function handleError(\CurlHandle $handle): string
    {
        return curl_error($handle);
    }

    /**
     * cURL's number for what went wrong, beside the text {@see handleError()} returns.
     *
     * The text is written for a person and its wording is a property of the libcurl build,
     * so a caller that has to tell one failure from another reads this instead. A name that
     * did not resolve, a refused connection and a body abandoned by the byte cap are three
     * different events, and a caller deciding whether the host is reachable cannot get that
     * from a sentence.
     *
     * @param \CurlHandle $handle
     */
    protected function errorNumberOf(\CurlHandle $handle): int
    {
        return curl_errno($handle);
    }

    /**
     * Apply the Settings → Security certificate-validation policy to a handle.
     *
     * Both directions are set explicitly rather than only the relaxed one. Leaving the
     * strict case to cURL's default would make certificate verification a property of the
     * library's defaults rather than of this app's stated policy, and defaults move.
     *
     * @param \CurlHandle $ch
     */
    private function applyTlsPolicy(\CurlHandle $ch, string $url): void
    {
        $verify = $this->tlsVerificationPolicy->shouldVerify($url);
        $this->setOption($ch, CURLOPT_SSL_VERIFYPEER, $verify);
        // 2, not 1: VERIFYHOST only has "off" (0) and "match the hostname" (2).
        $this->setOption($ch, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0);

        if (!$verify) {
            $this->logger->debug('TLS verification relaxed by policy for ' . UrlRedactor::redact($url), LogCategory::forClass(self::class));
        }
    }

    /**
     * Certificate and protocol policy for one handle, either the operator's setting or the
     * strict mode a caller asked for.
     *
     * `secure_transport` is a different trust model rather than extra care, and three parts
     * of this app are entitled to it. {@see \App\Updates} ends by running an elevated
     * installer, and the SHA-256 authorizing it arrives over one of these connections. Two
     * ordinary properties of this client would sink it:
     *
     *  - {@see TlsVerificationPolicy} exists so a self-signed Plex or Servarr box on the LAN
     *    can be reached at all, and its `disabled` level applies to every host outside its
     *    short list of fixed services. An operator who sets it for their NAS would, without
     *    this flag, let whoever is on the path pick both the installer and the hash it is
     *    checked against.
     *  - `follow_location` hands the destination to the server. cURL's default redirect set
     *    includes plain HTTP, so one 301 takes a verified https:// request to a plaintext
     *    one, and the caller's own `str_starts_with('https://')` check saw only the first
     *    hop.
     *
     * The flag therefore pins the protocol for the whole redirect chain and verifies
     * regardless of policy.
     *
     * {@see \App\Web\Controllers\IconProxyController} is the second, on the same grounds
     * read the other way. Its two catalogs are fixed public https hosts written into
     * {@see \App\Web\Services\IconProxyUrls} rather than addresses an operator configured,
     * so the leniency that exists for a self-signed box on the LAN has nothing to say
     * about them, and what comes back is served from this origin to every page.
     *
     * {@see \App\MediaTable\OnlinePresets\OnlinePresetClient} is the third, for the one host written into
     * it, because what comes back is shown to everyone who opens a builder.
     *
     * Nothing else may set it, because Servarr over http:// and self-signed LAN hosts are
     * ordinary configurations that it would break. A caller reaching an address the
     * operator typed is never entitled to it.
     *
     * {@see \Tests\Unit\Core\Http\SecureTransportCallersTest} walks `App\` and holds the
     * set to those four, so a fifth caller is a build failure rather than a line a
     * review has to notice.
     *
     * @param \CurlHandle $ch
     * @param HttpOptions $options
     */
    private function applyTransportSecurity(\CurlHandle $ch, string $url, array $options): void
    {
        // The authorities Windows trusts, beside the bundle the ini names, as
        // SystemCertificateStore says. It adds authorities and turns no check off.
        $this->setOption($ch, CURLOPT_SSL_OPTIONS, SystemCertificateStore::sslOptions());

        if (($options['secure_transport'] ?? false) !== true) {
            $this->applyTlsPolicy($ch, $url);
            $this->allowOnlyHttp($ch);

            return;
        }

        $this->setOption($ch, CURLOPT_SSL_VERIFYPEER, true);
        $this->setOption($ch, CURLOPT_SSL_VERIFYHOST, 2);

        // The `_STR` options need libcurl 7.85, from 2022. The bitmask pair is deprecated
        // there but still honored, and is all an older runtime has. A .deb installed on a
        // pre-bookworm box is the realistic case, and a guard that did nothing is the
        // outcome worth writing four extra lines to avoid.
        if (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $this->setOption($ch, CURLOPT_PROTOCOLS_STR, 'https');
            $this->setOption($ch, CURLOPT_REDIR_PROTOCOLS_STR, 'https');

            return;
        }

        $this->setOption($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        $this->setOption($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
    }

    /**
     * Holds a request and every redirect it follows to http and https.
     *
     * cURL's default set also follows a redirect to FTP, which no caller asked for.
     *
     * @param \CurlHandle $ch
     */
    private function allowOnlyHttp(\CurlHandle $ch): void
    {
        if (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $this->setOption($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
            $this->setOption($ch, CURLOPT_REDIR_PROTOCOLS_STR, 'http,https');

            return;
        }

        $this->setOption($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $this->setOption($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    }

    /**
     * Keep a call to this machine off whatever proxy the environment configured.
     *
     * libcurl reads `http_proxy` and `all_proxy` out of the process environment, so a
     * caller that never asked for a proxy gets one anyway. A loopback URL handed to a proxy
     * connects to the proxy, receives nothing, and dies on the total timeout with 0 bytes
     * received, which in a log reads as the app's own web tier being wedged. The service
     * unit sets `no_proxy` for the same reason, but a unit file covers only the processes
     * systemd started, and a CLI entry point run by hand or a worker spawned from a login
     * session inherits that shell's environment instead.
     *
     * {@see \App\Realtime\Mercure\MercureTransport} and
     * {@see \App\Realtime\Mercure\Presence\MercurePresenceClient} each carry this for
     * their own loopback hub calls, and having it here means the next loopback caller does
     * not have to rediscover it. It applies to loopback only, because a LAN or public
     * address is what a proxy is for.
     */
    private function bypassProxyForLoopback(\CurlHandle $ch, string $url): void
    {
        if (!IpRange::isLoopbackHost((string) (parse_url($url, PHP_URL_HOST) ?? ''))) {
            return;
        }

        $this->setOption($ch, CURLOPT_PROXY, '');
        if (defined('CURLOPT_NOPROXY')) {
            $this->setOption($ch, CURLOPT_NOPROXY, 'localhost,127.0.0.1,::1');
        }
    }

    /**
     * Installs the destination check on a handle, or says why the request may not start.
     *
     * The hook judges the address cURL connected to on every hop, and writes its refusal
     * into `$refusal`. A runtime whose libcurl predates 7.80 has no hook, and then no request
     * is sent, because a check that cannot run must not read as a check that passed.
     *
     * A request that carries headers or a body and follows redirects keeps them on its first
     * server. A hop to another server is aborted with its URL in `$movedTo`, and
     * {@see request()} and {@see getToStream()} send a GET or a HEAD on to it without the
     * headers.
     *
     * @param \CurlHandle $ch
     * @param array<int, string> $headers
     * @param HttpOptions $options
     */
    private function guardDestination(\CurlHandle $ch, string $url, #[\SensitiveParameter] array $headers, array $options, ?string &$refusal, ?string &$movedTo, bool $hasBody = false): ?string
    {
        $standInsOnly = ($options['public_catalog'] ?? false) !== true && ProcessSwitch::OutboundRequests->isOff();
        if ($standInsOnly && !StandInServices::allowsUrl($url)) {
            return ProcessSwitch::OutboundRequests->refusal();
        }

        $mayReachThisApp = ($options['this_app'] ?? false) === true;
        $early = $this->destinationPolicy->refusalForUrl($url, $mayReachThisApp);
        if ($early !== null) {
            return $early;
        }

        if (!defined('CURLOPT_PREREQFUNCTION')) {
            return "This runtime's cURL cannot check the address a request connects to, so Tabularr sends none.";
        }

        $guardsHeaders = ($headers !== [] || $hasBody) && ($options['follow_location'] ?? false) === true;
        $this->setOption($ch, CURLOPT_PREREQFUNCTION, $this->hookFor($url, $mayReachThisApp, $guardsHeaders, $standInsOnly, $refusal, $movedTo));

        return null;
    }

    /**
     * The `CURLOPT_PREREQFUNCTION` callback: the destination policy, then the first-server rule.
     *
     * The first hop sets the server. A later hop stays on it when it keeps the host name, or
     * reaches the same address and port, and does not drop from https to http.
     *
     * Behind a proxy from the environment every hop connects to the proxy, which resolves each
     * name again on its own. A proxied hop under another name reaches the same address only
     * when it is a `plex.direct` name embedding the first host's address, on the same port.
     * A loopback request is kept off the proxy by {@see bypassProxyForLoopback()}, and so on
     * every hop. With `$standInsOnly` every hop is held to {@see StandInServices}.
     *
     * @return \Closure(mixed, string, string, int, int): int
     */
    private function hookFor(string $url, bool $mayReachThisApp, bool $guardsHeaders, bool $standInsOnly, ?string &$refusal, ?string &$movedTo): \Closure
    {
        $policy = $this->destinationPolicy->hook($mayReachThisApp, $refusal);
        $firstUrl = AsciiHostUrl::of($url);
        $proxy = IpRange::isLoopbackHost((string) (parse_url($url, PHP_URL_HOST) ?? '')) ? null : $this->environmentProxy();
        $firstServer = null;
        $firstProxied = false;

        return function (mixed $handle, string $ip, string $localIp, int $port, int $localPort) use ($policy, $mayReachThisApp, $guardsHeaders, $standInsOnly, $firstUrl, $proxy, &$firstServer, &$firstProxied, &$refusal, &$movedTo): int {
            if ($standInsOnly && !StandInServices::allows($ip, $port)) {
                $refusal = ProcessSwitch::OutboundRequests->refusal();

                return CURL_PREREQFUNC_ABORT;
            }
            $verdict = $policy($handle, $ip, $localIp, $port, $localPort);
            if ($verdict !== CURL_PREREQFUNC_OK) {
                return $verdict;
            }

            $hopUrl = $handle instanceof \CurlHandle ? $this->effectiveUrlOf($handle) : $firstUrl;
            $proxied = $proxy !== null && $proxy->carries($hopUrl);
            if ($proxied) {
                $refusal = $this->destinationPolicy->refusalBehindProxy($hopUrl, $proxy, $mayReachThisApp);
                if ($refusal !== null) {
                    return CURL_PREREQFUNC_ABORT;
                }
            }
            if (!$guardsHeaders) {
                return CURL_PREREQFUNC_OK;
            }

            $server = (IpRange::normalize($ip) ?? $ip) . ' ' . $port;
            if ($firstServer === null) {
                $firstServer = $server;
                $firstProxied = $proxied;

                return CURL_PREREQFUNC_OK;
            }

            $sameAddress = $proxy !== null && ($proxied || $firstProxied)
                ? self::plexDirectNameForFirstServer($firstUrl, $hopUrl)
                : $server === $firstServer;
            if (self::staysOnFirstServer($firstUrl, $hopUrl, $sameAddress)) {
                return CURL_PREREQFUNC_OK;
            }

            $movedTo = $hopUrl;
            $refusal = self::MOVED_ELSEWHERE;

            return CURL_PREREQFUNC_ABORT;
        };
    }

    /**
     * Whether a redirect hop is still the server the request was addressed to.
     *
     * It is when it connects to the same address and port, or keeps the host name and the
     * port, or keeps the host name and moves from http on port 80 to https on port 443.
     */
    private static function staysOnFirstServer(string $firstUrl, string $hopUrl, bool $sameAddress): bool
    {
        $firstScheme = strtolower((string) (parse_url($firstUrl, PHP_URL_SCHEME) ?? ''));
        $hopScheme = strtolower((string) (parse_url($hopUrl, PHP_URL_SCHEME) ?? ''));
        if ($firstScheme === 'https' && $hopScheme !== 'https') {
            return false;
        }
        if ($sameAddress) {
            return true;
        }

        $firstHost = strtolower((string) (parse_url($firstUrl, PHP_URL_HOST) ?? ''));
        $hopHost = strtolower((string) (parse_url($hopUrl, PHP_URL_HOST) ?? ''));
        if ($firstHost === '' || $firstHost !== $hopHost) {
            return false;
        }

        $firstPort = self::portOf($firstUrl, $firstScheme);
        $hopPort = self::portOf($hopUrl, $hopScheme);

        return $firstPort === $hopPort || ($firstPort === 80 && $hopPort === 443 && $hopScheme === 'https');
    }

    /**
     * The redirects a request sent on to another server may still follow.
     *
     * The hop to the other server is a redirect the first chain already counted, so the sent-on
     * request continues that chain rather than starting a new one.
     *
     * @param \CurlHandle $ch
     */
    private function redirectsLeftAfter(\CurlHandle $ch, int $redirectsLeft): int
    {
        return max(0, $redirectsLeft - $this->redirectCountOf($ch));
    }

    /**
     * Whether a hop names the first host's address through a `plex.direct` name, on its port.
     *
     * It stands in for the connected address behind a proxy, where cURL connects every hop to
     * the proxy. Both addresses are read from the names, because the proxy resolves a name
     * again on its own and a lookup on this computer says nothing about where it connects.
     */
    private static function plexDirectNameForFirstServer(string $firstUrl, string $hopUrl): bool
    {
        $firstPort = self::portOf($firstUrl, strtolower((string) (parse_url($firstUrl, PHP_URL_SCHEME) ?? '')));
        $hopPort = self::portOf($hopUrl, strtolower((string) (parse_url($hopUrl, PHP_URL_SCHEME) ?? '')));
        if ($firstPort !== $hopPort) {
            return false;
        }

        $hopAddress = PlexDirectName::addressOf((string) (parse_url($hopUrl, PHP_URL_HOST) ?? ''));

        return $hopAddress !== null && $hopAddress === PlexDirectName::addressNamedBy((string) (parse_url($firstUrl, PHP_URL_HOST) ?? ''));
    }

    /** The port a URL names, or its scheme's default. */
    private static function portOf(string $url, string $scheme): int
    {
        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) ? $port : ($scheme === 'https' ? 443 : 80);
    }

    /**
     * @param array<int, string> $headers
     * @param array<array-key, mixed>|string|null $jsonBody a string is sent as-is, already encoded
     * @param HttpOptions $options Per-request overrides: connect_timeout / timeout (seconds),
     *                             follow_location (chase 3xx redirects), max_bytes (abandon a
     *                             body past that size) and log_failure (whether a failed
     *                             transfer writes a log line). Absent keys use defaults.
     * @return HttpResponse
     */
    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], #[\SensitiveParameter] array|string|null $jsonBody = null, array $options = []): array
    {
        $response = $this->send($method, $url, $headers, $jsonBody, $options, self::MAX_REDIRECTS);
        $this->answers?->heard(strtoupper($method), $url, $headers, $response);

        return $response;
    }

    /**
     * {@see request()} with the redirects the request may still follow.
     *
     * A GET or a HEAD sent on to another server continues the first chain, so it may follow
     * only what the first chain left of {@see MAX_REDIRECTS}.
     *
     * @param array<int, string> $headers
     * @param array<array-key, mixed>|string|null $jsonBody
     * @param HttpOptions $options
     * @return HttpResponse
     */
    private function send(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] array|string|null $jsonBody, array $options, int $redirectsLeft): array
    {
        $this->logger->debug('request: ' . $method . ' ' . UrlRedactor::redact($url), LogCategory::forClass(self::class));

        $method = strtoupper($method);
        /** @var array<string, string> $responseHeaders */
        $responseHeaders = [];
        $refusal = null;
        $movedTo = null;
        $ch = $this->buildHandle($method, $url, $headers, $jsonBody, $options, $responseHeaders, $refusal, $movedTo, $redirectsLeft);
        if (is_string($ch)) {
            return $this->failureResponse($ch);
        }

        $response = $this->execute($ch);
        if ($movedTo !== null && $headers !== [] && ($method === 'GET' || $method === 'HEAD')) {
            $this->logger->debug('redirected to another server, sent on without its headers: ' . UrlRedactor::redact($movedTo), LogCategory::forClass(self::class));

            return $this->send($method, $movedTo, [], null, $options, $this->redirectsLeftAfter($ch, $redirectsLeft));
        }
        $result = $this->readHandle($ch, is_string($response) ? $response : null, $url, $headers, $responseHeaders ?? [], $refusal);
        // A write that was sent elsewhere and not sent on was not done. A URL base that no
        // longer matches answers so, and the app reached nothing it meant to change.
        if ($method !== 'GET' && $method !== 'HEAD' && $result['status'] >= 300 && $result['status'] < 400) {
            $result['ok'] = false;
            $result['error'] ??= sprintf('HTTP %d: the %s was sent elsewhere and not sent on.', $result['status'], $method);
        }
        // The answer's time sits beside the request line, so a slow server reads apart from a
        // stuck caller in the log.
        $result['duration_ms'] = $this->durationMsOf($ch);
        $this->logger->debug(sprintf(
            'response: %d in %s ms %s %s',
            $result['status'],
            CountFormatter::format($result['duration_ms']),
            $method,
            UrlRedactor::redact($url),
        ), LogCategory::forClass(self::class));

        if ($result['error'] !== null && ($options['log_failure'] ?? true)) {
            $this->logTransportFailure($result['error'], $method, $url);
        }

        return $result;
    }

    /**
     * The same POST sent `$copies` times with every request in flight at once.
     *
     * Concurrency is the payload here rather than throughput. FrankenPHP hands each request
     * to whichever worker is free, so sequential calls to a worker pool are all answered by
     * the same worker, the one that just finished. Requests that overlap in time cannot be,
     * because a worker serves one at a time, so N simultaneous requests occupy N workers.
     * That is the only way an outside caller can address a pool whose members it cannot
     * name, and it is what {@see \App\Scheduling\IdleMemoryReleaser} needs to reach
     * every worker.
     *
     * Responses come back in dispatch order, one per copy, each in the shape
     * {@see request()} returns. A copy that failed to start is a failure response rather
     * than a gap, so the caller's indexes line up with what it asked for.
     *
     * @param array<int, string> $headers
     * @param array<string, mixed> $jsonBody
     * @param HttpOptions $options
     * @return list<HttpResponse>
     */
    public function postConcurrent(string $url, int $copies, #[\SensitiveParameter] array $headers = [], array $jsonBody = [], array $options = []): array
    {
        if ($copies < 1) {
            return [];
        }

        $this->logger->debug('request: POST x' . $copies . ' (concurrent) ' . UrlRedactor::redact($url), LogCategory::forClass(self::class));

        $multi = curl_multi_init();

        /** @var array<int, \CurlHandle> $handles */
        $handles = [];
        /** @var array<int, HttpResponse> $responses */
        $responses = [];
        // One buffer per handle: the header callback closes over its own slot, so
        // concurrent transfers cannot interleave their headers into one array.
        /** @var array<int, array<string, string>> $headerBuffers */
        $headerBuffers = [];
        /** @var array<int, string|null> $refusals */
        $refusals = [];

        for ($i = 0; $i < $copies; $i++) {
            $headerBuffers[$i] = [];
            $refusals[$i] = null;
            $ch = $this->buildHandle('POST', $url, $headers, $jsonBody, $options, $headerBuffers[$i], $refusals[$i]);
            if (is_string($ch)) {
                $responses[$i] = $this->failureResponse($ch);
                continue;
            }

            $handles[$i] = $ch;
            curl_multi_add_handle($multi, $ch);
        }

        $running = 0;
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                // Blocks until something moves rather than spinning. The timeout is a
                // ceiling on the wait and not a deadline for the requests, since each
                // handle carries its own CURLOPT_TIMEOUT.
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $status === CURLM_OK);

        // Draining the message queue is what copies each transfer's result code onto its
        // own handle. Without it curl_errno() answers 0 for a transfer that never happened,
        // so a refused connection comes back as an empty body with status 0 and reads like
        // a successful, blank response.
        do {
            $message = curl_multi_info_read($multi);
        } while ($message !== false);

        foreach ($handles as $i => $ch) {
            $responses[$i] = $this->readFinishedHandle($ch, $url, $headerBuffers[$i] ?? [], 'POST', $headers, true, $refusals[$i] ?? null);

            // Removed from the multi handle and not closed. curl_close() has done nothing
            // since PHP 8.0 and is deprecated as of 8.5, and the handle is freed when the
            // last reference to it goes, which is at the end of this method.
            curl_multi_remove_handle($multi, $ch);
        }

        curl_multi_close($multi);
        ksort($responses);

        return array_values($responses);
    }

    /**
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function get(string $url, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        return $this->request('GET', $url, $headers, null, $options);
    }

    /**
     * Many different GETs, several in flight at once.
     *
     * It is a sibling to {@see postConcurrent()} rather than a generalization of it. That
     * one addresses a worker pool with N copies of one request, and this one is throughput
     * over N distinct URLs. They share the multi-handle mechanics, which is why those live
     * in {@see buildHandle()} and {@see readHandle()} rather than being written twice.
     *
     * A satellite walk over per-album Lidarr, per-series episodes or per-title Plex is
     * thousands of small requests whose cost is waiting rather than work. Sequentially that
     * is N round-trips, and overlapped it is roughly N/window round-trips, for the same
     * total work at the remote service.
     *
     * The keys are the contract. The returned array carries the caller's own keys, in the
     * caller's order, with one entry per input, and a URL that failed to start, failed in
     * flight or was never reached yields a failure response rather than a gap. Callers line
     * these up with their own titles by index, so a gap would shift every one of them onto
     * the wrong record.
     *
     * Unlike `postConcurrent()` this does not put everything in flight at once. The caller
     * may hand over thousands of URLs, and a scan must not open thousands of sockets
     * against someone's NAS, so a rolling window of
     * {@see SettingsRegistry::SATELLITE_HTTP_CONCURRENCY} tops itself up as transfers
     * finish.
     *
     * @param array<int, string> $urls
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return array<int, HttpResponse> Same keys as `$urls`.
     */
    public function getConcurrent(array $urls, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        return $this->sendMany('GET', $urls, array_fill_keys(array_keys($urls), $headers), [], $options, SettingsRegistry::SATELLITE_HTTP_CONCURRENCY);
    }

    /**
     * GETs, each with its own headers, all in flight at once or a few at a time.
     *
     * It is for the requests one run waits on together, such as one per media server, or one
     * per account or season of a series, so the wait is the slowest few rather than the sum of
     * them. `$window` caps how many are in flight, so a server with dozens of accounts is not
     * asked dozens of things at the same moment, and 0 puts every one in flight. The answers
     * keep {@see getConcurrent()}'s contract: the caller's keys, in the caller's order, and a
     * failure response for a request that never finished.
     *
     * @param array<int, array{url: string, headers: list<string>}> $requests
     * @param HttpOptions $options
     * @param int $window How many requests are in flight at once, 0 for all of them.
     * @return array<int, HttpResponse> Same keys as `$requests`.
     */
    public function getEach(#[\SensitiveParameter] array $requests, array $options = [], int $window = 0): array
    {
        return $this->sendMany(
            'GET',
            array_map(static fn(array $request): string => $request['url'], $requests),
            array_map(static fn(array $request): array => $request['headers'], $requests),
            [],
            $options,
            $window > 0 ? $window : count($requests),
        );
    }

    /**
     * POSTs to different receivers, each with its own headers and body, all in flight at once.
     *
     * It is {@see getEach()} for a write, with the same timeout, TLS and redirect policy and
     * the same contract: the caller's keys, in the caller's order, and a failure response for
     * a request that never finished. A body is sent as given, so a caller that signed its
     * bytes sends exactly those bytes.
     *
     * @param array<int, array{url: string, headers: list<string>, body: string}> $requests
     * @param HttpOptions $options
     * @return array<int, HttpResponse> Same keys as `$requests`.
     */
    public function postEach(#[\SensitiveParameter] array $requests, array $options = []): array
    {
        return $this->sendMany(
            'POST',
            array_map(static fn(array $request): string => $request['url'], $requests),
            array_map(static fn(array $request): array => $request['headers'], $requests),
            array_map(static fn(array $request): string => $request['body'], $requests),
            $options,
            count($requests),
        );
    }

    /**
     * The rolling multi-handle loop behind {@see getConcurrent()}, {@see getEach()} and
     * {@see postEach()}.
     *
     * @param array<int, string> $urls
     * @param array<int, array<int, string>> $headersByKey the headers of each URL, under its key
     * @param array<int, string> $bodiesByKey the body of each URL, under its key, for a write
     * @param HttpOptions $options
     * @return array<int, HttpResponse> Same keys as `$urls`.
     */
    private function sendMany(string $method, array $urls, #[\SensitiveParameter] array $headersByKey, array $bodiesByKey, array $options, int $window): array
    {
        if ($urls === []) {
            return [];
        }

        $window = max(1, $window);
        $keys = array_keys($urls);
        $total = count($keys);
        // Counted into a local first. The log line carries no address, and passing $urls
        // itself into a logger call is what LoggedUrlMustBeRedactedRule is watching for.
        $this->logger->debug('request: ' . $method . ' x' . $total . ' (concurrent, ' . $window . ' in flight)', LogCategory::forClass(self::class));

        $multi = curl_multi_init();
        $next = 0;

        /** @var array<int, \CurlHandle> $inFlight */
        $inFlight = [];
        /** @var array<int, array<string, string>> $headerBuffers */
        $headerBuffers = [];
        /** @var array<int, string|null> $refusals */
        $refusals = [];
        /** @var array<int, HttpResponse> $responses */
        $responses = [];

        while (true) {
            while (count($inFlight) < $window && $next < $total) {
                $key = $keys[$next];
                $next++;

                // One buffer per handle: the header callback closes over its own slot, so
                // concurrent transfers cannot interleave their headers into one array.
                $headerBuffers[$key] = [];
                $refusals[$key] = null;
                $handle = $this->buildHandle($method, $urls[$key], $headersByKey[$key] ?? [], $bodiesByKey[$key] ?? null, $options, $headerBuffers[$key], $refusals[$key]);
                if (is_string($handle)) {
                    $responses[$key] = $this->failureResponse($handle);
                    continue;
                }

                $inFlight[$key] = $handle;
                curl_multi_add_handle($multi, $handle);
            }

            if ($inFlight === []) {
                break;
            }

            $running = 0;
            $status = curl_multi_exec($multi, $running);

            if ($running > 0 && $status === CURLM_OK) {
                // Blocks until something moves rather than spinning. A -1 means cURL had
                // no descriptor to wait on, which happens while a name is resolving, and
                // looping straight back into curl_multi_exec() then is a busy wait that
                // burns a core for the whole resolve.
                if (curl_multi_select($multi, 1.0) === -1) {
                    usleep(1000);
                }
            }

            // Draining the message queue is what copies each transfer's result code onto
            // its own handle; postConcurrent() has what skipping it costs. Here it is also
            // how a window slot is learned to be free, so the loop above can start the next
            // URL.
            while (($message = curl_multi_info_read($multi)) !== false) {
                $handle = $message['handle'] ?? null;
                if (!$handle instanceof \CurlHandle) {
                    continue;
                }

                $key = array_search($handle, $inFlight, true);
                if (!is_int($key)) {
                    continue;
                }

                $responses[$key] = $this->readFinishedHandle($handle, $urls[$key], $headerBuffers[$key] ?? [], $method, $headersByKey[$key] ?? [], ($options['log_failure'] ?? true) === true, $refusals[$key] ?? null);
                curl_multi_remove_handle($multi, $handle);
                unset($inFlight[$key]);
            }

            if ($status !== CURLM_OK) {
                // The multi handle itself gave up; nothing in flight will ever complete.
                foreach ($inFlight as $key => $handle) {
                    $responses[$key] = $this->failureResponse('cURL multi failed: ' . curl_multi_strerror($status));
                    curl_multi_remove_handle($multi, $handle);
                }
                break;
            }
        }

        curl_multi_close($multi);

        // One answer per input, in the caller's order. Anything the loop above abandoned is
        // reported as a failure rather than left absent, because an index the caller cannot
        // find is an index it attributes to the next title along.
        /** @var array<int, HttpResponse> $ordered */
        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $responses[$key] ?? $this->failureResponse('Request was not completed');
            $this->answers?->heard($method, $urls[$key], $headersByKey[$key] ?? [], $ordered[$key]);
        }

        return $ordered;
    }

    /**
     * Authenticated GET whose body is written straight into `$sink` instead of being returned
     * as a string. The returned `body` is therefore always `''`, and the caller reads `$sink`.
     *
     * It is for a response large enough that holding it is the problem. A library-sized
     * Servarr catalog is 165.9 MB on the production server, and {@see get()} would put every
     * one of those bytes in the PHP heap next to whatever the caller decodes them into. cURL
     * writes to the stream as the bytes arrive, so with a `php://temp` sink the body never
     * counts against `memory_limit`. The timeout, TLS and redirect policy is the same as
     * every other call here: this is a different destination for the body and not a second
     * transport.
     *
     * Two options apply only here, because they make sense only for a body worth watching:
     * `progress` is called as `(received, expected)` while bytes arrive. It fires once per
     * buffer, so throttling is the caller's business rather than this one's. `stall_seconds`
     * gives the download no time limit as a whole and ends it once it stands still that long, at
     * under {@see SettingsRegistry::DOWNLOAD_STALL_BYTES_PER_SECOND}, for a large file that a slow
     * connection makes long and that still moves. `max_bytes`
     * belongs to every path that accepts `HttpOptions` and is installed by
     * {@see installByteCap()}, which both paths call.
     *
     * @param resource $sink An open, writable stream. Left open and unrewound: the caller
     *                       owns it and decides what to do next.
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function getToStream(string $url, $sink, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        $response = $this->stream($url, $sink, $headers, $options, self::MAX_REDIRECTS);
        $this->answers?->heard('GET', $url, $headers, $response, $sink);

        return $response;
    }

    /**
     * {@see getToStream()} with the redirects the request may still follow, as {@see send()}.
     *
     * @param resource $sink
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return HttpResponse
     */
    private function stream(string $url, $sink, #[\SensitiveParameter] array $headers, array $options, int $redirectsLeft): array
    {
        $this->logger->debug('request (streamed): GET ' . UrlRedactor::redact($url), LogCategory::forClass(self::class));

        $ch = curl_init(AsciiHostUrl::of($url));
        if ($ch === false) {
            return $this->failureResponse('Failed to initialize cURL');
        }

        $refusal = null;
        $movedTo = null;
        $refusedEarly = $this->guardDestination($ch, $url, $headers, $options, $refusal, $movedTo);
        if ($refusedEarly !== null) {
            return $this->failureResponse($refusedEarly);
        }

        $this->setOption($ch, CURLOPT_CUSTOMREQUEST, 'GET');
        $this->setOption($ch, CURLOPT_FILE, $sink);
        $this->setOption($ch, CURLOPT_CONNECTTIMEOUT, $this->intOption($options, 'connect_timeout', SettingsRegistry::HTTP_CONNECT_TIMEOUT_SECONDS));
        $stall = $this->intOption($options, 'stall_seconds', 0);
        if ($stall > 0) {
            $this->setOption($ch, CURLOPT_TIMEOUT, 0);
            $this->setOption($ch, CURLOPT_LOW_SPEED_LIMIT, SettingsRegistry::DOWNLOAD_STALL_BYTES_PER_SECOND);
            $this->setOption($ch, CURLOPT_LOW_SPEED_TIME, $stall);
        } else {
            $this->setOption($ch, CURLOPT_TIMEOUT, $this->intOption($options, 'timeout', SettingsRegistry::HTTP_TIMEOUT_SECONDS));
        }
        $this->bypassProxyForLoopback($ch, $url);

        if (($options['follow_location'] ?? false) === true) {
            $this->setOption($ch, CURLOPT_FOLLOWLOCATION, true);
            $this->setOption($ch, CURLOPT_MAXREDIRS, $redirectsLeft);
        }

        $onProgress = $options['progress'] ?? null;
        $this->installByteCap($ch, $options, is_callable($onProgress) ? $onProgress : null, SettingsRegistry::HTTP_STREAM_MAX_BYTES);

        $this->applyTransportSecurity($ch, $url, $options);

        if (!empty($headers)) {
            $this->setOption($ch, CURLOPT_HTTPHEADER, array_values($headers));
        }

        $ok = $this->execute($ch);
        if ($movedTo !== null && $headers !== []) {
            $this->logger->debug('redirected to another server, sent on without its headers: ' . UrlRedactor::redact($movedTo), LogCategory::forClass(self::class));

            return $this->stream($movedTo, $sink, [], $options, $this->redirectsLeftAfter($ch, $redirectsLeft));
        }
        $status = $refusal === null ? $this->statusOf($ch) : 0;
        $contentType = $this->contentTypeOf($ch);
        $error = null;

        if ($ok === false) {
            $error = $refusal ?? $this->transportError($ch, $url, $headers);
            // `log_failure` is honored here as it is in `request()`. This is the one
            // method with `max_bytes`, where abandoning the transfer is the caller's plan
            // and cURL reports it as `Callback aborted`, so without this a line goes into
            // the application log every time something works as designed.
            if (($options['log_failure'] ?? true) === true) {
                $this->logTransportFailure($error, 'GET', $url);
            }
        }

        return [
            'ok'           => $ok !== false && $status < 400,
            'status'       => $status,
            'body'         => '',
            'error'        => $error,
            'errno'        => $this->errorNumberOf($ch),
            'content_type' => $contentType,
            'connected'    => $refusal === null && $this->connectedOf($ch),
        ];
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed> $jsonBody
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function post(string $url, #[\SensitiveParameter] array $headers = [], #[\SensitiveParameter] array $jsonBody = [], array $options = []): array
    {
        return $this->request('POST', $url, $headers, $jsonBody, $options);
    }

    /**
     * @param array<int, string> $headers
     * @param array<array-key, mixed> $jsonBody
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function put(string $url, #[\SensitiveParameter] array $headers = [], array $jsonBody = [], array $options = []): array
    {
        return $this->request('PUT', $url, $headers, $jsonBody, $options);
    }

    /**
     * A bodyless HEAD request, which probes existence and Content-Type without downloading
     * the payload. `body` is always empty, so read `status` and `content_type`.
     *
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function head(string $url, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        return $this->request('HEAD', $url, $headers, null, $options);
    }

    /**
     * A configured, unexecuted handle, or the message explaining why there is none.
     *
     * The single and the concurrent path share it, so the timeout, TLS and body policy is
     * applied once. A second copy of this setup is how a parallel path comes to skip TLS
     * verification.
     *
     * @param array<int, string> $headers
     * @param array<array-key, mixed>|string|null $jsonBody
     * @param HttpOptions $options
     * @param array<string, string>|null $responseHeaders filled with the FINAL response's
     *        headers, lowercased by name; pass null when the caller does not want them
     * @param string|null $refusal filled with the destination policy's refusal when it aborts a hop
     * @param string|null $movedTo filled with the URL of a hop to another server that was not sent
     * @param int $maxRedirects the redirects the request may follow
     * @return \CurlHandle|string
     */
    private function buildHandle(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] array|string|null $jsonBody, array $options, ?array &$responseHeaders = null, ?string &$refusal = null, ?string &$movedTo = null, int $maxRedirects = self::MAX_REDIRECTS): \CurlHandle|string
    {
        $ch = curl_init(AsciiHostUrl::of($url));
        if ($ch === false) {
            return 'Failed to initialize cURL';
        }

        $refusedEarly = $this->guardDestination($ch, $url, $headers, $options, $refusal, $movedTo, $jsonBody !== null);
        if ($refusedEarly !== null) {
            return $refusedEarly;
        }

        $this->setOption($ch, CURLOPT_RETURNTRANSFER, true);
        $this->captureResponseHeaders($ch, $responseHeaders);
        $this->setOption($ch, CURLOPT_CUSTOMREQUEST, $method ?: null);
        $this->setOption($ch, CURLOPT_CONNECTTIMEOUT, $this->intOption($options, 'connect_timeout', SettingsRegistry::HTTP_CONNECT_TIMEOUT_SECONDS));
        $this->setOption($ch, CURLOPT_TIMEOUT, $this->intOption($options, 'timeout', SettingsRegistry::HTTP_TIMEOUT_SECONDS));
        $this->bypassProxyForLoopback($ch, $url);

        if (($options['follow_location'] ?? false) === true) {
            $this->setOption($ch, CURLOPT_FOLLOWLOCATION, true);
            $this->setOption($ch, CURLOPT_MAXREDIRS, $maxRedirects);
        }

        $this->installByteCap($ch, $options, null, SettingsRegistry::HTTP_RESPONSE_MAX_BYTES);
        $this->applyTransportSecurity($ch, $url, $options);

        // A HEAD must go out via NOBODY, or cURL blocks waiting for a body the server
        // will never send. Some static routes answer HEAD only this way.
        if ($method === 'HEAD') {
            $this->setOption($ch, CURLOPT_NOBODY, true);
        }

        if ($jsonBody !== null) {
            $hasContentType = false;
            foreach ($headers as $header) {
                if (stripos($header, 'content-type:') === 0) {
                    $hasContentType = true;
                    break;
                }
            }
            if (!$hasContentType) {
                $headers[] = 'Content-Type: application/json';
            }

            if (is_string($jsonBody)) {
                $encoded = $jsonBody;
            } else {
                try {
                    $encoded = json_encode($jsonBody, JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    $this->logger->error('JSON encode failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
                    return 'JSON encoding failed: ' . $e->getMessage();
                }
            }

            $this->setOption($ch, CURLOPT_POSTFIELDS, $encoded);
        }

        if (!empty($headers)) {
            $this->setOption($ch, CURLOPT_HTTPHEADER, array_values($headers));
        }

        return $ch;
    }

    /**
     * Installs the byte cap, and a caller's progress callback where there is one.
     *
     * A cap can only be enforced from inside the progress callback, which is the one place
     * a transfer can be stopped mid-flight. `CURLOPT_MAXFILESIZE` is not a substitute: it
     * reads `Content-Length`, and a host that sends none, or sends a false one, is exactly
     * the host the cap is for.
     *
     * Every path that accepts `HttpOptions` installs it, so `max_bytes` means the same
     * thing wherever it is passed. It did not, and {@see \App\Web\Controllers\IconProxyController}
     * passed it to {@see get()} for months while nothing read it, which is the failure this
     * method exists to make impossible. A request whose caller names no limit gets
     * `$defaultMaxBytes`, so no answer of a broken server can fill a worker's memory or a disk.
     *
     * cURL reports the abort as `CURLE_ABORTED_BY_CALLBACK`, which arrives as an ordinary
     * failed response with that number in `errno` and a sentence that names the limit. A
     * caller that means to abort passes `log_failure: false` with the cap and gets the same
     * silence a probe gets.
     *
     * @param \CurlHandle $ch
     * @param HttpOptions $options
     * @param null|callable(int, int): void $onProgress
     */
    private function installByteCap(\CurlHandle $ch, array $options, ?callable $onProgress, int $defaultMaxBytes): void
    {
        $maxBytes = $this->intOption($options, 'max_bytes', $defaultMaxBytes);
        $this->limits[$ch] = $maxBytes;

        $this->setOption($ch, CURLOPT_NOPROGRESS, false);
        $this->setOption($ch, CURLOPT_PROGRESSFUNCTION, static function (
            \CurlHandle $_handle,
            int $expectedDownload,
            int $received,
            int $_expectedUpload,
            int $_uploaded,
        ) use ($maxBytes, $onProgress): int {
            if ($maxBytes > 0 && $received > $maxBytes) {
                // Any non-zero return aborts the transfer.
                return 1;
            }

            if ($onProgress !== null && $received > 0) {
                $onProgress($received, $expectedDownload);
            }

            return 0;
        });
    }

    /**
     * Registers the header sink on a handle, so callers that asked for response headers
     * get the FINAL response's set.
     *
     * The buffer is cleared on every status line rather than merged across them. With
     * `follow_location` on, cURL replays this callback once per hop, and a name-keyed merge
     * would leave a redirect's header standing whenever the final response omits that name.
     * A caller reading `date` means the final response's headers, not the latest value seen
     * for each name.
     *
     * @param \CurlHandle $ch
     * @param array<string, string>|null $sink
     */
    private function captureResponseHeaders(\CurlHandle $ch, ?array &$sink): void
    {
        if ($sink === null) {
            return;
        }
        $sink = [];

        $this->setOption($ch, CURLOPT_HEADERFUNCTION, static function ($handle, string $line) use (&$sink): int {
            // The byte count cURL expects back is of the raw line, so it is taken before
            // any trimming. Returning a trimmed length aborts the transfer.
            $length = strlen($line);
            $trimmed = trim($line);

            if (stripos($trimmed, 'HTTP/') === 0) {
                $sink = [];
                return $length;
            }

            $parts = explode(':', $trimmed, 2);
            if (count($parts) === 2) {
                $sink[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return $length;
        });
    }

    /**
     * Turns a finished handle into the response array. `$body` is null when the transfer
     * itself failed, which is never a 4xx or 5xx: there is no status to report, so the
     * error text is the whole answer.
     *
     * A hop the destination policy refused reports status 0 and the refusal as its error,
     * so the redirect that led there never reads as the answer.
     *
     * @param \CurlHandle $ch
     * @param array<int, string> $headers
     * @param array<string, string> $responseHeaders
     * @return HttpResponse
     */
    private function readHandle(\CurlHandle $ch, ?string $body, string $url, #[\SensitiveParameter] array $headers, array $responseHeaders = [], ?string $refusal = null): array
    {
        if ($refusal !== null) {
            $body = null;
        }
        $status = $refusal === null ? $this->statusOf($ch) : 0;

        return [
            'ok'           => $body !== null && $status < 400,
            'status'       => $status,
            'body'         => $body ?? '',
            'error'        => $body === null ? ($refusal ?? $this->transportError($ch, $url, $headers)) : null,
            'errno'        => $this->errorNumberOf($ch),
            'content_type' => $this->contentTypeOf($ch),
            'headers'      => $responseHeaders,
            // A request that ran out of time says whether the server accepted the connection,
            // which tells a wrong address apart from a program that never answered.
            'connected'    => $refusal === null && $this->connectedOf($ch),
        ];
    }

    /**
     * The cURL error text with the request's own credentials redacted.
     *
     * It is the one place transport text enters a response, and every caller passes the
     * `error` field on to a log line or a Result message. Redacting here covers all of them,
     * where redacting at each caller covers only the callers someone remembered.
     *
     * @param array<int, string> $headers
     */
    private function transportError(\CurlHandle $ch, string $url, #[\SensitiveParameter] array $headers): string
    {
        $limit = $this->limits[$ch] ?? null;
        if ($limit !== null && $this->errorNumberOf($ch) === CURLE_ABORTED_BY_CALLBACK) {
            return sprintf('The answer was larger than %s, the most Tabularr reads from this address, so it was not read.', (new ByteFormatter())->formatRounded($limit));
        }

        return UrlRedactor::redactHttpMessage($this->handleError($ch), $url, $headers);
    }

    /**
     * A finished multi-handle read into a response, with the same failure logging the
     * single-request path does, which `log_failure: false` turns off on both. `duration_ms`
     * is the transfer's own time, which the loop's wall time cannot give each request.
     *
     * `curl_errno()` is the authority on whether the transfer happened, and it says so only
     * once the message queue has been drained. A body read from a handle whose error was
     * never harvested is an empty string that looks like a blank 200.
     *
     * @param \CurlHandle $ch
     * @param array<string, string> $headerBuffer
     * @param array<int, string> $headers
     * @return HttpResponse
     */
    private function readFinishedHandle(\CurlHandle $ch, string $url, array $headerBuffer, string $method = 'GET', #[\SensitiveParameter] array $headers = [], bool $logFailure = true, ?string $refusal = null): array
    {
        $body = curl_multi_getcontent($ch);
        $response = $this->readHandle($ch, curl_errno($ch) === CURLE_OK ? (string) $body : null, $url, $headers, $headerBuffer, $refusal);
        $response['duration_ms'] = intdiv((int) curl_getinfo($ch, CURLINFO_TOTAL_TIME_T), 1000);
        // Each answer of a batch writes the line a single request writes, so the time of every
        // request sent a few at a time reads in the debug log as one sent alone does.
        $this->logger->debug(sprintf(
            'response: %d in %s ms %s %s',
            $response['status'],
            CountFormatter::format($response['duration_ms']),
            $method,
            UrlRedactor::redact($url),
        ), LogCategory::forClass(self::class));

        if ($response['error'] !== null && $logFailure) {
            $this->logTransportFailure($response['error'], $method, $url);
        }

        return $response;
    }

    /**
     * Writes the one log line a transfer that never completed leaves behind.
     *
     * The level is `notice` rather than `error`, because the Logger's fourth channel turns
     * a warning or an error into a row on the Events page under Health, with the rendered
     * log line as its text. A host that did not answer is not a fault in this installation,
     * and this class cannot know what the caller lost, so an error here files transport
     * text under the channel that carries problems a user can act on. An install with no
     * outbound network then shows permanent Health noise reading
     * `Failed to connect to api.iconify.design:443` where a sentence belongs. The caller
     * decides what the failure means and records the user-facing event, the way
     * {@see \App\Connections\Registry\ConnectionMonitoringDuty} records
     * {@see \App\Core\Events\EventType::ConnectionLost} on a confirmed edge.
     *
     * The cURL detail belongs in the log file, and `notice` clears the default `info`
     * threshold, so it is still read without `--debug`. {@see transportError()} has
     * already redacted the request's own credentials from it.
     */
    private function logTransportFailure(string $error, string $method, string $url): void
    {
        $this->logger->notice(
            'HTTP request failed: ' . $error . ' (' . $method . ' ' . UrlRedactor::redact($url) . ')',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function intOption(array $options, string $key, int $default): int
    {
        $value = $options[$key] ?? null;
        return is_int($value) && $value > 0 ? $value : $default;
    }

    /**
     * A failure with no transfer behind it, so `errno` is `CURLE_OK`.
     *
     * The handle could not be made or the body could not be encoded, both of which happen
     * in this process before anything is sent. A caller reading `errno` to decide whether a
     * host is reachable learns nothing from those, which is the right answer: they say
     * nothing about the host.
     *
     * @return HttpResponse
     */
    private function failureResponse(string $error): array
    {
        return [
            'ok'           => false,
            'status'       => 0,
            'body'         => '',
            'error'        => $error,
            'errno'        => CURLE_OK,
            'content_type' => '',
        ];
    }
}
