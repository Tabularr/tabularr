<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Net\ThisMachineNames;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\DesktopOpenAction;
use App\Core\Process\DesktopOpener;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\DesktopOpenController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoopbackRelay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\FixedDesktopTypeLookup;
use Tests\Support\Process\RecordingDesktopSpawner;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `POST /ui/desktop/open` acts only for a browser at this machine, never for a request a
 * proxy outside Trusted Proxies relayed, and opens only a folder or a listed type. The real
 * factory reads a real REMOTE_ADDR, and a {@see RecordingDesktopSpawner} stands in for the
 * desktop, so a request let through is seen in what it recorded and starts nothing.
 */
final class DesktopOpenControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The request headers each case sets, cleared again after it. */
    private const array SET = ['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED'];

    /** @var list<string> */
    private const array LIBRARY_ROOTS = ['C:/media/Movies'];

    /** @var array<array-key, mixed> */
    private array $saved = [];

    private RecordingDesktopSpawner $spawner;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->saved = array_intersect_key($_SERVER, array_flip(self::SET));
        $this->spawner = new RecordingDesktopSpawner();
        $this->logger = new SpyLogger();
    }

    protected function tearDown(): void
    {
        foreach (self::SET as $key) {
            unset($_SERVER[$key]);
        }
        $_SERVER += $this->saved;
    }

    /** @return iterable<string, array{string}> */
    public static function forwardedHeaders(): iterable
    {
        yield 'X-Forwarded-For' => ['HTTP_X_FORWARDED_FOR'];
        yield 'X-Real-IP' => ['HTTP_X_REAL_IP'];
        yield 'Forwarded' => ['HTTP_FORWARDED'];
    }

    /**
     * A reverse proxy on this host that nobody listed connects from loopback for every
     * visitor, and the forwarded header it adds is what gives it away.
     */
    #[DataProvider('forwardedHeaders')]
    public function testALoopbackPeerRelayingForAnotherClientIsRefused(string $header): void
    {
        $_SERVER[$header] = $header === 'HTTP_FORWARDED' ? 'for=203.0.113.9' : '203.0.113.9';

        $response = $this->open('open', 'C:/media/Movies/Dune/Dune.mkv');

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('machine Tabularr runs on', $response->getBody());
        self::assertSame([], $this->spawner->argvs());
        self::assertSame(
            [NameMark::fromStars('Refused a desktop open from 127.0.0.1: relayed by a proxy outside *Trusted Proxies*.')],
            $this->logger->messagesAt(LogLevel::Warning),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function programs(): iterable
    {
        foreach (['open', 'open-with'] as $action) {
            yield $action . ' a batch file' => [$action, 'C:/media/Movies/run.cmd'];
            yield $action . ' a shortcut' => [$action, 'C:/media/Movies/Film.lnk'];
            yield $action . ' an internet shortcut' => [$action, 'C:/media/Movies/x.url'];
            yield $action . ' a name Windows trims to a program' => [$action, 'C:/media/Movies/run.bat.'];
            yield $action . ' with backslashes' => [$action, 'C:\\media\\Movies\\SETUP.EXE'];
            yield $action . ' a program named through a trailing dot folder' => [$action, 'C:\\media\\Movies\\run.cmd\\.'];
            yield $action . ' a program named through a climb back' => [$action, 'C:/media/Movies/run.cmd/x/..'];
            yield $action . ' a compiled help file' => [$action, 'C:/media/Movies/help.chm'];
            yield $action . ' a troubleshooting pack' => [$action, 'C:/media/Movies/pack.diagcab'];
            yield $action . ' a file with no extension' => [$action, 'C:/media/Movies/run'];
            yield $action . ' a web page' => [$action, 'C:/media/Movies/extras.html'];
            yield $action . ' a video name Linux reads with no extension' => [$action, 'C:/media/Movies/Film.mkv.'];
            yield $action . ' a text name Linux reads with no extension' => [$action, 'C:/media/Movies/note.txt '];
        }
    }

    #[DataProvider('programs')]
    public function testAFileOfAnUnlistedTypeIsNeverOpened(string $action, string $path): void
    {
        $response = $this->open($action, $path);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString("can't open this kind of file", $response->getBody());
        self::assertSame([], $this->spawner->argvs());
    }

    /** @return iterable<string, array{string}> */
    public static function listedTypes(): iterable
    {
        yield 'a video' => ['C:/media/Movies/Dune/Dune.mkv'];
        yield 'a subtitle' => ['C:/media/Movies/Dune/Dune.en.srt'];
        yield 'artwork' => ['C:/media/Movies/Dune/poster.jpg'];
        yield 'an NFO' => ['C:/media/Movies/Dune/movie.nfo'];
        yield 'a text file' => ['C:/media/Movies/Dune/notes.txt'];
    }

    #[DataProvider('listedTypes')]
    public function testAFileOfAListedTypeIsOpened(string $path): void
    {
        $response = $this->open('open', $path);

        self::assertNotSame(403, $response->getStatusCode());
        self::assertNotSame([], $this->spawner->argvs());
    }

    public function testAFolderIsOpened(): void
    {
        $library = $this->createTemporaryDirectory('desktop-open-folder');
        mkdir($library . '/Season 1');

        $response = $this->open('open', $library . '/Season 1', [$library]);

        self::assertNotSame(403, $response->getStatusCode());
        self::assertNotSame([], $this->spawner->argvs());
    }

    /** @return iterable<string, array{string}> */
    public static function programFolders(): iterable
    {
        yield 'a macOS app bundle' => ['Player.app'];
        yield 'an installer package' => ['Setup.pkg'];
        yield 'a Windows class id folder' => ['Tools.{ED7BA470-8E54-465E-825C-99712043E01C}'];
    }

    #[DataProvider('programFolders')]
    public function testAFolderThatIsAProgramIsNeverOpened(string $name): void
    {
        $library = $this->createTemporaryDirectory('desktop-open-bundle');
        mkdir($library . '/' . $name);

        $response = $this->open('open', $library . '/' . $name, [$library]);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString("can't open this kind of file", $response->getBody());
        self::assertSame([], $this->spawner->argvs());
    }

    /** A folder named like a video is still a folder, and opens. */
    public function testAFolderNamedLikeAVideoIsOpened(): void
    {
        $library = $this->createTemporaryDirectory('desktop-open-video-folder');
        mkdir($library . '/Extras.mkv');

        $response = $this->open('open', $library . '/Extras.mkv', [$library]);

        self::assertNotSame(403, $response->getStatusCode());
    }

    /** Showing a program in the file manager runs nothing, so it is still offered. */
    public function testAProgramCanStillBeShownInTheFileManager(): void
    {
        $response = $this->open(DesktopOpenAction::Reveal->value, 'C:/media/Movies/run.cmd');

        self::assertNotSame(403, $response->getStatusCode());
        self::assertNotSame([], $this->spawner->argvs());
    }

    public function testAVideoAtThisMachineIsOpened(): void
    {
        $response = $this->open('open', 'C:/media/Movies/Dune/Dune.mkv');

        self::assertNotSame(403, $response->getStatusCode());
        self::assertNotSame([], $this->spawner->argvs());
    }

    /** A link named like a video opens the program it points at, so the program decides. */
    public function testALinkToAProgramIsNeverOpened(): void
    {
        $library = $this->createTemporaryDirectory('desktop-open-link');
        file_put_contents($library . '/run.cmd', "@echo off\n");
        if (!@symlink($library . '/run.cmd', $library . '/clip.mkv')) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }

        $response = $this->open('open', $library . '/clip.mkv', [$library]);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString("can't open this kind of file", $response->getBody());
        self::assertSame([], $this->spawner->argvs());
    }

    /** @return iterable<string, array{string, string}> */
    public static function listedExtensionsHoldingAPage(): iterable
    {
        foreach (['open', 'open-with'] as $action) {
            foreach (['Film.sup', 'Film.m2v', 'Film.lrc', 'Film.idx', 'Film.md5'] as $name) {
                yield $action . ' ' . $name => [$action, 'C:/media/Movies/Dune/' . $name];
            }
        }
    }

    /** On Linux a listed extension the desktop types by its content as a web page is refused. */
    #[DataProvider('listedExtensionsHoldingAPage')]
    public function testAListedExtensionTheDesktopTypesAsAWebPageIsNeverOpened(string $action, string $path): void
    {
        $response = $this->open($action, $path, opener: $this->linuxOpener('text/html'));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString("Tabularr can't open this kind of file. Show it in the file manager instead.", $response->getBody());
        self::assertSame([], $this->spawner->argvs());
    }

    public function testAListedTypeTheDesktopAlsoListsIsHandedOn(): void
    {
        $response = $this->open('open', 'C:/media/Movies/Dune/Dune.mkv', opener: $this->linuxOpener('video/x-matroska'));

        self::assertNotSame(403, $response->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function actionsThatOpen(): iterable
    {
        yield 'open' => ['open'];
        yield 'open-with' => ['open-with'];
    }

    /** Where no desktop session runs, as for the Server under systemd, every action says why, whatever the file. */
    #[DataProvider('actionsAndTypesWithoutASession')]
    public function testWhereNoDesktopSessionRunsEveryActionSaysWhy(string $action, string $type): void
    {
        $response = $this->open($action, 'C:/media/Movies/Dune/Dune.sup', opener: $this->linuxOpener($type, false));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString(
            "Tabularr runs outside this computer's desktop, so a browser here can't open or show files. The desktop app can.",
            $response->getBody(),
        );
        self::assertSame([], $this->spawner->argvs());
    }

    /** @return iterable<string, array{string, string}> */
    public static function actionsAndTypesWithoutASession(): iterable
    {
        foreach (['open', 'open-with', 'reveal'] as $action) {
            foreach (['video/x-matroska', 'application/octet-stream', 'text/html'] as $type) {
                yield $action . ' ' . $type => [$action, $type];
            }
        }
    }

    /** Inside a session, `mimeopen` would ask in a terminal that does not exist, and the answer says so. */
    #[DataProvider('actionsThatOpen')]
    public function testAChooserThatAsksInATerminalIsSaidAndNotStarted(string $action): void
    {
        $response = $this->open(
            $action,
            'C:/media/Movies/Dune/Dune.sup',
            opener: $this->linuxOpener('application/octet-stream', programs: ['xdg-open', 'mimeopen']),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString("This computer's app chooser, mimeopen, asks in a terminal", $response->getBody());
        self::assertSame([], $this->spawner->argvs());
    }

    /** @param list<string> $programs the programs installed */
    private function linuxOpener(string $type, bool $inDesktopSession = true, array $programs = []): DesktopOpener
    {
        return new DesktopOpener(
            $this->spawner,
            platform: HostPlatform::Linux,
            types: new FixedDesktopTypeLookup($type),
            inDesktopSession: $inDesktopSession,
            hasProgram: static fn(string $program): bool => in_array($program, $programs, true),
        );
    }

    /** A relay on this computer that asks for another port is not a browser on it, as the claim page judges. */
    public function testARelayOnThisComputerIsRefusedBeforeAnythingOpens(): void
    {
        $response = $this->open('open', 'C:/media/Movies/Dune/Dune.mkv', host: 'desktopbox:8090');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->spawner->argvs());
        self::assertSame(
            ['Refused a desktop open from 127.0.0.1: relayed on this machine, asking for desktopbox:8090.'],
            $this->logger->messagesAt(LogLevel::Warning),
        );
    }

    public function testABrowserOnThisComputerByItsNameAndPortOpens(): void
    {
        $response = $this->open('open', 'C:/media/Movies/Dune/Dune.mkv', host: 'desktopbox:7676');

        self::assertNotSame(403, $response->getStatusCode());
        self::assertNotSame([], $this->spawner->argvs());
    }

    /** A link named like a video whose target is spelled through a volume name still opens the program, so the program decides. */
    public function testALinkToAProgramThroughAVolumeNameIsNeverOpened(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Volume names are Windows.');
        }
        $library = str_replace('/', '\\', $this->createTemporaryDirectory('desktop-open-volume'));
        file_put_contents($library . '\\run.cmd', "@echo off\n");
        $output = [];
        exec(CommandLine::quoteFor('mountvol', true) . ' ' . CommandLine::quoteFor(substr($library, 0, 2) . '\\', true) . ' /L', $output, $code);
        $volume = trim(implode('', $output));
        $link = [];
        if ($code === 0 && str_starts_with($volume, '\\\\?\\Volume{')) {
            exec(implode(' ', array_map(
                static fn(string $argument): string => CommandLine::quoteFor($argument, true),
                ['cmd', '/c', 'mklink', $library . '\\clip.mkv', $volume . substr($library, 3) . '\\run.cmd'],
            )), $link, $code);
        }
        if ($code !== 0 || !is_link($library . '\\clip.mkv')) {
            self::markTestSkipped('Cannot create a file symlink through a volume name here.');
        }

        $response = $this->open('open', $library . '\\clip.mkv', [$library]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->spawner->argvs());
    }

    /** @param list<string> $roots */
    private function open(
        string $action,
        string $path,
        array $roots = self::LIBRARY_ROOTS,
        string $host = '',
        ?DesktopOpener $opener = null,
    ): Response {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $config = self::createStub(Config::class);
        $config->method('fileSettingInt')->willReturn(7676);
        $controller = new DesktopOpenController(
            $opener ?? new DesktopOpener($this->spawner, onWindows: true),
            LibraryPathGuardFactory::withRoots($roots),
            ProbeGuardFactory::probesEverything(),
            new AuthPolicyFactory($config),
            new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['desktopbox']), $config, false),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $this->logger,
        );

        return $controller->open(
            new Request('POST', '/ui/desktop/open', [], $host === '' ? [] : ['host' => $host], ['action' => $action, 'path' => $path]),
        );
    }
}
