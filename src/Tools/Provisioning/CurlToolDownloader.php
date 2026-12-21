<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Config\SettingsRegistry;
use App\Core\Http\CurlErrno;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Http\SystemCertificateStore;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\NameMark;
use CurlHandle;

/**
 * Downloads a pinned artifact with cURL, streaming to disk.
 *
 * The body goes to a file handle as it arrives and is never fully resident. The FFmpeg
 * archive is 34 MB and the app's default memory limit is not sized for holding a download
 * and its copy in memory at once.
 *
 * Plain HTTP is refused. The URL is checked, and cURL is restricted to HTTPS for both the
 * request and any redirect it follows, because a downgrade to `http` during a redirect is
 * the attack the pinning exists to stop.
 *
 * The transfer is capped a little above the expected size, so a redirect to something
 * enormous is abandoned before it fills the data root. The precise size is verified by the
 * caller; this is a guard rail.
 *
 * A download that stops leaves what arrived, whatever stopped it, because each piece of the body
 * is written to the disk as it comes. The next one asks for the rest with a range, and
 * {@see DownloadedPart} decides whether the answer goes on with the file. Nothing trusts the bytes
 * of the earlier try: the caller checks the size and the SHA-256 of the whole file.
 */
final class CurlToolDownloader implements ToolDownloader
{
    /**
     * How far past the expected size to allow before abandoning the transfer.
     *
     * Not zero, because the expectation can drift by a few bytes if a mirror re-compresses
     * a response. Not generous, because it bounds the damage from a redirect to an
     * unrelated file. The exact-size check is the hash's job.
     */
    private const int SIZE_TOLERANCE_BYTES = 1_048_576;

    private const int CONNECT_TIMEOUT_SECONDS = 30;

    /** What a person does when the certificate of a download server could not be checked. */
    public const string CERTIFICATE_ADVICE = 'Update the list of certificate authorities on this computer, then press ' . NameMark::OPEN . 'Install' . NameMark::CLOSE . ' again.';


    public function __construct(private readonly LoggerInterface $logger) {}

    public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
    {
        if (!str_starts_with(strtolower($download->url), 'https://')) {
            // Redacted like every other logged URL. These are public download links with no
            // credentials in them, but the rule is blanket, because the exception that one
            // URL is safe is how a query string with a token ends up in a log.
            return Result::invalidArgumentFailure(sprintf(
                'Refusing to download %s over a non-HTTPS URL: %s',
                LogText::name($download->package->label()),
                UrlRedactor::redact($download->url),
            ), LogLevel::Error);
        }

        if (ProcessSwitch::OutboundRequests->isOff()) {
            return Result::commandFailure(ProcessSwitch::OutboundRequests->refusal(), LogLevel::Notice);
        }

        $file = @fopen($destinationPath, 'c+b');
        if ($file === false) {
            return Result::fileSystemFailure("Could not open " . LogText::path($destinationPath) . " for writing.");
        }
        try {
            $offset = (int) (fstat($file)['size'] ?? 0);
            $result = $this->transfer($download, $file, $offset, $onProgress);
            if ($result === null) {
                // The server does not go on with this file, so it gives the whole one.
                $result = $this->transfer($download, $file, 0, $onProgress)
                    ?? Result::commandFailure(self::failureMessage($download->package, CURLE_OK, 0), LogLevel::Notice);
            }

            return $result;
        } finally {
            $left = (int) (fstat($file)['size'] ?? 0);
            fclose($file);
            if ($left === 0) {
                @unlink($destinationPath);
            }
        }
    }

