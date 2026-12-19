<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Core\AppVersion;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Process\DesktopOpenAction;
use App\Core\Process\DesktopOpener;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Extensions\OpenableFiles;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\ClientAddress;
use App\Web\Security\LoopbackRelay;

/**
 * `POST /ui/desktop/open` plays a file in this machine's own player, shows the OS "Open
 * with" chooser for it, or reveals it in the file manager.
 *
 * TabularrShell.exe does all three without a server round trip, because the window and
 * the server are the same computer and the shell calls `ShellExecuteW` itself. See
 * `desktop/src/commands.rs`. A browser tab open on that same computer is in the same
 * position and has no way to act on it, because the three context-menu items are hidden
 * outside the shell, keyed on `is-desktop-shell` in `context-menu.css`. So someone browsing
 * to `http://localhost:7676` on the machine the app is installed on cannot open their own
 * files. This is that person's route.
 *
 * It refuses everybody else, here, on every request. The page hides the menu items unless
 * the server told it the browser is local, and a hidden menu item is a decoration rather
 * than a control. What is offered is the page's business, and what is done is this
 * controller's. A request from a LAN browser otherwise starts a video player on the server,
 * in a session nobody is looking at, filling a screen in another room, and the person who
 * clicked has no way to see that it happened, let alone stop it.
 * {@see LoopbackRelay::isOnThisComputer()} is the gate, loopback with no relay spotted, for
 * that reason.
 *
 * It is a POST, CSRF-checked and behind AuthGuard, for the three reasons
 * `/ui/system/power/quit` is. This host's cookie jar is not scoped by port, so a GET is
 * reachable from an `<img>` tag on any page sharing it, and starting a program on the
 * server's desktop is worth more protection than a route that reads. It is absent from
 * {@see \App\Web\Security\PublicRouteRegistry}.
 *
 * A request a proxy outside Trusted Proxies relayed is refused as not this machine, because
 * {@see \App\Web\Security\ClientAddress::isSameMachine()} reads its forwarded header, and so is
 * a request through a relay on this computer that asked for another host or port. Open
 * and "Open with" take a folder or a file whose type {@see OpenableFiles} lists, and refuse
 * every other, because a double-click on a program runs it as the person signed in at this
 * desktop. The name judged is the one the desktop opens, read with `.` and `..` resolved and
 * again through any link. On Linux the opener then refuses a type the desktop's own lookup
 * gives that {@see \App\Core\Process\DesktopFileTypes} does not list. Reveal still shows any
 * file.
 *
 * The path is confined to the library on top of all that. Loopback says which machine
 * asked, not which file it may name, and without the check the route opens any absolute
 * path on the host with whatever program the OS has for it. See
 * docs/SECURITY.md "Paths a request names stay inside the library".
 */
final readonly class DesktopOpenController
{
    public function __construct(
        private DesktopOpener     $opener,
        private LibraryPathGuard  $libraryPathGuard,
        private UnreachableRootGuard $rootGuard,
        private AuthPolicyFactory $authPolicyFactory,
        private LoopbackRelay     $loopbackRelay,
        private ResultHandler     $resultHandler,
        private LoggerInterface   $logger,
    ) {}

    /** `POST /ui/desktop/open` */
    public function open(Request $request): Response
    {
        $client = $this->authPolicyFactory->clientAddress($this->authPolicyFactory->current());
        if (!$this->loopbackRelay->isOnThisComputer($request, $client)) {
            // This is logged as a warning. The page does not offer these items to a
            // remote browser, so a request that gets here is either a stale page from a
            // session that moved or somebody probing, and both are worth a line naming the
            // address that asked.
            $this->logger->warning(
                'Refused a desktop open from ' . $client->forLog() . ': ' . $this->refusalReason($request, $client),
                LogCategory::forClass(self::class),
            );

            return Response::json([
                'ok'    => false,
                'error' => 'This only works from a browser on the machine ' . AppVersion::NAME . ' runs on.',
            ], 403);
        }

        $action = DesktopOpenAction::tryFrom($request->getStringInput('action'));
        if ($action === null) {
            return Response::json(['ok' => false, 'error' => 'Unknown action.'], 400);
        }

        $path = $request->getStringInput('path');

        // Being on this machine is not the same as being allowed to name any file on it.
        // Without this, the route starts the host's default program for any absolute path a
        // request cares to name, which is a file manager and a video player pointed at the
        // whole disk. The three actions exist to reach the library from a browser tab, so
        // the library is what they reach. All three are checked, because "reveal" hands the
        // same path to a shell API that "open" does.
        if (!$this->libraryPathGuard->isInsideLibrary($path)) {
            $this->logger->warning(
                'Refused a desktop ' . $action->value . ' of a path outside every library root: ' . LogText::path($path),
                LogCategory::forClass(self::class),
            );

            return Response::json([
                'ok'    => false,
                'error' => 'That file is not in your library.',
            ], 403);
        }

        if ($action !== DesktopOpenAction::Reveal && !$this->opens($path)) {
            $this->logger->warning(
                'Refused a desktop ' . $action->value . ' of a kind of file it does not open: ' . LogText::path($path),
                LogCategory::forClass(self::class),
            );

            return Response::json(['ok' => false, 'error' => DesktopOpener::REFUSAL], 403);
        }

        $opened = $this->opener->run($action, $path)
            ->log($this->resultHandler, __METHOD__);

        if ($opened->isInvalidFileExtensionFailure()) {
            return Response::json(['ok' => false, 'error' => DesktopOpener::REFUSAL], 403);
        }
        if ($opened->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($opened)], 400);
        }

        return Response::json(['ok' => true]);
    }

    /** Why a visitor is not on this computer, for the refusal's log line. */
    private function refusalReason(Request $request, ClientAddress $client): string
    {
        if ($client->forwardedByUntrustedPeer) {
            return NameMark::fromStars('relayed by a proxy outside *Trusted Proxies*.');
        }
        $relayed = $this->loopbackRelay->foreignHostOf($request, $client);

        return $relayed === null ? 'not this machine.' : 'relayed on this machine, asking for ' . $relayed . '.';
    }

    /**
     * Whether $path is a folder or a file {@see OpenableFiles} opens. Windows opens `run.cmd\.`
     * and `run.cmd\x\..` as `run.cmd`, a link opens its target, and a short name such as
     * `RUN~1.MKV` hides a long extension, so the name with `.` and `..` resolved and the name it
     * lands at must both pass. An existing path whose landing cannot be named is refused.
     */
    private function opens(string $path): bool
    {
        $names = [basename(PathNormalizer::collapseTraversal($path))];
        $real = $this->rootGuard->landingPath($path);
        $folder = $this->rootGuard->directoryExists($path) === true;
        if (is_string($real)) {
            $names[] = basename(PathNormalizer::toUnix($real));
        } elseif ($real === null || $folder || $this->rootGuard->fileExists($path) !== false) {
            return false;
        }

        foreach ($names as $name) {
            if (!($folder ? OpenableFiles::isOpenableFolder($name) : OpenableFiles::isOpenableFile($name))) {
                return false;
            }
        }

        return true;
    }
}
