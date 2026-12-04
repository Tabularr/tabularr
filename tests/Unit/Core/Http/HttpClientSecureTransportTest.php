<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\RecordingTlsPolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;

/**
 * The `secure_transport` option, asserted where it can be: at the seam.
 *
 * What this can and cannot prove
 *
 * cURL handles are opaque. There is no `curl_getopt`, so no test in this process can read
 * back what `CURLOPT_SSL_VERIFYPEER` ended up as. What *is* observable is the decision
 * upstream of it: whether {@see TlsVerificationPolicy} was asked at all. That is the whole
 * mechanism of the bug this option exists to prevent, so it is the right thing to pin.
 *
 * The rule: an ordinary request consults the operator's certificate-validation setting;
 * a `secure_transport` request does not, because that setting exists so a self-signed Plex
 * or Servarr box on the LAN can be reached, and it must never reach the response carrying
 * the SHA-256 that authorises an elevated installer. A future refactor that "simplifies"
 * this back into one code path is exactly the change that would sail through review, and
 * this test is what stops it.
 *
 * Requests go to a port nothing is listening on: the transfer failing is irrelevant, since
 * the policy is consulted while the handle is being *built*.
 */
final class HttpClientSecureTransportTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;

    /** A closed port on loopback. The connection is not the subject here. */
    private const string DEAD_URL = 'https://127.0.0.1:9/nothing';

    /** Short, because every call here is expected to fail to connect. */
    private const int CONNECT_TIMEOUT = 1;

    private function policy(): RecordingTlsPolicy
    {
        return new RecordingTlsPolicy();
    }

    private function client(TlsVerificationPolicy $policy): HttpClient
    {
        return new HttpClient(new SpyLogger(), $policy, self::destinationPolicy());
    }

    public function testAnOrdinaryRequestStillHonorsTheOperatorsCertificatePolicy(): void
    {
        $policy = $this->policy();
        $this->client($policy)->get(self::DEAD_URL, [], ['connect_timeout' => self::CONNECT_TIMEOUT]);

        self::assertTrue(
            $policy->consulted,
            'Ordinary calls must keep honoring Settings → Security; a self-signed LAN host is a '
            . 'legitimate configuration this app supports.',
        );
    }

    public function testASecureTransportRequestNeverAsksThePolicy(): void
    {
        $policy = $this->policy();
        $this->client($policy)->get(self::DEAD_URL, [], [
            'secure_transport' => true,
            'connect_timeout'  => self::CONNECT_TIMEOUT,
        ]);

        self::assertFalse(
            $policy->consulted,
            'secure_transport must verify regardless of the operator setting — the update feed '
            . 'carries the hash that authorises an elevated installer.',
        );
    }

    public function testAQuietProbeReturnsTheFailureWithoutWritingAnError(): void
    {
        $logger = new SpyLogger();
        $client = new HttpClient($logger, $this->policy(), self::destinationPolicy());

        $response = $client->get(self::DEAD_URL, [], [
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'log_failure' => false,
        ]);

        self::assertFalse($response['ok']);
        self::assertNotNull($response['error']);
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
    }

    /**
     * The streamed path is a second copy of the handle setup, and the artifact download is
     * the call that uses it. `buildHandle()`'s own docblock names this failure.
     * "the parallel one skips TLS verification". So both paths are asserted, not one.
     */
    public function testTheStreamedPathAppliesTheSameRule(): void
    {
        $sink = fopen('php://temp', 'w+b');
        self::assertIsResource($sink);

        $strict = $this->policy();
        $this->client($strict)->getToStream(self::DEAD_URL, $sink, [], [
            'secure_transport' => true,
            'connect_timeout'  => self::CONNECT_TIMEOUT,
        ]);
        self::assertFalse($strict->consulted, 'getToStream must honor secure_transport too.');

        $ordinary = $this->policy();
        $this->client($ordinary)->getToStream(self::DEAD_URL, $sink, [], [
            'connect_timeout' => self::CONNECT_TIMEOUT,
        ]);
        self::assertTrue(
            $ordinary->consulted,
            'Without the flag, a streamed download follows the operator policy.',
        );

        fclose($sink);
    }
}
