<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\Http\CurlErrno;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\ResultHandler;

/**
 * Fetches `updates.json`, checks who signed it, and hands back a parsed manifest.
 *
 * {@see UpdateFeedVerifier} decides whether the document is the publisher's. A document it
 * refuses is never parsed, and the refusal is recorded so the card and the health list show it.
 *
 * It goes through {@see HttpClient}, the app's one sanctioned transport, rather than a
 * hand-rolled cURL block. This, with {@see UpdateInstaller}, is the one caller that asks for
 * `secure_transport` rather than the app's ordinary policy. It verifies the certificate
 * even when an operator has relaxed validation for their LAN, and refuses to follow a
 * redirect off HTTPS. See {@see HttpClient::applyTransportSecurity()} for the argument.
 *
 * The feed is a few hundred bytes and is fetched at most once a day, so nothing here is
 * cached or made clever. It is read into a stream rather than a string so the size cap can
 * stop a bad URL mid-transfer rather than after it.
 */
final class UpdateFeed
{
    /**
     * A refusal to read something enormous under the name of a manifest.
     *
     * The document is a handful of releases. A megabyte of it is a misconfigured URL
     * pointing at something else, and decoding that as JSON is work with no good outcome.
     *
     * It is enforced during the transfer rather than after it. Checking `strlen($body)` on
     * a fully buffered response is a size limit that speaks up only once every byte it
     * objects to is already in the worker's heap, and this class treats the document as
     * hostile input.
     */
    private const int MAX_DOCUMENT_BYTES = 1_048_576;

    /** How often a feed is judged again when another check recorded one meanwhile. */
    private const int RECORD_ATTEMPTS = 3;

