<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use App\Core\Http\EnvironmentProxy;
use App\Core\Http\HttpAnswerListener;
use App\Core\Http\HttpClient;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use Tests\Support\Outbound\OutboundRequestsOff;

/**
 * An {@see HttpClient} whose libcurl seam is a script instead of a network.
 *
 * It overrides the five protected methods {@see HttpClient} uses to touch a single handle,
 * `setOption`, `execute`, `statusOf` with `contentTypeOf`, `handleError` and `errorNumberOf`,
 * and plays cURL's own part in the exchange:
 *
 *  - options are recorded, which is the only way they can ever be read back, because a cURL
 *    handle is write-only and there is no `curl_getopt`;
 *  - `execute()` replays the callbacks cURL would have driven. It feeds {@see $connectedTo}
 *    to `CURLOPT_PREREQFUNCTION`, {@see $responseHeaderLines} to whatever
 *    `CURLOPT_HEADERFUNCTION` was installed and
 *    {@see $progressTicks} to `CURLOPT_PROGRESSFUNCTION`, honoring a non-zero return from the
 *    latter by aborting the transfer as libcurl does;
 *  - status, content type, error text and error number are scripted, so a 4xx, a 500 and a
 *    refused connection are one line of setup rather than a server that has to be arranged.
 *
 * The handle is still a real one from `curl_init()`, which costs nothing, opens nothing and
 * keeps the types honest, so what is faked is the transfer rather than the class under test.
 * Every branch of `request()`, `get()`, `post()`, `put()`, `head()` and `getToStream()` runs its
 * real code.
 *
 * It is not a mock. The assertions here are about a sequence of option writes and a callback
 * protocol, and expressing those as mock expectations would be less readable than reading the
 * recording back.
 *
 * Its transfers never leave the process, so each of its own requests takes the outbound request
 * switch out while it runs, as {@see OutboundRequestsOff} describes, and the client's own checks
 * run as they do in production rather than stopping at the switch. Every other client keeps the
 * switch: a container builds some before a test puts this one in their place, and with the switch
 * out for the whole test those really asked the addresses its fixtures name. A request of several
 * at once is not scripted, because its loop drives real handles, so the switch refuses it here too.
 */
final class FakeCurlHttpClient extends HttpClient
{
    public function __construct(LoggerInterface $logger, TlsVerificationPolicy $tlsVerificationPolicy, OutboundDestinationPolicy $destinationPolicy, ?HttpAnswerListener $answers = null)
    {
        parent::__construct($logger, $tlsVerificationPolicy, $destinationPolicy, $answers);
    }

