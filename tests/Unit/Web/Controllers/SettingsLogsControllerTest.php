<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsStoreReader;
use App\Core\Logging\LogDirectoryLister;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogTailReader;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Controllers\SettingsLogsController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\LogViewerToolbar;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Logs controller hands the browser raw file contents, so its guards are the
 * security surface: nothing but a bare basename of a file the lister already offered
 * may ever reach `fopen`.
 *
 * The lister and the tail reader are the real classes over a real temp directory
 * (they are final, and mocking the disk away here would mock away exactly the guard
 * under test. The same reasoning as FileServeControllerTest); only the collaborators
 * with no bearing on the decision are doubles.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsLogsControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private Config&Stub $config;
    private ViewRenderer&MockObject $viewRenderer;
    private string $logDir;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->viewRenderer = $this->createMock(ViewRenderer::class);

        $this->logDir = $this->createTemporaryDirectory('logsctl');
        file_put_contents($this->logDir . DIRECTORY_SEPARATOR . 'app.log', "[INFO] hello\n");
        file_put_contents($this->logDir . DIRECTORY_SEPARATOR . 'app.log.20260803-095848.gz', 'gzbytes');
        file_put_contents($this->logDir . DIRECTORY_SEPARATOR . 'notes.txt', 'not a log');

        $this->config->method('getLogDir')->willReturn($this->logDir);
        $this->config->method('getMainLogFile')->willReturn($this->logDir . '/app.log');
    }

    private function controller(): SettingsLogsController
    {
        $resultHandler = self::createStub(ResultHandler::class);
        $appSettings = self::createStub(AppSettingsRepository::class);
        $appSettings->method('getByKey')->willReturn(Result::successWithArray([]));

        return new SettingsLogsController(
            $this->config,
            new LogDirectoryLister(),
            new LogTailReader(),
            $this->viewRenderer,
            self::createStub(CsrfService::class),
            new MercureSettings('', null, null, false),
            $resultHandler,
            new ByteFormatter(),
            new LogViewerToolbar(),
            self::createStub(LoggerInterface::class),
            new SettingsStoreReader(
                $appSettings,
                new ConfigDocumentLoader(),
                $this->config,
                $resultHandler,
            ),
            new TaskRegistry(),
            self::createStub(\App\Backup\SupportExport\SupportExportService::class),
            new \App\Web\Services\SupportExportListing(
                new \App\Backup\SupportExport\SupportExportFiles($this->logDir . '/no-support-folder'),
                self::createConfiguredStub(\App\Tasks\Jobs\TaskJobRepository::class, ['lastEndedRunFailed' => \App\Core\Models\Result::successWithBool(false)]),
                new TaskRegistry(),
                $resultHandler,
            ),
            new \App\Web\Security\CurrentPasswordCheck(
                $users = self::createStub(\App\Auth\UserRepository::class),
                new \App\Web\Security\PasswordHasher(new \App\Web\Security\CommonPasswords()),
                new \App\Web\Security\LoginRateLimiter(self::createStub(\App\Auth\LoginAttemptRepository::class), $resultHandler, self::createStub(LoggerInterface::class)),
                new \App\Web\Security\AuthPolicyFactory($this->config),
                $resultHandler,
                new \App\Web\Security\KnownBrowser(\Tests\Support\UnusedTempPath::with('known-browser-', '.key'), $users, $resultHandler),
            ),
        );
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function get(string $path, string $file, int $offset = -1): Request
    {
        return new Request('GET', $path, ['file' => $file, 'offset' => $offset]);
    }

    // tail

    public function testTailReturnsTheChunkAndTheOffsetProtocolFields(): void
    {
        $response = $this->controller()->tail($this->get('/ui/logs/tail', 'app.log'));

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->decode($response);
        self::assertTrue($payload['ok']);
        $data = $payload['data'];
        self::assertIsArray($data);
        self::assertSame('app.log', $data['file']);
        self::assertSame("[INFO] hello\n", $data['chunk']);
        self::assertSame(13, $data['nextOffset']);
        self::assertSame(13, $data['size']);
        self::assertFalse($data['reset']);
        self::assertFalse($data['truncated']);
    }

    public function testTailRejectsAMissingFileParameter(): void
    {
        $response = $this->controller()->tail(new Request('GET', '/ui/logs/tail'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('validation_error', $this->errorCode($response));
    }

    /**
     * An archive is gzip on disk; tailing one would stream compressed bytes into the
     * viewer. They are download-only, and saying so is a 400, not a 404. The file
     * exists, the operation does not apply to it.
     */
    public function testTailRefusesAnArchive(): void
    {
        $response = $this->controller()->tail($this->get('/ui/logs/tail', 'app.log.20260803-095848.gz'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('validation_error', $this->errorCode($response));
    }

    #[DataProvider('unacceptableNames')]
    public function testTailRefusesAnythingThatIsNotAListedLogFile(string $name): void
    {
        $response = $this->controller()->tail($this->get('/ui/logs/tail', $name));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->errorCode($response));
    }

    #[DataProvider('unacceptableNames')]
    public function testDownloadRefusesAnythingThatIsNotAListedLogFile(string $name): void
    {
        $response = $this->controller()->download($this->get('/ui/logs/download', $name));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->errorCode($response));
    }

    /** @return array<string, array{string}> */
    public static function unacceptableNames(): array
    {
        return [
            'parent traversal'   => ['../app.log'],
            'windows traversal'  => ['..\\app.log'],
            'nested path'        => ['sub/app.log'],
            'absolute path'      => ['/etc/passwd'],
            'present non-log'    => ['notes.txt'],
            'absent'             => ['nope.log'],
        ];
    }

    /**
     * With no data directory there is no log directory to read, which is a server-side
     * misconfiguration (5xx), not a client mistake. The distinction is what keeps a
     * fuzzer's 4xx noise from burying it in the log.
     */
    public function testTailReportsAnUnconfiguredLogDirectoryAsAServerError(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getLogDir')->willReturn('');
        $config->method('getMainLogFile')->willReturn('');
        $this->config = $config;

        $response = $this->controller()->tail($this->get('/ui/logs/tail', 'app.log'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('server_error', $this->errorCode($response));
    }

    // download

    public function testDownloadServesALiveLogAsAPlainTextAttachment(): void
    {
        $response = $this->controller()->download($this->get('/ui/logs/download', 'app.log'));

        self::assertSame(200, $response->getStatusCode());
        $headers = $response->getHeaders();
        self::assertSame('text/plain; charset=utf-8', $headers['Content-Type']);
        self::assertSame('attachment; filename="app.log"', $headers['Content-Disposition']);
        self::assertSame('bytes', $headers['Accept-Ranges']);
    }

    public function testDownloadServesACompressedArchiveAsGzip(): void
    {
        $response = $this->controller()->download($this->get('/ui/logs/download', 'app.log.20260803-095848.gz'));

        self::assertSame(200, $response->getStatusCode());
        $headers = $response->getHeaders();
        self::assertSame('application/gzip', $headers['Content-Type']);
        self::assertSame('attachment; filename="app.log.20260803-095848.gz"', $headers['Content-Disposition']);
    }

    /**
     * The attachment must actually carry the file. `withHeader()` rebuilds the
     * Response, and a rebuild that dropped the stream callback would send the right
     * headers with an empty body. A download that "works" and yields a 0-byte file.
     */
    public function testDownloadStreamsTheFileContents(): void
    {
        $response = $this->controller()->download($this->get('/ui/logs/download', 'app.log'));

        self::assertSame("[INFO] hello\n", $this->capture($response));
    }

    public function testHeadDownloadReturnsHeadersWithoutABody(): void
    {
        $request = new Request('HEAD', '/ui/logs/download', ['file' => 'app.log']);

        $response = $this->controller()->download($request);

        self::assertSame('', $this->capture($response));
        self::assertSame('attachment; filename="app.log"', $response->getHeaders()['Content-Disposition']);
    }

    /**
     * Send the response and return what it wrote.
     *
     * Two nested buffers, not one: the streaming callback calls `ob_flush()` after each
     * chunk, which empties the innermost buffer into the next level out. With a single
     * buffer the bytes escape to the test runner's stdout and the assertion sees "".
     */
    private function capture(Response $response): string
    {
        ob_start();
        ob_start();
        $response->send();
        ob_end_flush();

        return (string) ob_get_clean();
    }

    // page

    /**
     * The page must render even with nothing to show. A fresh install has no data
     * dir, and a 500 on Settings to Logs would be a worse failure than the empty state.
     */
    public function testIndexRendersWhenNoLogDirectoryIsConfigured(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getLogDir')->willReturn('');
        $config->method('getMainLogFile')->willReturn('');
        $this->config = $config;

        $this->viewRenderer->expects(self::exactly(2))->method('render')->willReturn('<html></html>');

        $response = $this->controller()->index(new Request('GET', '/settings/logs'));

        self::assertSame(200, $response->getStatusCode());
    }

    /** The main log is what the viewer should open on when it is present. */
    public function testIndexPreselectsTheMainLog(): void
    {
        file_put_contents($this->logDir . DIRECTORY_SEPARATOR . 'index.log', "x\n");

        /** @var array<string, mixed> $captured */
        $captured = [];
        $this->viewRenderer->method('render')
            ->willReturnCallback(static function (string $template, array $data) use (&$captured): string {
                if ($template === 'pages/settings/logs.php') {
                    $captured = $data;
                }
                return '';
            });

        $this->controller()->index(new Request('GET', '/settings/logs'));

        self::assertSame('app.log', $captured['defaultFile']);
        self::assertTrue($captured['logDirConfigured']);

        $fileOptions = $captured['fileOptions'];
        self::assertIsArray($fileOptions);
        $names = array_column($fileOptions, 'value');
        self::assertContains('index.log', $names);
        self::assertNotContains(
            'app.log.20260803-095848.gz',
            $names,
            'archives are download-only and must not appear in the tail picker',
        );
    }

    /**
     * The endpoint the open viewer re-reads its dropdowns from. It must describe the same
     * toolbar the page rendered. That is the whole point of it existing: the page's
     * lists were previously frozen at first paint, so a log file created since, or a
     * `minimum_log_level` changed under Settings to General, never reached the viewer.
     */
    public function testStateDescribesTheSameToolbarThePageRendered(): void
    {
        file_put_contents($this->logDir . DIRECTORY_SEPARATOR . 'index.log', "x\n");

        /** @var array<string, mixed> $captured */
        $captured = [];
        $this->viewRenderer->method('render')
            ->willReturnCallback(static function (string $template, array $data) use (&$captured): string {
                if ($template === 'pages/settings/logs.php') {
                    $captured = $data;
                }
                return '';
            });
        $this->controller()->index(new Request('GET', '/settings/logs'));

        $payload = $this->decode($this->controller()->state(new Request('GET', '/ui/logs/state')));
        self::assertTrue($payload['ok']);
        $data = $payload['data'];
        self::assertIsArray($data);

        self::assertSame($captured['fileOptions'], $data['files']);
        self::assertSame($captured['levelOptions'], $data['levels']);
        self::assertSame($captured['defaultFile'], $data['defaultFile']);
        self::assertSame($captured['defaultLevel'], $data['defaultLevel']);
    }

    public function testFilesPartialSlicesTheRequestedPageAndClampsPastTheEnd(): void
    {
        for ($i = 0; $i < 30; $i++) {
            file_put_contents(
                $this->logDir . DIRECTORY_SEPARATOR . sprintf('extra-%02d.log', $i),
                "x\n",
            );
        }

        /** @var array<string, mixed> $firstPage the render payload of the page-1 call */
        $firstPage = [];
        /** @var array<string, mixed> $clampedPage the render payload of the past-the-end call */
        $clampedPage = [];
        $this->viewRenderer->method('render')
            ->willReturnCallback(static function (string $template, array $data) use (&$firstPage, &$clampedPage): string {
                if ($template !== 'partials/logs-file-inventory.php') {
                    return '';
                }
                if ($data['page'] === 1) {
                    $firstPage = $data;
                } else {
                    $clampedPage = $data;
                }

                return '';
            });

        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['page' => 1]));
        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['page' => 99]));

        self::assertSame(1, $firstPage['page']);
        self::assertSame(25, $firstPage['perPage']);
        $firstPageRows = $firstPage['fileRows'];
        self::assertIsArray($firstPageRows);
        self::assertCount(25, $firstPageRows);
        self::assertGreaterThan(25, $firstPage['total']);
        self::assertSame(2, $firstPage['totalPages']);

        self::assertSame(2, $clampedPage['page'], 'a page past the end must clamp to the last page');
        self::assertSame($clampedPage['totalPages'], $clampedPage['page']);
        self::assertNotSame([], $clampedPage['fileRows']);
    }

    /**
     * Archives outnumber the live logs several times over on a long-running install, and
     * the table lists user task logs last, so listing archives by default buries them.
     */
    public function testFilesPartialListsLiveLogsUnlessAScopeAsksForArchives(): void
    {
        /** @var array<string, list<string>> $names file names each call rendered, keyed by scope */
        $names = [];
        $this->viewRenderer->method('render')
            ->willReturnCallback(static function (string $template, array $data) use (&$names): string {
                if ($template === 'partials/logs-file-inventory.php') {
                    $names[] = self::renderedNames($data['fileRows']);
                }
                return '';
            });

        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', []));
        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['state' => 'archived']));
        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['state' => 'all']));

        self::assertSame(['app.log'], $names[0]);
        self::assertSame(['app.log.20260803-095848.gz'], $names[1]);
        self::assertSame(['app.log', 'app.log.20260803-095848.gz'], $names[2]);
    }

    public function testFilesPartialNarrowsTheScopeByANameSearchThatIgnoresCase(): void
    {
        file_put_contents($this->logDir . DIRECTORY_SEPARATOR . 'convert-to-mkv.log', "x\n");
        file_put_contents($this->logDir . DIRECTORY_SEPARATOR . 'library-scan.log', "x\n");

        /** @var list<list<string>> $names file names each call rendered, in call order */
        $names = [];
        $this->viewRenderer->method('render')
            ->willReturnCallback(static function (string $template, array $data) use (&$names): string {
                if ($template === 'partials/logs-file-inventory.php') {
                    $names[] = self::renderedNames($data['fileRows']);
                }
                return '';
            });

        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['q' => 'CONVERT']));
        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['q' => 'app', 'state' => 'all']));
        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['q' => 'nothing-like-this']));

        self::assertSame(['convert-to-mkv.log'], $names[0]);
        self::assertSame(['app.log', 'app.log.20260803-095848.gz'], $names[1]);
        self::assertSame([], $names[2]);
    }

    /**
     * The file names of the rows one inventory render received, in table order.
     *
     * @return list<string>
     */
    private static function renderedNames(mixed $rows): array
    {
        self::assertIsArray($rows);
        $names = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            self::assertIsString($row['name'] ?? null);
            $names[] = $row['name'];
        }

        return $names;
    }

    public function testFilesPartialAcceptsAndClampsTheSharedPagerSize(): void
    {
        for ($i = 0; $i < 120; $i++) {
            file_put_contents(
                $this->logDir . DIRECTORY_SEPARATOR . sprintf('page-size-%03d.log', $i),
                "x\n",
            );
        }

        /** @var list<array<string, mixed>> $payloads */
        $payloads = [];
        $this->viewRenderer->method('render')
            ->willReturnCallback(static function (string $template, array $data) use (&$payloads): string {
                if ($template === 'partials/logs-file-inventory.php') {
                    $payloads[] = $data;
                }
                return '';
            });

        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['per_page' => 50]));
        $this->controller()->filesPartial(new Request('GET', '/partials/logs/files', ['per_page' => 500]));

        $firstPageRows = $payloads[0]['fileRows'];
        $maximumPageRows = $payloads[1]['fileRows'];
        self::assertIsArray($firstPageRows);
        self::assertIsArray($maximumPageRows);
        self::assertSame(50, $payloads[0]['perPage']);
        self::assertCount(50, $firstPageRows);
        self::assertSame(100, $payloads[1]['perPage']);
        self::assertCount(100, $maximumPageRows);
    }

    private function errorCode(Response $response): string
    {
        $payload = $this->decode($response);
        $error = $payload['error'];
        self::assertIsArray($error);
        $code = $error['code'];
        self::assertIsString($code);

        return $code;
    }
}