    public function __construct(
        private readonly HttpClient            $httpClient,
        private readonly UpdateManifestParser  $parser,
        private readonly UpdateFeedVerifier    $verifier,
        private readonly UpdateStateRepository $state,
        private readonly UpdateSettings        $settings,
        private readonly LoggerInterface       $logger,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /**
     * Reads the feed once.
     *
     * No failure is louder than a notice, for the reason {@see UpdateManifestParser} gives.
     *
     * @return Result<UpdateManifest|null>
     */
    public function fetch(): Result
    {
        $url = $this->settings->feedUrl();
        if ($url === '') {
            // This is not a failure. A source tree has no feed, and config.json can say `off`.
            return Result::noOp(
                'No update feed is configured.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (!str_starts_with(strtolower($url), 'https://')) {
            // Refused at the transport as well as by the signature, because on plain HTTP
            // anything on the path can hold back the newest feed.
            return Result::invalidArgumentFailure(sprintf(
                'The update feed must be an https:// URL (configured: %s).',
                UrlRedactor::redact($url),
            ), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->debug('fetching ' . UrlRedactor::redact($url), LogCategory::forClass(self::class));

        $sink = fopen('php://temp', 'w+b');
        if ($sink === false) {
            return Result::fileSystemFailure(
                'Could not open a buffer to read the update feed into.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $response = $this->httpClient->getToStream($url, $sink, ['Accept: application/json'], [
            'follow_location' => true,
            // `secure_transport` verifies the certificate regardless of the Settings, Security
            // relaxation, which exists for a LAN Servarr box, and it pins the whole redirect
            // chain to HTTPS. The check above saw the first hop alone.
            'secure_transport' => true,
            'max_bytes'        => self::MAX_DOCUMENT_BYTES,
        ]);

        $received = ftell($sink);
        rewind($sink);
        $body = stream_get_contents($sink);
        fclose($sink);

        if (!$response['ok']) {
            // A transfer cut short by the size cap is reported as what it is. cURL calls it
            // an abort by callback, which is true and tells an operator nothing. A server that
            // states the size is cut off before most of it arrives, so the bytes received do
            // not say it. The other abort, a refused destination, leaves no status.
            $cutShort = $response['status'] !== 0 && $response['errno'] === CURLE_ABORTED_BY_CALLBACK;
            if ($cutShort || (is_int($received) && $received >= self::MAX_DOCUMENT_BYTES)) {
                return Result::fileSizeFailure(sprintf(
                    'The update feed at %s is larger than %d bytes, so it is not a manifest.',
                    UrlRedactor::redact($url),
                    self::MAX_DOCUMENT_BYTES,
                ), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }

            // A status of zero means no headers came back, so the host was never reached.
            // That is the network rather than a fault in this installation, and
            // {@see HttpClient} has already written the address and cURL's text to the
            // log. The sentence here is what the update card shows and what the failed
            // task carries, so it names the feature and no host, and `Notice` keeps it
            // below the Logger's warning floor, which would otherwise file the cURL text
            // on the Events page under Health.
            if ($response['status'] === 0) {
                // The host answered, so "could not be reached" would send the reader to their
                // connection. The two causes a person can act on are named instead.
                if (CurlErrno::meansCertificateRefused($response['errno'])) {
                    return Result::commandFailure(
                        'The certificate of the update feed did not pass its check, so the feed was not read and the newest release is unknown.'
                        . ' A wrong date on this computer causes this, and so does a program that inspects encrypted connections.',
                        LogLevel::Notice,
                    )->withCategory(LogCategory::forClass(self::class));
                }

                $failure = Result::commandFailure(
                    'The update feed could not be reached, so the newest release is unknown.',
                    LogLevel::Notice,
                )->withCategory(LogCategory::forClass(self::class));

                // Only a host that never answered is the internet's doing.
                if (CurlErrno::meansUnreached($response['errno'])) {
                    return $failure->withFailureReason(FailureCause::Internet);
                }

                return $failure;
            }

            $detail = $response['error'] ?? ('HTTP ' . $response['status']);

            return Result::commandFailure(sprintf(
                'Could not read the update feed at %s: %s',
                UrlRedactor::redact($url),
                $detail,
            ), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->read($body === false ? '' : $body);
    }

    /**
     * The manifest of a document the publisher signed.
     *
     * The record of accepted feeds is replaced only while it is the one the document was judged
     * by. A check that overlaps another judges again, so neither brings back an older feed.
     *
     * @return Result<UpdateManifest|null>
     */
    private function read(string $document): Result
    {
        for ($attempt = 0; $attempt < self::RECORD_ATTEMPTS; $attempt++) {
            $before = $this->state->acceptedFeeds()->log($this->resultHandler, __METHOD__);
            if ($before->isFailure()) {
                return $this->refuse('This installation could not read which update feeds it accepted before, so the feed was not used.', LogLevel::Warning);
            }

            /** @var AcceptedFeeds $accepted */
            $accepted = $before->getValue();
            $opened = $this->verifier->open($document, $accepted->times)->log($this->resultHandler, __METHOD__);
            if ($opened->isFailure()) {
                return $this->refuse($opened->getMessage(), $opened->getLogLevel());
            }

            /** @var SignedFeed $feed */
            $feed = $opened->getValue();
            $recorded = $this->state->recordAccepted($feed, $accepted)->log($this->resultHandler, __METHOD__);
            if ($recorded->isFailure()) {
                break;
            }
            if ($recorded->getValue() !== true) {
                continue;
            }

            return $this->accept($feed);
        }

        return $this->refuse('This installation could not record the update feed it read, so the feed was not used.', LogLevel::Warning);
    }

    /** @return Result<UpdateManifest|null> */
    private function accept(SignedFeed $feed): Result
    {
        $cleared = $this->state->recordRefusal('')->log($this->resultHandler, __METHOD__);
        if ($cleared->isFailure()) {
            return Result::databaseFailure('This installation could not record that the update feed passed its check.', LogLevel::Warning)->withFailureReason(MessageAudience::Reader)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->parser->parse($feed->payload)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Records why a feed was not used, so the card and the health list say it.
     *
     * @return Result<never>
     */
    private function refuse(string $reason, LogLevel $level): Result
    {
        $recorded = $this->state->recordRefusal($reason)->log($this->resultHandler, __METHOD__);

        return Result::unexpectedValueFailure($reason, $recorded->isFailure() ? LogLevel::Warning : $level)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
