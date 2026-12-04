<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Files\PermissionState;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\SettingsDirectoryController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FakeFilePermissions;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The inline status of a directory setting and the button that creates a missing folder,
 * both served by {@see SettingsDirectoryController}.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsDirectoryControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    private SettingsDirectoryController $controller;
    private Config $config;
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);

        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('tok');

        $this->controller = new SettingsDirectoryController($csrf, $this->silentLogger(), FileTransferFactory::sameDevice(), new ResultHandler($this->silentLogger()), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), new \App\Backup\LibraryList\LibraryListFolder(self::createStub(\App\Config\Config::class), \Tests\Support\LibraryPathGuardFactory::empty()));
    }

    /**
     * A folder on a share that gives no answer reads as not answering, at once, and neither the
     * status nor the Create Folder button touches it in this process.
     */
    public function testAFolderOnASilentShareReadsAsNotAnswering(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $controller = new SettingsDirectoryController(
            self::createStub(CsrfService::class),
            $this->silentLogger(),
            FileTransferFactory::sameDevice(),
            new ResultHandler($this->silentLogger()),
            \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk),
            new \App\Backup\LibraryList\LibraryListFolder(self::createStub(\App\Config\Config::class), \Tests\Support\LibraryPathGuardFactory::empty()),
        );

        $status = $controller->validateDirectory($this->request(['path' => '//nas/media/Trash']))->getBody();
        $created = $controller->createDirectory($this->request(['path' => '//nas/media/Trash']))->getBody();

        self::assertStringContainsString('No answer from this folder', $status);
        self::assertStringNotContainsString('Create Folder', $status);
        self::assertSame($status, $created);
        self::assertSame(['//nas/media'], $disk->asked, 'The share is asked once, from a child, and then left alone.');
    }

    public function testAnEmptyDirectoryFieldReportsMissingRatherThanNotFound(): void
    {
        $body = $this->controller->validateDirectory(new Request('POST', '/settings/validate-directory', body: [
            'db_backup_dir' => '   ',
        ]))->getBody();

        self::assertStringNotContainsString('does not exist', $body);
    }

    public function testAnExistingDirectoryValidatesAndAMissingOneDoesNot(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('settings-pages-validate');

        $ok = $this->controller->validateDirectory(
            new Request('POST', '/x', body: ['db_backup_dir' => $this->tempDir]),
        )->getBody();
        $missing = $this->controller->validateDirectory(
            new Request('POST', '/x', body: ['db_backup_dir' => $this->tempDir . '/nope']),
        )->getBody();

        self::assertNotSame($ok, $missing);
        self::assertStringContainsString('does not exist', $missing);
        self::assertStringNotContainsString('does not exist', $ok);
    }

    /**
     * HTMX submits the enclosing form by default. The triggering field must therefore
     * win over an earlier, existing directory that happens to be present in the same
     * request, or Temp/Transcode can falsely report that Trash exists.
     */
    public function testDirectoryValidationUsesTheTriggeringFieldWhenTheFormContainsOtherDirectories(): void
    {
        $missingPath = $this->createTemporaryDirectory('settings-missing') . '/settings-missing';

        $response = $this->controller->validateDirectory($this->request(
            [
                'trash_dir' => sys_get_temp_dir(),
                'temp_dir'  => $missingPath,
            ],
            ['HX-Trigger-Name' => 'temp_dir'],
        ));

        self::assertStringContainsString('This folder does not exist', $response->getBody());
        self::assertStringContainsString(basename($missingPath), $response->getBody());
        self::assertStringNotContainsString('This folder exists', $response->getBody());
    }

    /** The inline action must recursively create the exact missing directory it reports. */
    public function testCreateDirectoryCreatesTheRequestedNestedPath(): void
    {
        $parent = $this->createTemporaryDirectory('settings-create') . '/settings-create';
        $target = $parent . '/nested';

        try {
            $response = $this->controller->createDirectory($this->request([
                'path'  => $target,
                '_csrf' => 'test-token',
            ]));

            self::assertDirectoryExists($target);
            self::assertStringContainsString('This folder exists', $response->getBody());
        } finally {
            if (is_dir($target)) {
                rmdir($target);
            }
            if (is_dir($parent)) {
                rmdir($parent);
            }
        }
    }

    /** A folder the button makes in a group-shared `2775` folder takes that folder's group and mode. */
    public function testCreateDirectoryGivesTheNewFolderItsParentsGroupAndMode(): void
    {
        $parent = $this->createTemporaryDirectory('settings-create-shared');
        $permissions = (new FakeFilePermissions(heldGroups: [1500]))->name(1500, 'media', 'media');
        $permissions->set($parent, 02775, 1001, 1500);
        $controller = new SettingsDirectoryController(
            self::createStub(CsrfService::class),
            $this->silentLogger(),
            FileTransferFactory::withPermissions($permissions),
            new ResultHandler($this->silentLogger()),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            new \App\Backup\LibraryList\LibraryListFolder(self::createStub(\App\Config\Config::class), \Tests\Support\LibraryPathGuardFactory::empty()),
        );

        $controller->createDirectory($this->request(['path' => $parent . '/Trash']));

        self::assertEquals(new PermissionState(02775, 900, 1500), $permissions->stateOf($parent . '/Trash'));
    }

    /** A folder inside a read-only library is refused and not created. */
    public function testCreateDirectoryRefusesAFolderTheAppMayNotWrite(): void
    {
        $parent = $this->createTemporaryDirectory('settings-create-read-only');
        $controller = new SettingsDirectoryController(
            self::createStub(CsrfService::class),
            $this->silentLogger(),
            FileTransferFactory::readOnlyUnder($parent),
            new ResultHandler($this->silentLogger()),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            new \App\Backup\LibraryList\LibraryListFolder(self::createStub(\App\Config\Config::class), \Tests\Support\LibraryPathGuardFactory::empty()),
        );

        $response = $controller->createDirectory($this->request(['path' => $parent . '/Trash']));

        self::assertDirectoryDoesNotExist($parent . '/Trash');
        // The refusal's own reason is shown, since permissions are not what stopped it.
        self::assertStringContainsString('Could not create the folder: This library is read only', $response->getBody());
        self::assertStringNotContainsString('permissions', $response->getBody());
    }

    public function testExplicitPathWinsOverTheTriggerAndTrimsWhitespace(): void
    {
        $directory = $this->createTemporaryDirectory('directory-explicit');
        $response = $this->controller->validateDirectory($this->request(
            ['path' => '  ' . $directory . '  ', 'temp_dir' => $directory . '/missing'],
            ['HX-Trigger-Name' => 'temp_dir'],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('This folder exists', $response->getBody());
    }

    public function testTriggerNameAndValueTrimWhitespace(): void
    {
        $directory = $this->createTemporaryDirectory('directory-trigger');
        $response = $this->controller->validateDirectory($this->request(
            ['trash_dir' => $directory . '/missing', 'temp_dir' => '  ' . $directory . '  '],
            ['HX-Trigger-Name' => '  temp_dir  '],
        ));

        self::assertStringContainsString('This folder exists', $response->getBody());
    }

    /** The Library List Folder field says so at once when the folder sits inside a library. */
    public function testALibraryListFolderInsideALibraryIsRefusedBesideItsStatus(): void
    {
        $library = $this->createTemporaryDirectory('library-list-library');
        $inside = $library . '/lists';
        mkdir($inside);
        $controller = new SettingsDirectoryController(
            self::createStub(CsrfService::class),
            $this->silentLogger(),
            FileTransferFactory::sameDevice(),
            new ResultHandler($this->silentLogger()),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            new \App\Backup\LibraryList\LibraryListFolder(self::createStub(Config::class), \Tests\Support\LibraryPathGuardFactory::withRoots([$library])),
        );

        $refused = $controller->validateDirectory($this->request(['library_list_dir' => $inside], ['HX-Trigger-Name' => 'library_list_dir']))->getBody();
        $otherField = $controller->validateDirectory($this->request(['temp_dir' => $inside], ['HX-Trigger-Name' => 'temp_dir']))->getBody();

        self::assertStringContainsString('dir-status--error', $refused);
        self::assertStringContainsString('The Library List Folder is inside a library', $refused);
        self::assertStringNotContainsString('Library List Folder', $otherField);
    }

    public function testAmbiguousDirectoryFieldsDoNotChooseAnExistingFolder(): void
    {
        $directory = $this->createTemporaryDirectory('directory-ambiguous');
        $response = $this->controller->validateDirectory($this->request([
            'temp_dir' => $directory, 'trash_dir' => $directory,
        ]));

        self::assertStringContainsString('Type the path of a folder.', $response->getBody());
        self::assertStringNotContainsString('This folder exists', $response->getBody());
    }

    public function testMissingDirectoryActionKeepsItsHtmxContractAndEscapedPayload(): void
    {
        $path = $this->createTemporaryDirectory('directory-action') . '/missing "quoted"';
        $html = $this->controller->validateDirectory($this->request(['path' => $path]))->getBody();
        self::assertStringContainsString('hx-post="/settings/create-directory"', $html);
        self::assertStringContainsString('hx-params="path,_csrf"', $html);
        self::assertStringContainsString('hx-target="closest .dir-status"', $html);
        self::assertStringContainsString('hx-swap="innerHTML"', $html);
        self::assertStringContainsString('type="button" class="btn btn--link"', $html);
        self::assertSame(1, preg_match('/hx-vals=\'([^\']*)\'/', $html, $matches));
        $encodedValues = $matches[1] ?? null;
        self::assertIsString($encodedValues);
        self::assertSame(['path' => $path, '_csrf' => 'tok'], json_decode(html_entity_decode($encodedValues, ENT_QUOTES, 'UTF-8'), true));
    }

    public function testCreatingAnExistingOrBlankDirectoryDoesNotCreateAnotherFolder(): void
    {
        $directory = $this->createTemporaryDirectory('directory-existing');
        $response = $this->controller->createDirectory($this->request(['path' => '  ' . $directory . '  ']));
        self::assertStringContainsString('This folder exists', $response->getBody());
        self::assertStringContainsString('Type the path of a folder.', $this->controller->createDirectory($this->request(['path' => '  ']))->getBody());
        self::assertSame([], array_values(array_diff(scandir($directory) ?: [], ['.', '..'])));
    }

    /** An invalid path logs a safe notice without creating a warning event. */
    public function testUnencodablePathLogsNoticeWithValidUtf8(): void
    {
        $sink = new CollectingLogSink();
        $events = new CollectingLogSink();
        $path = $this->createTemporaryDirectory('directory-notice') . "/missing-\xB1";
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Notice,
            new LogClock($this->config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$sink],
            eventSink: $events,
        );
        $controller = new SettingsDirectoryController(
            self::createStub(CsrfService::class),
            $logger,
            FileTransferFactory::sameDevice(),
            new ResultHandler($logger),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            new \App\Backup\LibraryList\LibraryListFolder(self::createStub(\App\Config\Config::class), \Tests\Support\LibraryPathGuardFactory::empty()),
        );

        $html = $controller->validateDirectory($this->request(['path' => $path]))->getBody();

        self::assertCount(1, $sink->records);
        $record = $sink->records[0];
        self::assertSame(LogLevel::Notice, $record->level);
        self::assertSame('Directory creation action cannot encode path="' . substr($path, 0, -1) . "\u{FFFD}" . '".', $record->message);
        self::assertSame('SettingsDirectoryController', $record->category);
        self::assertSame(1, preg_match('//u', $record->toLine()));
        self::assertSame([], $events->records);
        self::assertStringContainsString('This path cannot be created from here.', $html);
        self::assertStringNotContainsString('<button', $html);
    }

    public function testUnencodableMissingPathReportsAnErrorWithoutACreateButton(): void
    {
        $path = $this->createTemporaryDirectory('directory-unencodable') . "/missing-\xB1";
        $html = $this->controller->validateDirectory($this->request(['path' => $path]))->getBody();

        self::assertStringContainsString('dir-status--error', $html);
        self::assertStringContainsString('This path cannot be created from here.', $html);
        self::assertStringNotContainsString('<button', $html);
        self::assertStringNotContainsString('hx-vals', $html);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function request(array $body, array $headers = []): Request&Stub
    {
        $request = self::createStub(Request::class);
        $request->method('getInputParam')
            ->willReturnCallback(
                static fn(string $key, mixed $default = null): mixed => $body[$key] ?? $default,
            );
        $request->method('getStringInput')
            ->willReturnCallback(
                static fn(string $key, string $default = ''): string => is_string($body[$key] ?? null)
                    ? $body[$key]
                    : $default,
            );
        $request->method('getBodyParams')->willReturn($body);
        $request->method('getHeader')
            ->willReturnCallback(
                static function (string $name, ?string $default = null) use ($headers): ?string {
                    foreach ($headers as $headerName => $value) {
                        if (strcasecmp($headerName, $name) === 0) {
                            return $value;
                        }
                    }

                    return $default;
                },
            );

        return $request;
    }

    /** Logger is final, so a real one at the Silent threshold with no sinks stands in. */
    private function silentLogger(): Logger
    {
        return new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($this->config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );
    }
}