    /**
     * Makes one request for the bytes of the file from `$offset` on and writes the answer to it.
     *
     * @param resource $file
     * @param null|callable(int, int): void $onProgress
     * @return Result<bool|null>|null Success with true when the answer went on at `$offset`, or null
     *         when the server does not go on with this file and the caller asks for the whole one.
     */
    private function transfer(ToolDownload $download, mixed $file, int $offset, ?callable $onProgress): ?Result
    {
        $curl = curl_init();
        if (!$curl instanceof CurlHandle) {
            return Result::runtimeFailure('Could not initialize cURL for the tool download.');
        }

        $limit = $download->bytes + self::SIZE_TOLERANCE_BYTES;
        $refusal = null;
        $part = new DownloadedPart($file, $offset, $download->bytes);

        curl_setopt_array($curl, [
            CURLOPT_URL            => $download->url,
            CURLOPT_HEADERFUNCTION => static fn(CurlHandle $_curl, string $line): int => $part->header($line),
            CURLOPT_WRITEFUNCTION  => static fn(CurlHandle $answering, string $chunk): int => $part->write((int) curl_getinfo($answering, CURLINFO_RESPONSE_CODE), $chunk),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            // Both the initial request and every redirect stay on HTTPS.
            CURLOPT_PROTOCOLS_STR         => 'https',
            CURLOPT_REDIR_PROTOCOLS_STR   => 'https',
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            // The authorities Windows trusts, beside the bundle the ini names.
            CURLOPT_SSL_OPTIONS    => SystemCertificateStore::sslOptions(),
            // There is no time limit as a whole, because a download over a slow connection is
            // long and still moves, and one that stands still is given up.
            CURLOPT_LOW_SPEED_LIMIT => SettingsRegistry::DOWNLOAD_STALL_BYTES_PER_SECOND,
            CURLOPT_LOW_SPEED_TIME  => SettingsRegistry::DOWNLOAD_STALL_SECONDS,
            CURLOPT_FAILONERROR    => true,
            CURLOPT_USERAGENT      => 'tabularr-tool-installer',
            CURLOPT_PREREQFUNCTION => OutboundDestinationPolicy::alwaysRefusedHook($refusal),
            CURLOPT_NOPROGRESS     => false,
            CURLOPT_PROGRESSFUNCTION => static function (
                CurlHandle $_curl,
                int $expectedDownload,
                int $received,
                int $_expectedUpload,
                int $_uploaded,
            ) use ($limit, $onProgress, $download, $part): int {
                if ($received === 0) {
                    return 0;
                }
                $arrived = $part->offset() + $received;
                if ($arrived > $limit) {
                    // Non-zero aborts the transfer; cURL reports it as CURLE_ABORTED_BY_CALLBACK.
                    return 1;
                }

                if ($onProgress !== null) {
                    // Prefer the pinned size over the server's claim, because the pinned
                    // number is the one the install insists on.
                    $onProgress($arrived, $download->bytes > 0 ? $download->bytes : $expectedDownload);
                }

                return 0;
            },
        ]);
        if ($offset > 0) {
            // A range rather than cURL's own resume, which fails on a server that answers with the
            // whole file instead of writing it.
            curl_setopt($curl, CURLOPT_RANGE, $offset . '-');
        }

        $ok = curl_exec($curl);
        $errorNumber = curl_errno($curl);
        $errorMessage = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        // No curl_close(): a cURL handle has been an object since PHP 8.0, freed when the
        // last reference goes, and the function is deprecated in 8.5. This app's CLI
        // bootstrap promotes deprecations, so the call kills the task worker mid-download
        // while the identical code passes from the boot-free `bin/install-tool.php`, which
        // installs no handler.

        $arrived = (int) (fstat($file)['size'] ?? 0);
        if ($ok !== false && ($arrived >= $download->bytes || curl_getinfo($curl, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T) >= 0)) {
            return Result::successWithBool($part->offset() > 0, "Downloaded " . LogText::name($download->package->label()) . " " . $download->version);
        }

        if ($refusal !== null) {
            return Result::commandFailure(LogText::name($download->package->label()) . " cannot be installed because the download server redirects to an address Tabularr refuses. " . $refusal, LogLevel::Notice);
        }
        if ($offset > 0 && ($part->isOfAnotherFile() || $errorNumber === CURLE_ABORTED_BY_CALLBACK || self::refusesTheRange($status))) {
            return null;
        }

        if ($errorNumber === CURLE_ABORTED_BY_CALLBACK) {
            ftruncate($file, 0);

            return Result::fileSizeFailure(
                "The download for " . LogText::name($download->package->label()) . " exceeded its expected size "
                . "({$download->bytes} bytes) and was abandoned.",
            );
        }

        $detail = match (true) {
            $errorMessage !== '' => $errorMessage,
            // An answer that names no length and ends early is a connection that was cut.
            $ok !== false => "the answer ended after {$arrived} of {$download->bytes} bytes",
            default => "HTTP {$status}",
        };

        // Notice keeps transport detail in the log below the Events page's warning floor.
        $this->logger->notice(sprintf(
            'Downloading %s from %s failed: %s (cURL %d, HTTP %d). %s',
            LogText::name($download->package->label()),
            UrlRedactor::redact($download->url),
            $detail,
            $errorNumber,
            $status,
            $arrived > 0 ? "The next install goes on from byte {$arrived} of {$download->bytes}." : 'Nothing arrived.',
        ), LogCategory::forClass(self::class));

        $message = self::failureMessage($download->package, $errorNumber, $status);
        if (CurlErrno::meansUnreached($errorNumber) && !self::stoodStill($errorNumber, $status)) {
            return Result::commandFailure($message, LogLevel::Notice)->withFailureReason(FailureCause::Internet);
        }
        if (CurlErrno::meansCertificateRefused($errorNumber)) {
            return Result::commandFailure($message, LogLevel::Notice)->withFailureReason(DownloadFailure::CertificateNotChecked);
        }

        return Result::commandFailure($message, LogLevel::Notice);
    }

    /**
     * Whether the download stood still for {@see SettingsRegistry::DOWNLOAD_STALL_SECONDS} after the
     * server answered, which cURL reports as a time out, as it does a server that never answered.
     */
    private static function stoodStill(int $errorNumber, int $status): bool
    {
        return $errorNumber === CURLE_OPERATION_TIMEDOUT && $status > 0;
    }

    /**
     * Whether an error answers the range rather than the file: 416 for a range past the end of what
     * the server has, 501 from one that knows no ranges, and the other client errors, which some
     * servers and proxies give to a range they do not like. 429 is about the number of requests, so
     * a second one at once would not help.
     */
    private static function refusesTheRange(int $status): bool
    {
        return ($status >= 400 && $status < 500 && $status !== 429) || $status === 501;
    }

    /**
     * States the consequence of a failed transfer without its transport detail. A certificate that
     * did not pass its check says what to update, because pressing Install again fails the same way.
     */
    private static function failureMessage(ToolPackage $package, int $errorNumber, int $status): string
    {
        if (CurlErrno::meansCertificateRefused($errorNumber)) {
            return $package->label() . ' cannot be installed because the certificate of the download server could not be checked. '
                . self::CERTIFICATE_ADVICE;
        }
        $reason = match (true) {
            self::stoodStill($errorNumber, $status) => 'its download stood still for a minute',
            CurlErrno::meansUnreached($errorNumber) => 'the download server cannot be reached',
            $errorNumber === CURLE_HTTP_RETURNED_ERROR || $status >= 400 => 'the download server returns an error',
            default => 'the download fails',
        };

        return $package->label() . ' cannot be installed because ' . $reason . '.';
    }
}
