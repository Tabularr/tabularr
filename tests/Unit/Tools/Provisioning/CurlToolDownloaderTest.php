<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\NameMark;
use App\Tools\Provisioning\CurlToolDownloader;
use App\Tools\Provisioning\ToolDownload;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Tests download failure messages and the retained transport detail. */
final class CurlToolDownloaderTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{int, int, string}> */
    public static function failureKinds(): iterable
    {
        yield 'host resolution' => [CURLE_COULDNT_RESOLVE_HOST, 0, 'the download server cannot be reached'];
        yield 'proxy resolution' => [CURLE_COULDNT_RESOLVE_PROXY, 0, 'the download server cannot be reached'];
        yield 'connection' => [CURLE_COULDNT_CONNECT, 0, 'the download server cannot be reached'];
        yield 'timeout' => [CURLE_OPERATION_TIMEDOUT, 0, 'the download server cannot be reached'];
        yield 'stall after headers' => [CURLE_OPERATION_TIMEDOUT, 200, 'the download server cannot be reached'];
        yield 'HTTP rejection' => [CURLE_HTTP_RETURNED_ERROR, 403, 'the download server returns an error'];
        yield 'HTTP outage' => [CURLE_HTTP_RETURNED_ERROR, 503, 'the download server returns an error'];
        yield 'HTTP without curl text' => [CURLE_OK, 404, 'the download server returns an error'];
        yield 'write' => [CURLE_WRITE_ERROR, 200, 'the download fails'];
    }

    #[DataProvider('failureKinds')]
    public function testTheSentenceNamesTheToolAndConsequence(int $errorNumber, int $status, string $reason): void
    {
        $method = new ReflectionMethod(CurlToolDownloader::class, 'failureMessage');

        self::assertSame(
            'MKVToolNix cannot be installed because ' . $reason . '.',
            $method->invoke(null, ToolPackage::MkvToolNix, $errorNumber, $status),
        );
    }

    /**
     * A certificate that did not pass its check says what to update, because pressing Install
     * again fails the same way until the list of certificate authorities is updated.
     *
     * @return iterable<string, array{int}>
     */
    public static function certificateFailures(): iterable
    {
        yield 'no issuer in the list' => [CURLE_SSL_CACERT];
        yield 'a list that cannot be read' => [CURLE_SSL_CACERT_BADFILE];
    }

    #[DataProvider('certificateFailures')]
    public function testACertificateThatCouldNotBeCheckedSaysWhatToUpdate(int $errorNumber): void
    {
        $method = new ReflectionMethod(CurlToolDownloader::class, 'failureMessage');

        self::assertSame(
            'MKVToolNix cannot be installed because the certificate of the download server could not be checked. '
            . NameMark::fromStars('Update the list of certificate authorities on this computer, then press *Install* again.'),
            $method->invoke(null, ToolPackage::MkvToolNix, $errorNumber, 0),
        );
    }

    /** A preview downloads no tool, and a refusal leaves no partial file. */
    public function testAServerThatSendsNoRequestsDownloadsNothing(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $destination = $this->createTemporaryDirectory('curl-tool') . '/tool.zip';

        putenv('APP_DISABLE_OUTBOUND_REQUESTS=1');
        try {
            $result = (new CurlToolDownloader(new SpyLogger()))->download(new ToolDownload(
                package: ToolPackage::Ffmpeg,
                version: '1.0',
                url: 'https://' . $address . '/tool.zip',
                sha256: hash('sha256', 'payload'),
                bytes: 7,
                stripPrefix: '',
                executables: ['ffmpeg' => 'ffmpeg.exe'],
            ), $destination);
        } finally {
            putenv('APP_DISABLE_OUTBOUND_REQUESTS');
        }

        self::assertTrue($result->isFailure());
        self::assertSame('This server sends no requests, because APP_DISABLE_OUTBOUND_REQUESTS is set.', $result->getMessage());
        self::assertFileDoesNotExist($destination . '.part');
        self::assertFalse(@stream_socket_accept($listener, 0.3));
        fclose($listener);
    }

    public function testAConnectionFailureKeepsRawDetailInOneNotice(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', flags: STREAM_SERVER_BIND);
        self::assertIsResource($socket);
        try {
            $address = stream_socket_get_name($socket, false);
            self::assertIsString($address);
            $url = 'https://' . $address . '/tool.zip?token=download-secret';
            $destination = $this->createTemporaryDirectory('curl-tool') . '/tool.zip';
            $logger = new SpyLogger();

            $result = (new CurlToolDownloader($logger))->download(new ToolDownload(
                package: ToolPackage::Ffmpeg,
                version: '1.0',
                url: $url,
                sha256: hash('sha256', 'payload'),
                bytes: 7,
                stripPrefix: '',
                executables: ['ffmpeg' => 'ffmpeg.exe'],
            ), $destination);

            self::assertTrue($result->isFailure());
            self::assertSame(ResultSubtype::CommandFailure, $result->getSubtype());
            self::assertSame(LogLevel::Notice, $result->getLogLevel());
            self::assertSame(FailureCause::Internet, $result->getFailureReason());
            self::assertSame(
                'FFmpeg cannot be installed because the download server cannot be reached.',
                $result->getMessage(),
            );
            foreach (['Failed to connect', 'port', 'ms', '127.0.0.1', 'https://', 'download-secret'] as $raw) {
                self::assertStringNotContainsString($raw, $result->getMessage());
            }
            self::assertFileDoesNotExist($destination);
            self::assertFileDoesNotExist($destination . '.part');
            self::assertCount(1, $logger->entries);
            $detail = $logger->entries[0];
            self::assertSame(LogLevel::Notice, $detail['level']);
            self::assertIsString($detail['message']);
            // The address carries the port, which libcurl spells "host port N" or "host:N" by version.
            foreach (['Failed to connect', 'ms', $address, 'https://', 'token=[redacted]', 'cURL 7', 'HTTP 0'] as $raw) {
                self::assertStringContainsString($raw, $detail['message']);
            }
            self::assertStringNotContainsString('download-secret', $detail['message']);
        } finally {
            fclose($socket);
        }
    }
}
