<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\ThisMachineNames;
use App\Core\Process\DesktopOpenAction;
use App\Core\Process\DesktopOpener;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\DesktopOpenController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CsrfService;
use App\Web\Security\LoopbackRelay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Process\RecordingDesktopSpawner;

/**
 * `POST /ui/desktop/open` opens a file on the machine the server runs on, and until this
 * it opened any file on it.
 *
 * The route was already gated to a loopback client and to a CSRF token, and neither says
 * anything about which file may be named. A page on that machine, or anything that got a
 * request onto it, could hand the route an absolute path and have the host's own default
 * program start on it: `reveal` opens a file manager anywhere on the disk, and `open`
 * starts whatever the OS associates with the extension. The three actions exist to reach
 * the library from a browser tab, so the library is what they reach.
 *
 * The refusal is read off the response. A 403 is reachable only from the guard, and the
 * opener runs after it, so a status that is not 403 is proof the path was let through.
 *
 * The opener is handed a {@see RecordingDesktopSpawner}, because a path let through reaches
 * a real verb and every verb starts a program on somebody's screen. This file was written
 * against an opener that could, and the three cases of the admitted path then opened a
 * folder window, raised the "Open with" chooser and asked the shell to reveal a file on
 * every full run of the suite. It reported green throughout: a verb the shell accepts
 * reports success, and `explorer.exe` handed a path that does not exist opens a default
 * folder rather than failing, so nothing in the output said it had happened.
 */
final class DesktopOpenControllerPathScopeTest extends TestCase
{
    /** @var list<string> */
    private const array LIBRARY_ROOTS = ['/media/Movies', 'C:/media/Series'];

    /** A file inside a root, which no test host has. */
    private const string INSIDE = '/media/Movies/Dune (2021)/Dune.mkv';

    /** What the opener was handed for the request under test, and what it recorded. */
    private RecordingDesktopSpawner $spawner;

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function outsidePaths(): iterable
    {
        yield 'a system binary' => ['C:/Windows/System32/calc.exe'];
        yield 'a posix system file' => ['/etc/passwd'];
        yield 'traversal out of a root' => ['/media/Movies/../../etc/shadow'];
        yield 'a sibling that shares a prefix' => ['/media/Movies2/Elsewhere.mkv'];
        yield 'nothing at all' => [''];
    }

    #[DataProvider('outsidePaths')]
    public function testAPathOutsideTheLibraryIsRefused(string $path): void
    {
        $response = $this->open('open', $path);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('not in your library', $response->getBody());
    }

    /**
     * @return iterable<string, array{0: DesktopOpenAction}>
     */
    public static function actions(): iterable
    {
        foreach (DesktopOpenAction::cases() as $action) {
            yield $action->value => [$action];
        }
    }

    /**
     * All three actions, because "reveal" hands the same path to the same shell API that
     * "open" does, and a guard on one verb is a guard on none.
     */
    #[DataProvider('actions')]
    public function testEveryActionIsGuarded(DesktopOpenAction $action): void
    {
        $response = $this->open($action->value, 'C:/Windows/System32/calc.exe');

        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * A file in the library reaches the opener, which on a host that has no such file
     * answers for itself. What matters is that the guard did not answer.
     */
    #[DataProvider('actions')]
    public function testAFileInTheLibraryReachesTheOpener(DesktopOpenAction $action): void
    {
        $response = $this->open($action->value, self::INSIDE);

        self::assertNotSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('not in your library', $response->getBody());
        // Positively, rather than by the absence of a refusal. The opener was asked to start
        // something, which is the whole claim here; which argv each verb decides on, and
        // where the path sits in it, is DesktopOpenerTest's.
        self::assertNotSame([], $this->spawner->argvs(), 'The opener was never reached.');
    }

    /**
     * The path check runs after the loopback check, so a remote browser is still told the
     * thing that is actually wrong with its request rather than the second thing.
     */
    public function testARemoteClientStillGetsTheRemoteRefusal(): void
    {
        $response = $this->open('open', 'C:/Windows/System32/calc.exe', sameMachine: false);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('machine Tabularr runs on', $response->getBody());
    }

    /** An unknown verb is refused before the path is looked at, as it was before. */
    public function testAnUnknownActionIsStillRefusedFirst(): void
    {
        $response = $this->open('format-the-disk', self::INSIDE);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Unknown action', $response->getBody());
    }

    private function open(string $action, string $path, bool $sameMachine = true): Response
    {
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('validateRequest')->willReturn(true);

        // The real factory over a real REMOTE_ADDR, because whether loopback counts as this
        // machine is the production rule this route is gated on, and a double would answer
        // it from whatever the test said instead.
        $_SERVER['REMOTE_ADDR'] = $sameMachine ? '127.0.0.1' : '203.0.113.9';
        $policies = new AuthPolicyFactory(self::createStub(Config::class));

        $logger = self::createStub(LoggerInterface::class);

        // A recording spawner, because the opener is reached on purpose here and every verb
        // it has starts a program. With a real one this file opened a folder window, raised
        // the "Open with" chooser and asked the shell to reveal a file on each full run, and
        // reported green while doing it.
        $this->spawner = new RecordingDesktopSpawner();

        // The Windows verb table on every host, so what an admitted path reaches is the same
        // everywhere. The POSIX table asks `is_executable()` for `xdg-open` before it hands
        // anything over, which would leave the assertion below reading the machine rather
        // than the guard. Which table is right for which platform is DesktopOpenerTest's.
        $controller = new DesktopOpenController(
            new DesktopOpener($this->spawner, onWindows: true),
            LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS),
            ProbeGuardFactory::probesEverything(),
            $policies,
            new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => []), self::createStub(Config::class), false),
            new ResultHandler($logger),
            $logger,
        );

        return $controller->open(
            new Request('POST', '/ui/desktop/open', [], [], ['action' => $action, 'path' => $path]),
        );
    }
}
