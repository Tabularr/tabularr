<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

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
 * The body is written to a `.part` file and renamed on success, so a dropped connection
 * cannot leave a truncated archive under the real name, where the caller's hash check
 * would report a mismatch that says nothing about the cause.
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

    /**
     * The stall threshold. There is no total timeout.
     *
     * A 34 MB download on a slow connection is legitimately slow, and a wall-clock limit
     * would fail the users who most need the feature to work. A transfer that has stopped
     * moving is what this detects.
     */
    private const int LOW_SPEED_BYTES_PER_SECOND = 1024;

    private const int LOW_SPEED_STALL_SECONDS = 60;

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

        $partialPath = $destinationPath . '.part';
        $handle = @fopen($partialPath, 'wb');
        if ($handle === false) {
            return Result::fileSystemFailure("Could not open " . LogText::path($partialPath) . " for writing.");
        }

        $curl = curl_init();
        if (!$curl instanceof CurlHandle) {
            fclose($handle);
            @unlink($partialPath);

            return Result::runtimeFailure('Could not initialize cURL for the tool download.');
        }

        $limit = $download->bytes + self::SIZE_TOLERANCE_BYTES;
        $refusal = null;

        curl_setopt_array($curl, [
            CURLOPT_URL            => $download->url,
            CURLOPT_FILE           => $handle,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            // Both the initial request and every redirect stay on HTTPS.
            CURLOPT_PROTOCOLS_STR         => 'https',
            CURLOPT_REDIR_PROTOCOLS_STR   => 'https',
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            // The authorities Windows trusts, beside the bundle the ini names.
            CURLOPT_SSL_OPTIONS    => SystemCertificateStore::sslOptions(),
            CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_BYTES_PER_SECOND,
            CURLOPT_LOW_SPEED_TIME  => self::LOW_SPEED_STALL_SECONDS,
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
            ) use ($limit, $onProgress, $download): int {
                if ($received > $limit) {
                    // Non-zero aborts the transfer; cURL reports it as CURLE_ABORTED_BY_CALLBACK.
                    return 1;
                }

                if ($onProgress !== null && $received > 0) {
                    // Prefer the pinned size over the server's claim, because the pinned
                    // number is the one the install insists on.
                    $onProgress($received, $download->bytes > 0 ? $download->bytes : $expectedDownload);
                }

                return 0;
            },
        ]);

        $ok = curl_exec($curl);
        $errorNumber = curl_errno($curl);
        $errorMessage = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        // No curl_close(): a cURL handle has been an object since PHP 8.0, freed when the
        // last reference goes, and the function is deprecated in 8.5. This app's CLI
        // bootstrap promotes deprecations, so the call kills the task worker mid-download
        // while the identical code passes from the boot-free `bin/install-tool.php`, which
        // installs no handler.
        fclose($handle);

        if ($ok === false) {
            @unlink($partialPath);

            if ($refusal !== null) {
                return Result::commandFailure(LogText::name($download->package->label()) . " cannot be installed because the download server redirects to an address Tabularr refuses. " . $refusal, LogLevel::Notice);
            }

            if ($errorNumber === CURLE_ABORTED_BY_CALLBACK) {
                return Result::fileSizeFailure(
                    "The download for " . LogText::name($download->package->label()) . " exceeded its expected size "
                    . "({$download->bytes} bytes) and was abandoned.",
                );
            }

            $detail = $errorMessage !== '' ? $errorMessage : "HTTP {$status}";

            // Notice keeps transport detail in the log below the Events page's warning floor.
            $this->logger->notice(sprintf(
                'Downloading %s from %s failed: %s (cURL %d, HTTP %d)',
                LogText::name($download->package->label()),
                UrlRedactor::redact($download->url),
                $detail,
                $errorNumber,
                $status,
            ), LogCategory::forClass(self::class));

            $message = self::failureMessage($download->package, $errorNumber, $status);
            if (CurlErrno::meansUnreached($errorNumber)) {
                return Result::commandFailure($message, LogLevel::Notice)->withFailureReason(FailureCause::Internet);
            }
            if (CurlErrno::meansCertificateRefused($errorNumber)) {
                return Result::commandFailure($message, LogLevel::Notice)->withFailureReason(DownloadFailure::CertificateNotChecked);
            }

            return Result::commandFailure($message, LogLevel::Notice);
        }

        if (!@rename($partialPath, $destinationPath)) {
            @unlink($partialPath);

            return Result::fileSystemFailure("Could not move the completed download into " . LogText::path($destinationPath) . ".");
        }

        return Result::success("Downloaded " . LogText::name($download->package->label()) . " " . $download->version);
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
            CurlErrno::meansUnreached($errorNumber) => 'the download server cannot be reached',
            $errorNumber === CURLE_HTTP_RETURNED_ERROR || $status >= 400 => 'the download server returns an error',
            default => 'the download fails',
        };

        return $package->label() . ' cannot be installed because ' . $reason . '.';
    }
}
