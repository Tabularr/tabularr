<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Config\SettingsRegistry;
use App\Core\Http\SystemCertificateStore;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;

/**
 * What {@see \App\Core\Http\HttpClient} actually configures a handle to do, and what it
 * makes of the answer. Read back through the libcurl seam.
 *
 * Why these could not be asserted before
 *
 * A cURL handle is write-only. There is no `curl_getopt`, so until the five libcurl calls
 * on the single-handle path became overridable methods, every option this class sets was
 * invisible to a test: the assertions had to be about the *policy object* being consulted
 * ({@see HttpClientSecureTransportTest}) or about a transfer that had to reach a real
 * server. Mutation testing measured the size of the hole. Twenty `curl_setopt` calls
 * could be deleted individually with the whole suite green, among them the two that pin
 * the update transport to https for the entire redirect chain, the `NOBODY` that stops a
 * HEAD hanging, and both of the loopback proxy-bypass options.
 *
 * The reason that matters more than the count: this is the deepest frame of every
 * outbound call the app makes, and several of these options are the *only* expression of
 * a security decision. `secure_transport` exists because {@see \App\Updates} ends by
 * running an elevated installer against a SHA-256 fetched over one of these connections;
 * if `CURLOPT_REDIR_PROTOCOLS_STR` quietly stopped being set, a single 301 would take
 * that fetch to plaintext and nothing anywhere would say so.
 *
 * What is faked, and what is not
 *
 * {@see FakeCurlHttpClient} replaces the transfer, not the class: the handle is real, and
 * every line of `request()`, `get()`, `post()`, `put()`, `head()` and `getToStream()` runs
 * as written. Only the five seam methods answer from a script, which is also what makes
 * the *branches the development host cannot enter* testable at all: a 4xx from a server, a refused
 * connection, a redirect chain that replays the header callback, and a download that
 * outruns its byte cap are one line of setup each here and an afternoon of infrastructure
 * otherwise.
 *
 * @phpstan-import-type SpyEntry from SpyLogger
 */
final class HttpClientHandleConfigurationTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;

    private const string URL = 'https://media.example.test/api/v3/series';

    private const string NO_HEALTH_EVENT
        = 'A line at warning or above reaches EventBuffer and becomes a Health row on the Events page.';

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    private function client(bool $verify = true): FakeCurlHttpClient
    {
        return new FakeCurlHttpClient($this->logger, new ScriptedTlsPolicy($verify), self::destinationPolicy());
    }

    /**
     * The entries {@see \App\Core\Events\EventBuffer} would turn into Events page rows.
     *
     * Its `write()` admits warning and error and nothing else, so this is the set that has
     * to stay empty for a transport failure.
     *
     * @param list<SpyEntry> $entries
     * @return list<SpyEntry>
     */
    private static function atTheEventFloor(array $entries): array
    {
        return array_values(array_filter(
            $entries,
            static fn(array $e): bool => $e['level'] === LogLevel::Warning || $e['level'] === LogLevel::Error,
        ));
    }

    //  Timeouts and the option parser behind them

    /**
     * The two timeouts come from {@see SettingsRegistry} and are set on every handle. A
     * missing `CURLOPT_TIMEOUT` is not a slower request. It is a worker that can be
     * parked for ever by one unresponsive Servarr box.
     */
    public function testBothTimeoutsAreAlwaysSetFromTheRegistryDefaults(): void
    {
        $client = $this->client();
        $client->get(self::URL);

        self::assertSame(SettingsRegistry::HTTP_CONNECT_TIMEOUT_SECONDS, $client->option(CURLOPT_CONNECTTIMEOUT));
        self::assertSame(SettingsRegistry::HTTP_TIMEOUT_SECONDS, $client->option(CURLOPT_TIMEOUT));
    }

    /**
     * A download given `stall_seconds` has no time limit as a whole and ends when it stands still
     * that long, because a large file over a slow connection still moves.
     */
    public function testADownloadThatMayStandStillHasNoTimeLimitAsAWhole(): void
    {
        $client = $this->client();
        $sink = fopen('php://memory', 'w+b');
        self::assertIsResource($sink);
        $client->getToStream(self::URL, $sink, [], ['stall_seconds' => 60]);
        fclose($sink);

        self::assertSame(0, $client->option(CURLOPT_TIMEOUT));
        self::assertSame(SettingsRegistry::DOWNLOAD_STALL_BYTES_PER_SECOND, $client->option(CURLOPT_LOW_SPEED_LIMIT));
        self::assertSame(60, $client->option(CURLOPT_LOW_SPEED_TIME));
        self::assertSame(SettingsRegistry::HTTP_CONNECT_TIMEOUT_SECONDS, $client->option(CURLOPT_CONNECTTIMEOUT));
    }

    public function testAPerRequestTimeoutOverridesTheDefault(): void
    {
        $client = $this->client();
        $client->get(self::URL, [], ['connect_timeout' => 3, 'timeout' => 47]);

        self::assertSame(3, $client->option(CURLOPT_CONNECTTIMEOUT));
        self::assertSame(47, $client->option(CURLOPT_TIMEOUT));
    }

    /**
     *  The option parser accepts only a positive int, and every other shape falls
     * back to the registry default rather than reaching cURL. `0` is the value that
     * matters: to libcurl `CURLOPT_TIMEOUT => 0` means *no timeout at all*, so a config
     * that arrived as an empty string, a null, or a numeric string would otherwise turn
     * the guard above into its exact opposite.
     *
     * @param mixed $supplied
     */
    #[DataProvider('rejectedTimeoutProvider')]
    public function testOnlyAPositiveIntegerOverridesATimeout(string $_case, mixed $supplied): void
    {
        $client = $this->client();
        // @phpstan-ignore argument.type (a wrong shape is exactly what is under test)
        $client->get(self::URL, [], ['timeout' => $supplied]);

        self::assertSame(
            SettingsRegistry::HTTP_TIMEOUT_SECONDS,
            $client->option(CURLOPT_TIMEOUT),
            'Anything that is not a positive int must leave the default standing.',
        );
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function rejectedTimeoutProvider(): iterable
    {
        yield 'zero means "no timeout" to libcurl' => ['zero', 0];
        yield 'a negative value'                   => ['negative', -1];
        yield 'a numeric string'                   => ['string', '30'];
        yield 'null'                               => ['null', null];
        yield 'a float'                            => ['float', 30.0];
    }

    //  TLS: both directions, set explicitly

    /**
     * The strict case is written out rather than left to cURL's defaults, so "we verify
     * certificates" is a property of our stated policy and not of the library's defaults,
     * which move. `VERIFYHOST` is 2. It has only "off" (0) and "match the hostname" (2),
     * and 1 has meant nothing since libcurl 7.66.
     */
    public function testAVerifyingPolicyPinsBothCertificateOptions(): void
    {
        $client = $this->client(verify: true);
        $client->get(self::URL);

        self::assertTrue($client->option(CURLOPT_SSL_VERIFYPEER));
        self::assertSame(2, $client->option(CURLOPT_SSL_VERIFYHOST));
    }

    /**
     * Every handle trusts the system's certificate store as well as the bundle the ini names,
     * whatever the policy and on the strict update transport too, because a computer that
     * inspects encrypted connections refuses every request a handle without it makes.
     */
    public function testEveryHandleTrustsTheSystemCertificateStore(): void
    {
        foreach ([[true, []], [false, []], [false, ['secure_transport' => true]]] as [$verify, $options]) {
            $client = $this->client(verify: $verify);
            $client->get(self::URL, [], $options);
            self::assertSame(SystemCertificateStore::sslOptions(), $client->option(CURLOPT_SSL_OPTIONS));
        }

        $client = $this->client();
        $sink = fopen('php://memory', 'w+b');
        self::assertIsResource($sink);
        $client->getToStream(self::URL, $sink);
        fclose($sink);
        self::assertSame(SystemCertificateStore::sslOptions(), $client->option(CURLOPT_SSL_OPTIONS), 'The download path makes its own handle.');
    }

    /**
     * Emby took 31 s for one album page, and the log said only that a request went out. The
     * answer's time is what tells a slow server from a stuck caller.
     */
    public function testAResponseIsLoggedWithItsTimeAndAnUnredactedNothing(): void
    {
        $client = $this->client();
        $client->durationMs = 31204;
        $response = $client->get('http://emby.lan:8096/Items?api_key=SECRET&Limit=500');

        self::assertSame(31204, $response['duration_ms'] ?? null);
        $lines = array_values(array_filter(
            $this->logger->entries,
            static fn(array $e): bool => $e['level'] === LogLevel::Debug
                && is_string($e['message'])
                && str_starts_with($e['message'], 'response: '),
        ));
        self::assertCount(1, $lines);
        self::assertIsString($lines[0]['message']);
        self::assertStringContainsString('response: 200 in 31,204 ms GET http://emby.lan:8096/Items', $lines[0]['message']);
        self::assertStringNotContainsString('SECRET', $lines[0]['message']);
    }

    /** And the relaxed case. The self-signed LAN host the setting exists for. */
    public function testARelaxingPolicyTurnsBothOffAndSaysSo(): void
    {
        $client = $this->client(verify: false);
        $client->get(self::URL);

        self::assertFalse($client->option(CURLOPT_SSL_VERIFYPEER));
        self::assertSame(0, $client->option(CURLOPT_SSL_VERIFYHOST));
        self::assertNotSame(
            [],
            array_filter(
                $this->logger->entries,
                static fn(array $e): bool => $e['level'] === LogLevel::Debug
                    && is_string($e['message'])
                    && str_contains($e['message'], 'TLS verification relaxed'),
            ),
            'Relaxing verification is worth a breadcrumb; it is the state an operator forgets they set.',
        );
    }

    /**
     *  `secure_transport` is a different trust model, not extra care: it verifies
     * regardless of the operator setting and pins the protocol for the whole redirect
     * chain. Both halves are load-bearing and both were deletable.
     */
    public function testSecureTransportVerifiesAndPinsHttpsForTheWholeRedirectChain(): void
    {
        $client = $this->client(verify: false);
        $client->get(self::URL, [], ['secure_transport' => true]);

        self::assertTrue(
            $client->option(CURLOPT_SSL_VERIFYPEER),
            'The operator policy says relax; the update transport must not be allowed to.',
        );
        self::assertSame(2, $client->option(CURLOPT_SSL_VERIFYHOST));
        self::assertSame('https', $client->option(CURLOPT_PROTOCOLS_STR));
        self::assertSame(
            'https',
            $client->option(CURLOPT_REDIR_PROTOCOLS_STR),
            'The redirect set is the half that matters: cURL follows 301s to plain HTTP by default.',
        );
    }

    /**
     * The `_STR` pair is libcurl 7.85+ and the bitmask pair is what an older runtime has,
     * so one of the two branches runs and the other must not. Setting both would be
     * harmless, but setting *neither* is the failure this guard was written to avoid, and
     * a conjunction turned into a disjunction produces exactly that on the old runtime.
     */
    public function testExactlyOneProtocolPinningStyleIsUsed(): void
    {
        $client = $this->client();
        $client->get(self::URL, [], ['secure_transport' => true]);

        $strPair = $client->wasSet(CURLOPT_PROTOCOLS_STR) && $client->wasSet(CURLOPT_REDIR_PROTOCOLS_STR);
        $maskPair = $client->wasSet(CURLOPT_PROTOCOLS) && $client->wasSet(CURLOPT_REDIR_PROTOCOLS);

        self::assertTrue($strPair || $maskPair, 'https must be pinned by one style or the other');
        self::assertFalse($strPair && $maskPair, 'and by only one — the runtime decides which');
    }

    /** Without the flag, a request and its redirects take http and https alone, so Servarr over http:// works. */
    public function testAnOrdinaryRequestAndItsRedirectsTakeHttpAndHttpsAlone(): void
    {
        $client = $this->client();
        $client->get(self::URL, [], ['follow_location' => true]);

        if ($client->wasSet(CURLOPT_PROTOCOLS_STR)) {
            self::assertSame('http,https', $client->option(CURLOPT_PROTOCOLS_STR));
            self::assertSame('http,https', $client->option(CURLOPT_REDIR_PROTOCOLS_STR));
        } else {
            self::assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $client->option(CURLOPT_PROTOCOLS));
            self::assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $client->option(CURLOPT_REDIR_PROTOCOLS));
        }
        self::assertSame(10, $client->option(CURLOPT_MAXREDIRS));
    }

    //  The host cURL is handed

    /**
     * The Linux runtime's libcurl has no libidn2, so a host typed with accents reaches it
     * only in the ASCII form this client writes. The single and concurrent paths share one
     * handle setup, and the streamed path has its own, so each of the two must convert.
     */
    public function testAUnicodeHostReachesCurlInItsAsciiFormOnEveryPath(): void
    {
        $client = $this->client();
        $client->get('http://plëx.local:32400/identity');
        self::assertSame('http://xn--plx-kma.local:32400/identity', $client->handleUrl);

        $sink = $this->sink();
        $client->getToStream('https://bücher.example/cover.jpg', $sink);
        self::assertSame('https://xn--bcher-kva.example/cover.jpg', $client->handleUrl);
        fclose($sink);
    }

    public function testAnAsciiUrlReachesCurlUnchanged(): void
    {
        $client = $this->client();
        $client->get(self::URL);

        self::assertSame(self::URL, $client->handleUrl);
    }

    //  The loopback proxy bypass

    /**
     *  libcurl reads `http_proxy` straight out of the environment, so a call to our own
     * web tier gets proxied by a variable nobody in this codebase set. The failure is the
     * misleading kind: the connect succeeds (to the proxy), nothing comes back, and the
     * transfer dies on the total timeout, which reads in a log as "our own web tier is
     * wedged".
     *
     * @param non-empty-string $url
     */
    #[DataProvider('loopbackUrlProvider')]
    public function testALoopbackCallIsTakenOffWhateverProxyTheEnvironmentConfigured(string $url): void
    {
        $client = $this->client();
        $client->get($url);

        self::assertSame('', $client->option(CURLOPT_PROXY));
        self::assertSame('localhost,127.0.0.1,::1', $client->option(CURLOPT_NOPROXY));
    }

    /** @return iterable<string, array{string}> */
    public static function loopbackUrlProvider(): iterable
    {
        yield 'by name'    => ['http://localhost:8989/api/v3/system/status'];
        yield 'by v4'      => ['http://127.0.0.1:8989/api/v3/system/status'];
        yield 'by v6'      => ['http://[::1]:8989/api/v3/system/status'];
    }

    /**
     * And a LAN address is left on it. A proxy is exactly what that is for, and stripping
     * it would break the deployments that need one to reach the internet at all.
     */
    public function testANonLoopbackCallIsLeftOnTheProxy(): void
    {
        $client = $this->client();
        $client->get('http://192.168.1.4:8989/api/v3/series');

        self::assertFalse($client->wasSet(CURLOPT_PROXY));
        self::assertFalse($client->wasSet(CURLOPT_NOPROXY));
    }

    //  Method, body and headers

    /** The verb is uppercased, so `get`/`Get` reach the server as GET. */
    public function testTheMethodIsUppercasedBeforeItReachesTheHandle(): void
    {
        $client = $this->client();
        $client->request('patch', self::URL);

        self::assertSame('PATCH', $client->option(CURLOPT_CUSTOMREQUEST));
    }

    /**
     *  A HEAD must go out with `NOBODY`, or cURL blocks waiting for a body some static
     * routes will never send. The connection-probe path is built on `head()`, so the
     * symptom of losing this is a Settings page that hangs rather than reports.
     */
    public function testAHeadRequestGoesOutAsNobodyAndNothingElseDoes(): void
    {
        $head = $this->client();
        $head->head(self::URL);
        self::assertTrue($head->option(CURLOPT_NOBODY));
        self::assertSame('HEAD', $head->option(CURLOPT_CUSTOMREQUEST));

        $get = $this->client();
        $get->get(self::URL);
        self::assertFalse($get->wasSet(CURLOPT_NOBODY), 'a GET that sends NOBODY receives nothing');
    }

    public function testAJsonBodyIsEncodedOntoTheHandleWithAContentTypeHeader(): void
    {
        $client = $this->client();
        $client->post(self::URL, ['X-Api-Key: secret'], ['name' => 'Anime', 'monitored' => true]);

        self::assertSame('{"name":"Anime","monitored":true}', $client->option(CURLOPT_POSTFIELDS));
        self::assertSame(
            ['X-Api-Key: secret', 'Content-Type: application/json'],
            $client->option(CURLOPT_HTTPHEADER),
        );
    }

    /**
     * A caller that set its own content type keeps it. The scan is case-insensitive and
     * anchored at position 0. A header whose *value* mentions content-type is not a
     * content-type header, and appending a second one makes the request ambiguous.
     */
    public function testACallerSuppliedContentTypeIsNotDuplicated(): void
    {
        $client = $this->client();
        $client->post(self::URL, ['content-type: application/xml'], ['a' => 1]);

        self::assertSame(['content-type: application/xml'], $client->option(CURLOPT_HTTPHEADER));
    }

    public function testAHeaderThatMerelyMentionsContentTypeDoesNotCountAsOne(): void
    {
        $client = $this->client();
        $client->post(self::URL, ['X-Note: content-type: none'], ['a' => 1]);

        self::assertSame(
            ['X-Note: content-type: none', 'Content-Type: application/json'],
            $client->option(CURLOPT_HTTPHEADER),
        );
    }

    /**
     * The header list is re-indexed before it goes to cURL, which requires a packed array:
     * callers build these with `array_filter()` and hand over gapped keys.
     */
    public function testAGappedHeaderListIsRepackedBeforeItReachesCurl(): void
    {
        $client = $this->client();
        $client->request('GET', self::URL, [3 => 'A: 1', 9 => 'B: 2']);

        self::assertSame(['A: 1', 'B: 2'], $client->option(CURLOPT_HTTPHEADER));
    }

    /** No headers, no header option. An empty list is not a header set. */
    public function testAnEmptyHeaderListSetsNoHeaderOption(): void
    {
        $client = $this->client();
        $client->get(self::URL);

        self::assertFalse($client->wasSet(CURLOPT_HTTPHEADER));
    }

    /** A body-less request sets no POSTFIELDS: `get()` passes null, not `[]`. */
    public function testAGetCarriesNoBody(): void
    {
        $client = $this->client();
        $client->get(self::URL);

        self::assertFalse($client->wasSet(CURLOPT_POSTFIELDS));
    }

    /**
     * A body that cannot be encoded is a failure response, not a request. The transfer
     * must never start. An INF in a payload is a bug upstream, and sending half of it is
     * worse than sending none.
     */
    public function testABodyThatCannotBeEncodedFailsBeforeAnyTransfer(): void
    {
        $client = $this->client();
        $response = $client->post(self::URL, [], ['bad' => INF]);

        self::assertFalse($response['ok']);
        self::assertSame(0, $response['status']);
        self::assertNotNull($response['error']);
        // Prefix, not "contains": the caller shows this to an operator, and a message
        // that opens with the raw json_encode() text and explains itself afterwards is a
        // different message. The encoder's own reason must survive too.
        self::assertStringStartsWith('JSON encoding failed: ', (string) $response['error']);
        self::assertStringContainsString('Inf', (string) $response['error']);
        self::assertSame(0, $client->executeCount, 'nothing may go on the wire');
    }

    //  follow_location

    public function testRedirectsAreNotFollowedUnlessAskedFor(): void
    {
        $off = $this->client();
        $off->get(self::URL);
        self::assertFalse($off->wasSet(CURLOPT_FOLLOWLOCATION));

        $on = $this->client();
        $on->get(self::URL, [], ['follow_location' => true]);
        self::assertTrue($on->option(CURLOPT_FOLLOWLOCATION));
    }

    /**
     * The flag is compared against `true`, not merely truthy: `follow_location` is read
     * out of caller-supplied option arrays that also carry strings and ints, and
     * `'0'`/`1` must not silently hand the destination to the server.
     */
    public function testOnlyABooleanTrueTurnsRedirectFollowingOn(): void
    {
        foreach ([1, '1', 'yes', [1]] as $truthy) {
            $client = $this->client();
            // @phpstan-ignore argument.type (a wrong shape is exactly what is under test)
            $client->get(self::URL, [], ['follow_location' => $truthy]);
            self::assertFalse(
                $client->wasSet(CURLOPT_FOLLOWLOCATION),
                'A truthy non-boolean must not enable redirects.',
            );
        }
    }

    //  Reading the answer back

    /**
     *  The 400 boundary. `ok` is false from 400 up and true below it, and this is the
     * flag every caller in the app branches on. A `<=` here makes a 400 Bad Request read
     * as a successful call whose body happens to be an error document.
     */
    #[DataProvider('statusProvider')]
    public function testOkFollowsTheFourHundredBoundary(int $status, bool $expected): void
    {
        $client = $this->client();
        $client->status = $status;
        $client->body = '{"ok":true}';

        $response = $client->get(self::URL);

        self::assertSame($expected, $response['ok']);
        self::assertSame($status, $response['status']);
        self::assertNull($response['error'], 'a 4xx is an answer, not a transport failure');
    }

    /** @return iterable<string, array{int, bool}> */
    public static function statusProvider(): iterable
    {
        yield '200 OK'                  => [200, true];
        yield '204 No Content'          => [204, true];
        yield '399, just below the line' => [399, true];
        yield '400 Bad Request'         => [400, false];
        yield '401 Unauthorized'        => [401, false];
        yield '500 Server Error'        => [500, false];
    }

    /**
     * A transfer that never happened is the one case that is never a 4xx: there is no
     * status to report, so the error text is the whole answer and the body is empty.
     */
    public function testAFailedTransferReportsTheErrorRatherThanAStatus(): void
    {
        $client = $this->client();
        $client->body = false;
        $client->error = 'Could not resolve host: media.example.test';
        $client->status = 0;

        $response = $client->get(self::URL);

        self::assertFalse($response['ok']);
        self::assertSame(0, $response['status']);
        self::assertSame('', $response['body']);
        self::assertSame('Could not resolve host: media.example.test', $response['error']);
    }

    /** A successful transfer returns the body and no error, whatever the status. */
    public function testASuccessfulTransferCarriesTheBodyAndNoError(): void
    {
        $client = $this->client();
        $client->body = '{"series":[]}';
        $client->contentType = 'application/json; charset=utf-8';

        $response = $client->get(self::URL);

        self::assertSame('{"series":[]}', $response['body']);
        self::assertNull($response['error']);
        self::assertSame('application/json; charset=utf-8', $response['content_type']);
    }

    /**
     * A failed transfer writes one notice, naming the method and the URL, and nothing at
     * warning or above.
     *
     * The level is the assertion that matters. `EventBuffer` is a Logger sink gated at
     * warning, so an error here becomes a row on the Events page under Health reading
     * `HTTP request failed: Failed to connect to api.iconify.design:443 after 4 ms`. Seven
     * of the twenty-nine events on a quiet offline install were that line. A host that did
     * not answer is the caller's news to report, in the caller's words, and the transport's
     * job is the log line.
     */
    public function testAFailedTransferIsLoggedAsANoticeWithItsMethodAndUrl(): void
    {
        $client = $this->client();
        $client->body = false;
        $client->error = 'Connection refused';
        $client->put(self::URL, [], ['a' => 1]);

        $notices = array_values(array_filter(
            $this->logger->entries,
            static fn(array $e): bool => $e['level'] === LogLevel::Notice,
        ));

        self::assertCount(1, $notices);
        self::assertIsString($notices[0]['message']);
        self::assertStringContainsString('Connection refused', $notices[0]['message']);
        self::assertStringContainsString('PUT', $notices[0]['message']);
        self::assertSame([], self::atTheEventFloor($this->logger->entries), self::NO_HEALTH_EVENT);
    }

    /**
     * `log_failure: false` is for the probes that expect to fail. A Settings page testing
     * an unconfigured connection should not fill the log at all. It suppresses the line and
     * nothing else: the caller still gets the error in the response.
     */
    public function testAQuietProbeStillReturnsTheErrorItDoesNotLog(): void
    {
        $client = $this->client();
        $client->body = false;
        $client->error = 'Connection refused';

        $response = $client->get(self::URL, [], ['log_failure' => false]);

        self::assertSame('Connection refused', $response['error']);
        self::assertSame(
            [],
            array_filter($this->logger->entries, static fn(array $e): bool => $e['level'] === LogLevel::Notice),
        );
    }

    /** And a successful transfer never logs a failure, whatever `log_failure` says. */
    public function testASuccessNeverLogsAFailure(): void
    {
        $client = $this->client();
        $client->body = 'fine';
        $client->get(self::URL);

        self::assertSame(
            [],
            array_filter(
                $this->logger->entries,
                static fn(array $e): bool => $e['level'] === LogLevel::Notice
                    || $e['level'] === LogLevel::Warning
                    || $e['level'] === LogLevel::Error,
            ),
        );
    }

    //  The response-header sink

    /**
     * Headers are lower-cased, split at the first colon only, and trimmed. The value half
     * of a `date` header contains colons, and a split that took them all would truncate
     * every timestamp the app reads.
     */
    public function testResponseHeadersAreCollectedLowerCasedAndSplitAtTheFirstColon(): void
    {
        $client = $this->client();
        $client->responseHeaderLines = [
            "HTTP/1.1 200 OK\r\n",
            "Content-Type: application/json\r\n",
            "Date: Tue, 02 Sep 2026 10:20:30 GMT\r\n",
            "\r\n",
        ];

        $response = $client->request('GET', self::URL);

        self::assertSame(
            ['content-type' => 'application/json', 'date' => 'Tue, 02 Sep 2026 10:20:30 GMT'],
            $response['headers'] ?? null,
        );
    }

    /**
     *  With `follow_location` on, cURL replays the callback once per hop, so the buffer
     * is cleared on every status line. A merge across hops leaves a redirect's header
     * standing whenever the final response omits that name. And "the final response's
     * headers" is what a caller asking for headers means.
     */
    public function testARedirectChainYieldsOnlyTheFinalResponsesHeaders(): void
    {
        $client = $this->client();
        $client->responseHeaderLines = [
            "HTTP/1.1 301 Moved Permanently\r\n",
            "Location: https://elsewhere.example.test/x\r\n",
            "X-Only-On-The-Redirect: yes\r\n",
            "\r\n",
            "HTTP/1.1 200 OK\r\n",
            "Content-Type: image/jpeg\r\n",
            "\r\n",
        ];

        $response = $client->request('GET', self::URL, [], null, ['follow_location' => true]);

        self::assertSame(['content-type' => 'image/jpeg'], $response['headers'] ?? null);
    }

    /**
     *  The callback must return the length of the raw line. cURL treats a shorter
     * return as a write error and aborts the transfer, so trimming before measuring would
     * kill every response that has a header at all. Including the CRLF terminator, which
     * parses as nothing and still has to be counted.
     */
    public function testTheHeaderCallbackReturnsTheRawLineLengthIncludingItsTerminator(): void
    {
        $client = $this->client();
        $client->responseHeaderLines = [
            "HTTP/1.1 200 OK\r\n",
            "Content-Type: application/json\r\n",
            "\r\n",
        ];

        $client->request('GET', self::URL);

        self::assertSame(
            array_map(strlen(...), $client->responseHeaderLines),
            $client->headerCallbackReturns,
        );
    }

    /**
     * The sink is installed on every single-request transfer. `get()`, `post()` and the
     * rest all route through `request()`, which always collects. And on none of the
     * streamed ones, where the response is a file and the caller never gets a `headers`
     * key to read. The guard inside {@see \App\Core\Http\HttpClient::captureResponseHeaders()}
     * is what keeps `getToStream()` from paying a callback per header line for a set
     * nothing will look at.
     */
    public function testEverySingleRequestCollectsHeadersAndNoStreamedOneDoes(): void
    {
        foreach (['get', 'head'] as $verb) {
            $client = $this->client();
            $client->{$verb}(self::URL);
            self::assertTrue(
                $client->wasSet(CURLOPT_HEADERFUNCTION),
                $verb . '() must collect headers: its response carries a headers key.',
            );
        }

        $streamed = $this->client();
        $sink = $this->sink();
        $streamed->getToStream(self::URL, $sink);
        self::assertFalse(
            $streamed->wasSet(CURLOPT_HEADERFUNCTION),
            'A streamed download reports no headers, so it must not pay to parse them.',
        );
        fclose($sink);
    }

    //  getToStream: the sink, the cap and the progress callback

    /**
     * @return resource
     */
    private function sink()
    {
        $sink = fopen('php://temp', 'w+b');
        self::assertIsResource($sink);

        return $sink;
    }

    public function testAStreamedGetWritesToTheSinkAndCarriesNoBody(): void
    {
        $client = $this->client();
        $sink = $this->sink();
        $client->contentType = 'image/jpeg';

        $response = $client->getToStream(self::URL, $sink);

        self::assertSame('GET', $client->option(CURLOPT_CUSTOMREQUEST));
        self::assertSame($sink, $client->option(CURLOPT_FILE));
        self::assertSame('', $response['body'], 'the bytes went to the sink, not into memory');
        self::assertTrue($response['ok']);
        self::assertSame('image/jpeg', $response['content_type']);
        fclose($sink);
    }

    /** The streamed path is a second copy of the handle setup; it gets the same timeouts. */
    public function testAStreamedGetHonorsTheSameTimeoutOptions(): void
    {
        $client = $this->client();
        $sink = $this->sink();
        $client->getToStream(self::URL, $sink, [], ['connect_timeout' => 2, 'timeout' => 9]);

        self::assertSame(2, $client->option(CURLOPT_CONNECTTIMEOUT));
        self::assertSame(9, $client->option(CURLOPT_TIMEOUT));
        fclose($sink);
    }

    /**
     * …and the same 400 boundary on the way back, sat exactly on it. `getToStream()` is a
     * second, hand-written copy of the handle setup and the response shaping, so every
     * rule the single-request path holds has to be asserted here too or the copy drifts.
     * which is the failure its own docblock names ("the parallel one skips TLS
     * verification").
     */
    #[DataProvider('statusProvider')]
    public function testAStreamedGetAppliesTheSameStatusBoundary(int $status, bool $expected): void
    {
        $client = $this->client();
        $client->status = $status;
        $sink = $this->sink();

        self::assertSame($expected, $client->getToStream(self::URL, $sink)['ok']);
        fclose($sink);
    }

    /** The streamed path takes a loopback call off the environment's proxy too. */
    public function testAStreamedLoopbackDownloadIsAlsoTakenOffTheProxy(): void
    {
        $client = $this->client();
        $sink = $this->sink();
        $client->getToStream('http://127.0.0.1:8989/MediaCover/1/poster.jpg', $sink);

        self::assertSame('', $client->option(CURLOPT_PROXY));
        self::assertSame('localhost,127.0.0.1,::1', $client->option(CURLOPT_NOPROXY));
        fclose($sink);
    }

    /** And follows redirects only when told to. Artwork hosts redirect constantly. */
    public function testAStreamedGetFollowsRedirectsOnlyWhenAsked(): void
    {
        $off = $this->client();
        $sinkA = $this->sink();
        $off->getToStream(self::URL, $sinkA);
        self::assertFalse($off->wasSet(CURLOPT_FOLLOWLOCATION));
        fclose($sinkA);

        $on = $this->client();
        $sinkB = $this->sink();
        $on->getToStream(self::URL, $sinkB, [], ['follow_location' => true]);
        self::assertTrue($on->option(CURLOPT_FOLLOWLOCATION));
        fclose($sinkB);

        $truthy = $this->client();
        $sinkC = $this->sink();
        // @phpstan-ignore argument.type (a wrong shape is exactly what is under test)
        $truthy->getToStream(self::URL, $sinkC, [], ['follow_location' => 1]);
        self::assertFalse($truthy->wasSet(CURLOPT_FOLLOWLOCATION), 'only a boolean true');
        fclose($sinkC);
    }

    /** Request headers reach a streamed download: an artwork host wants its API key. */
    public function testAStreamedGetSendsItsRequestHeaders(): void
    {
        $withHeaders = $this->client();
        $sinkA = $this->sink();
        $withHeaders->getToStream(self::URL, $sinkA, [7 => 'X-Plex-Token: t']);
        self::assertSame(['X-Plex-Token: t'], $withHeaders->option(CURLOPT_HTTPHEADER));
        fclose($sinkA);

        $without = $this->client();
        $sinkB = $this->sink();
        $without->getToStream(self::URL, $sinkB);
        self::assertFalse($without->wasSet(CURLOPT_HTTPHEADER));
        fclose($sinkB);
    }

    /** A streamed GET whose caller names no limit stops at the stream limit, so no server can fill a disk. */
    public function testAPlainStreamedGetStopsAtTheStreamLimit(): void
    {
        $client = $this->client();
        $client->progressTicks = [[0, SettingsRegistry::HTTP_STREAM_MAX_BYTES], [0, SettingsRegistry::HTTP_STREAM_MAX_BYTES + 1]];
        $sink = $this->sink();
        $response = $client->getToStream(self::URL, $sink);

        self::assertFalse($client->option(CURLOPT_NOPROGRESS), 'NOPROGRESS must be false for the callback to fire');
        self::assertTrue($client->abortedByProgress, 'a stream past the default limit was not stopped');
        self::assertFalse($response['ok']);
        fclose($sink);
    }

    /**
     *  The byte cap. `max_bytes` is what stops a cover-art fetch from a misbehaving or
     * hostile host filling the disk, and it is enforced by aborting from inside the
     * progress callback. The only place a transfer can be stopped mid-flight. The cap is
     * a *ceiling*: exactly `max_bytes` is allowed through and one byte more is not.
     */
    public function testTheByteCapAbortsTheTransferOnceItIsExceededAndNotBefore(): void
    {
        $under = $this->client();
        $under->progressTicks = [[0, 1], [0, 500], [0, 1000]];
        $sinkA = $this->sink();
        $under->getToStream(self::URL, $sinkA, [], ['max_bytes' => 1000]);
        self::assertFalse($under->abortedByProgress, 'exactly max_bytes is within the cap');
        fclose($sinkA);

        $over = $this->client();
        $over->progressTicks = [[0, 999], [0, 1001]];
        $sinkB = $this->sink();
        $response = $over->getToStream(self::URL, $sinkB, [], ['max_bytes' => 1000]);
        self::assertTrue($over->abortedByProgress, 'one byte past the cap must stop the transfer');
        self::assertFalse($response['ok']);
        self::assertNotNull($response['error']);
        fclose($sinkB);
    }

    /**
     *  A deliberate abort is silent when the caller says so. And loud when it does not.
     *
     * A cap is the one thing that produces a failure the caller ASKED for: cURL reports
     * the abort as `Callback aborted`, and an ERROR line went into the application log
     * every time something worked exactly as designed. `log_failure` was read by
     * `request()` and ignored here, which was the wrong way round. The option's whole
     * reason to exist is a capped transfer, and both paths take caps now.
     *
     * The other half of the pair matters as much: the default is still to log, so silencing
     * has to be asked for and a genuinely broken download is still reported.
     */
    public function testAStreamedAbortIsLoggedUnlessTheCallerAskedForSilence(): void
    {
        $quiet = $this->client();
        $quiet->body = false;
        $quiet->error = 'Callback aborted';
        $sinkA = $this->sink();
        $response = $quiet->getToStream(self::URL, $sinkA, [], ['max_bytes' => 10, 'log_failure' => false]);
        fclose($sinkA);

        self::assertSame('Callback aborted', $response['error'], 'The caller is still told.');
        self::assertSame(
            [],
            array_filter($this->logger->entries, static fn(array $e): bool => $e['level'] === LogLevel::Notice),
            'A cap the caller set is not a failure worth a line.',
        );

        $this->logger = new SpyLogger();
        $loud = $this->client();
        $loud->body = false;
        $loud->error = 'Connection refused';
        $sinkB = $this->sink();
        $loud->getToStream(self::URL, $sinkB);
        fclose($sinkB);

        self::assertCount(
            1,
            array_filter($this->logger->entries, static fn(array $e): bool => $e['level'] === LogLevel::Notice),
            'Logging is still the default, or a broken download goes unreported.',
        );
        self::assertSame([], self::atTheEventFloor($this->logger->entries), self::NO_HEALTH_EVENT);
    }

    /** The cap installs the callback and turns cURL's progress reporting on. */
    public function testTheByteCapAloneIsEnoughToInstallTheCallback(): void
    {
        $client = $this->client();
        $sink = $this->sink();
        $client->getToStream(self::URL, $sink, [], ['max_bytes' => 10]);

        self::assertFalse($client->option(CURLOPT_NOPROGRESS), 'NOPROGRESS must be false for the callback to fire');
        self::assertTrue($client->wasSet(CURLOPT_PROGRESSFUNCTION));
        fclose($sink);
    }

    /**
     * An ordinary GET is capped too, and an uncapped one carries no progress machinery.
     *
     * `max_bytes` was read only by `getToStream()`, so every other method took the option
     * and ignored it. {@see \App\Web\Controllers\IconProxyController} passed it to
     * `get()` and had no cap at all, in a path that fetches third-party bytes into a
     * worker's memory, and the test over it asserted the option had been passed. An
     * option that is declared for every caller and honored by one is a trap rather than
     * a policy.
     *
     * The abort is proven against a real 2 MiB body in
     * {@see \Tests\Integration\Core\Http\HttpClientByteCapTest}. This is the cheap
     * half: the machinery is on the handle, and only when it was asked for.
     */
    public function testAPlainGetInstallsTheByteCapAndTheDefaultWhenThereIsNone(): void
    {
        $capped = $this->client();
        $capped->progressTicks = [[0, 900], [0, 1001]];
        $response = $capped->get(self::URL, [], ['max_bytes' => 1000, 'log_failure' => false]);

        self::assertFalse($capped->option(CURLOPT_NOPROGRESS), 'NOPROGRESS must be false for the callback to fire');
        self::assertTrue($capped->abortedByProgress, 'a body past the cap was not stopped');
        self::assertSame(CURLE_ABORTED_BY_CALLBACK, $response['errno']);
        self::assertFalse($response['ok']);

        // A caller that names no limit gets the default, so a broken server cannot fill a
        // worker's memory, and the answer says why in words.
        $plain = $this->client();
        $plain->progressTicks = [[0, SettingsRegistry::HTTP_RESPONSE_MAX_BYTES], [0, SettingsRegistry::HTTP_RESPONSE_MAX_BYTES + 1]];
        $endless = $plain->get(self::URL, [], ['log_failure' => false]);

        self::assertTrue($plain->abortedByProgress, 'a body past the default limit was not stopped');
        self::assertFalse($endless['ok']);
        self::assertSame('The answer was larger than 32 MB, the most Tabularr reads from this address, so it was not read.', $endless['error']);

        $within = $this->client();
        $within->progressTicks = [[0, SettingsRegistry::HTTP_RESPONSE_MAX_BYTES]];
        $within->body = '{}';
        self::assertTrue($within->get(self::URL)['ok'], 'exactly the default limit is read');
    }

    /**
     * The answer carries cURL's error number beside its text.
     *
     * The text is written for a person and its wording belongs to the libcurl build, so a
     * caller that has to tell a refused connection from a body this app itself abandoned
     * cannot read it. {@see \App\Web\Controllers\IconProxyController} decides whether
     * a catalog is reachable on exactly that distinction.
     */
    public function testTheAnswerCarriesTheErrorNumberAndItIsZeroOnSuccess(): void
    {
        $failed = $this->client();
        $failed->body = false;
        $failed->error = 'Could not resolve host: api.example.test';
        $failed->errno = CURLE_COULDNT_RESOLVE_HOST;

        $response = $failed->get(self::URL);

        self::assertSame(CURLE_COULDNT_RESOLVE_HOST, $response['errno']);
        self::assertSame('Could not resolve host: api.example.test', $response['error']);

        $fine = $this->client();
        $fine->body = '{}';

        self::assertSame(CURLE_OK, $fine->get(self::URL)['errno']);
    }

    /**
     * A caller's progress callback is driven with (received, expected) and is not
     * called for a zero-byte tick. CURL fires the callback before anything arrives, and
     * a download meter that opens by reporting 0 of 0 flickers on every request.
     */
    public function testACallersProgressCallbackReceivesEveryNonEmptyTick(): void
    {
        $client = $this->client();
        $client->progressTicks = [[0, 0], [4096, 1024], [4096, 4096]];
        $seen = [];
        $sink = $this->sink();

        $client->getToStream(self::URL, $sink, [], [
            'progress' => static function (int $received, int $expected) use (&$seen): void {
                $seen[] = [$received, $expected];
            },
        ]);

        self::assertSame([[1024, 4096], [4096, 4096]], $seen);
        self::assertFalse($client->abortedByProgress, 'a progress callback alone never aborts');
        fclose($sink);
    }

    /**
     * Both together: the cap wins. A caller watching a download that is about to be
     * refused must not be told about the bytes past the ceiling, because those bytes are
     * exactly what is not going to be kept.
     */
    public function testTheCapIsCheckedBeforeTheCallerIsToldAboutTheBytes(): void
    {
        $client = $this->client();
        $client->progressTicks = [[0, 50], [0, 500]];
        $seen = [];
        $sink = $this->sink();

        $client->getToStream(self::URL, $sink, [], [
            'max_bytes' => 100,
            'progress'  => static function (int $received, int $expected) use (&$seen): void {
                $seen[] = $received;
            },
        ]);

        self::assertSame([50], $seen);
        self::assertTrue($client->abortedByProgress);
        fclose($sink);
    }
}