    #[\Override]
    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], #[\SensitiveParameter] array|string|null $jsonBody = null, array $options = []): array
    {
        return OutboundRequestsOff::liftedFor(fn(): array => parent::request($method, $url, $headers, $jsonBody, $options));
    }

    #[\Override]
    public function getToStream(string $url, $sink, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        return OutboundRequestsOff::liftedFor(fn(): array => parent::getToStream($url, $sink, $headers, $options));
    }

    /**
     * Every option set on a handle, last write winning, which is libcurl's own semantics and
     * matters here. {@see HttpClient::applyTransportSecurity()} overwrites
     * `CURLOPT_SSL_VERIFYPEER` when the caller asked for `secure_transport`.
     *
     * @var array<int, mixed>
     */
    public array $options = [];

    /**
     * Every option write in order, so a test can assert that one option was set twice, or
     * not at all, where the last-write view cannot tell.
     *
     * @var list<array{0: int, 1: mixed}>
     */
    public array $optionWrites = [];

    /** What `curl_exec()` answers: a body, or false for a transfer that never happened. */
    public string|bool $body = '';

    /** What `curl_error()` answers. Only read when {@see $body} is false. */
    public string $error = '';

    /**
     * What `curl_errno()` answers.
     *
     * A progress callback that aborts the transfer overwrites this with
     * `CURLE_ABORTED_BY_CALLBACK`, because that is what libcurl reports and a test that had
     * to set it by hand would be free to script a combination cURL never produces.
     */
    public int $errno = CURLE_OK;

    public int $status = 200;

    /** What the handle's total transfer time answers, in milliseconds. */
    public int $durationMs = 0;

    public string $contentType = 'application/json';

    /**
     * Raw header lines cURL would hand to `CURLOPT_HEADERFUNCTION`, in order and with their
     * terminators, because the callback is documented to be fed the line as it came off the
     * wire.
     *
     * @var list<string>
     */
    public array $responseHeaderLines = [];

    /**
     * `[$expectedDownload, $received]` pairs to drive `CURLOPT_PROGRESSFUNCTION` with.
     *
     * @var list<array{0: int, 1: int}>
     */
    public array $progressTicks = [];

    /**
     * Byte counts the header callback returned, for the rule that it must be the raw length.
     *
     * @var list<int>
     */
    public array $headerCallbackReturns = [];

    /**
     * The address and port each hop connects to, fed in order to `CURLOPT_PREREQFUNCTION`,
     * with the hop's URL as the handle reports it, the handle's own URL when absent.
     *
     * The default is one public address, so a test that is not about destinations passes the
     * check the way an ordinary request does.
     *
     * @var list<array{0: string, 1: int, 2?: string}>
     */
    public array $connectedTo = [['203.0.113.10', 443]];

    /**
     * The headers each executed handle carried, in order, an empty list for a handle that set
     * none.
     *
     * @var list<list<string>>
     */
    public array $headersSent = [];

    /** @var array<int, list<string>> the headers set on each handle, by its object id */
    private array $headersByHandle = [];

    private string $hopUrl = '';

    /**
     * The redirects the last transfer followed, as cURL counts them: the hops before the one it
     * stopped on, or every hop after the first when none was aborted.
     */
    private int $redirectCount = 0;

    /** The address each connection leaves from, as cURL reports it to the hook. */
    public string $localAddress = '192.0.2.50';

    /**
     * The proxy variables the client reads, none by default, so a test that is not about a
     * proxy does not depend on the environment of the machine running it.
     */
    public ?EnvironmentProxy $proxy = null;

    /** True once the pre-request hook aborted the transfer. */
    public bool $abortedByPrereq = false;

    /** True once a progress callback aborted the transfer by answering non-zero. */
    public bool $abortedByProgress = false;

    public int $executeCount = 0;

    /** The URL the last executed handle was created with, as cURL reports it. */
    public string $handleUrl = '';

    /** The last value written for an option, or null when it was never set. */
    public function option(int $option): mixed
    {
        return $this->options[$option] ?? null;
    }

    public function wasSet(int $option): bool
    {
        return array_key_exists($option, $this->options);
    }

    /** How many times an option was written. */
    public function writeCount(int $option): int
    {
        return count(array_filter($this->optionWrites, static fn(array $w): bool => $w[0] === $option));
    }

    protected function setOption(\CurlHandle $handle, int $option, mixed $value): void
    {
        if ($option === CURLOPT_HTTPHEADER && is_array($value)) {
            $this->headersByHandle[spl_object_id($handle)] = array_values(array_map(Cast::toString(...), $value));
        }
        $this->options[$option] = $value;
        $this->optionWrites[] = [$option, $value];
    }

    protected function execute(\CurlHandle $handle): string|bool
    {
        $this->executeCount++;
        $this->handleUrl = (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        $this->headersSent[] = $this->headersByHandle[spl_object_id($handle)] ?? [];

        $this->redirectCount = max(0, count($this->connectedTo) - 1);
        $prereq = $this->options[CURLOPT_PREREQFUNCTION] ?? null;
        if (is_callable($prereq)) {
            foreach ($this->connectedTo as $index => $hop) {
                [$address, $port] = $hop;
                $this->hopUrl = $hop[2] ?? $this->handleUrl;
                if ($prereq($handle, $address, $this->localAddress, $port, 40000) !== CURL_PREREQFUNC_OK) {
                    // libcurl stops before the request is sent and reports the abort as this.
                    $this->abortedByPrereq = true;
                    $this->redirectCount = $index;
                    $this->error = 'operation aborted by pre-request callback';
                    $this->errno = CURLE_ABORTED_BY_CALLBACK;

                    return false;
                }
            }
        }

        $header = $this->options[CURLOPT_HEADERFUNCTION] ?? null;
        if (is_callable($header)) {
            foreach ($this->responseHeaderLines as $line) {
                $returned = $header($handle, $line);
                // Recorded as-is rather than cast. cURL requires an int back, and a callback
                // that answered anything else is the defect a test wants to see.
                $this->headerCallbackReturns[] = is_int($returned) ? $returned : -1;
            }
        }

        $progress = $this->options[CURLOPT_PROGRESSFUNCTION] ?? null;
        if (is_callable($progress)) {
            foreach ($this->progressTicks as [$expected, $received]) {
                if ($progress($handle, $expected, $received, 0, 0) !== 0) {
                    // libcurl aborts the transfer on any non-zero return, and curl_exec()
                    // then answers false with CURLE_ABORTED_BY_CALLBACK.
                    $this->abortedByProgress = true;
                    $this->error = 'Callback aborted';
                    $this->errno = CURLE_ABORTED_BY_CALLBACK;

                    return false;
                }
            }
        }

        return $this->body;
    }

    protected function statusOf(\CurlHandle $handle): int
    {
        return $this->status;
    }

    protected function contentTypeOf(\CurlHandle $handle): string
    {
        return $this->contentType;
    }

    protected function durationMsOf(\CurlHandle $handle): int
    {
        return $this->durationMs;
    }

    protected function effectiveUrlOf(\CurlHandle $handle): string
    {
        return $this->hopUrl !== '' ? $this->hopUrl : (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
    }

    protected function environmentProxy(): EnvironmentProxy
    {
        return $this->proxy ?? new EnvironmentProxy([], static fn(string $_host): array => []);
    }

    protected function redirectCountOf(\CurlHandle $handle): int
    {
        return $this->redirectCount;
    }

    protected function handleError(\CurlHandle $handle): string
    {
        return $this->error;
    }

    protected function errorNumberOf(\CurlHandle $handle): int
    {
        return $this->errno;
    }
}
