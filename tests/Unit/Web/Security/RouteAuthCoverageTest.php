<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Routing\Router;
use App\Web\Routing\RouteTable;
use App\Web\Security\PublicRouteRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\RegisteredRoutes;

/**
 * The fence that keeps "you cannot reach anything before logging in" true.
 *
 * {@see \App\Web\Security\AuthGuard} is deny-by-default, so a new route is protected
 * the moment it is registered. That part needs no test. What *does* need a test is
 * the inverse: that nobody quietly widens {@see PublicRouteRegistry}, and that the
 * handful of genuinely public paths stay the handful we reasoned about.
 *
 * The route list is read from the real {@see RouteTable::register()} via
 * {@see Router::registeredRoutes()} rather than being restated here. A hand-copied
 * list would drift from the routing table silently, which is the exact class of
 * mistake this file exists to catch.
 */
final class RouteAuthCoverageTest extends TestCase
{
    /**
     * Every path that may be served without a session, with the reason it is on the
     * list. Changing this set is a security decision and should be a conscious diff.
     *
     * @var array<string, string>
     */
    private const array EXPECTED_PUBLIC = [
        '/login'       => 'The sign-in surface itself; gating it is a redirect loop.',
        '/claim'       => 'The claim page of a fresh install, which nobody can sign in before. It asks for the code '
            . 'only an administrator of the machine can read, and sends a claimed install to the app.',
        '/api/health'  => 'Uptime probe. Payload is liveness only ({ok, service, status, time, launch}) BECAUSE it answers '
            . 'anonymously — no version, build or commit, which would let anyone who can reach the port match this '
            . 'install against a published advisory. Build identity is on the token-gated /api/v1/system/status; '
            . 'MigrationGateTest fails if it reappears here.',
        '/hooks/*' => 'A trigger fired by Sonarr, Radarr, Lidarr, Bazarr or a script with its own token, '
            . 'which may arrive as Basic credentials because those apps cannot all send a Bearer header, '
            . "and Bazarr's Test button at /hooks/stats with the same token.",
        '/ui/system/memory/idle-release' => 'The idle auto-release probe, refused by ApiAuthGuard without the internal '
            . 'system:memory token no user can mint.',
        '/api/v1/openapi.json' => 'The API description, the same file on every install and published on the website.',
        '/ui/system/tray-activity' => 'The Windows tray asks whether a task is running. TrayActivityController answers '
            . 'only this machine, with one yes or no, and refuses a request relayed by an untrusted proxy.',
        '/migration-status' => 'Polled by the database-migration gate, which is served INSTEAD of every '
            . 'page including /login — a session-gated status endpoint could never be reached from it, '
            . 'so the page would wait forever on an app that had already recovered. Reads one file under '
            . 'the runtime dir and returns schema version numbers plus a step description: no paths, no '
            . 'config, no data, and nothing an anonymous caller could not infer from being shown the gate.',
    ];

    /** Sensitive prefixes that must never be publicly reachable. */
    private const array MUST_BE_GATED = [
        '/',
        '/media',
        '/settings/security',
        '/settings/general',
        '/ui/media',
        '/ui/files/1/serve',
        '/ui/files/1/stream',
        '/api/trash-files/serve',
        '/partials/subtitles',
        '/partials/path-lists/favorites',
        '/partials/path-lists/favorites/save',
        '/partials/path-lists/favorites/delete',
        '/partials/path-lists/recent',
        '/partials/path-lists/recent/clear',
        '/ui/path-lists/recent/add',
        '/ui/subtitles/view',
        // NB: the task *dashboard* page path is deliberately not listed. It collides
        // with the Mercure `/tasks` topic string and trips the hardcoded-topic rule.
        // These cover the same surface without the false positive.
        '/ui/tasks/1',
        '/partials/task-dashboard',
        '/ui/settings/api-tokens',
        // It names the folders each media server holds.
        '/settings/libraries/media-server-folders',
        // It names the folders on disk under a library path.
        '/settings/libraries/path/title-folders',
        // They name the library paths and add a media server to them.
        '/settings/connections/library-paths',
        '/settings/connections/library-paths/add',
        '/logout',
    ];

    public function testSharedPathListRoutesReplaceEveryOldListRoute(): void
    {
        $routes = $this->registeredRoutes();
        $paths = array_column($routes, 'path');
        foreach (['/partials/path-lists/favorites', '/partials/path-lists/favorites/save', '/partials/path-lists/favorites/delete', '/partials/path-lists/recent', '/partials/path-lists/recent/clear', '/ui/path-lists/recent/add'] as $path) {
            self::assertContains($path, $paths);
        }
        foreach ($paths as $path) {
            self::assertDoesNotMatchRegularExpression('~^/(?:api|partials)/path-nav/(?:favorites|recent-paths)(?:/|$)~', $path);
        }
    }

    public function testEveryRegisteredRouteIsEitherGatedOrConsciouslyPublic(): void
    {
        $registry = new PublicRouteRegistry();

        $unexpectedlyPublic = [];
        foreach ($this->registeredRoutes() as $route) {
            if (!$registry->isPublic($route['path'])) {
                continue;
            }

            if (!$this->isExpectedPublic($route['path'])) {
                $unexpectedlyPublic[] = $route['method'] . ' ' . $route['path'];
            }
        }

        self::assertSame(
            [],
            $unexpectedlyPublic,
            "These routes are reachable WITHOUT authentication but are not in this test's "
            . "reasoned allowlist. Either they should be gated (remove them from "
            . "PublicRouteRegistry), or the exposure is deliberate — in which case add them to "
            . "EXPECTED_PUBLIC here, with the reason, in the same commit:\n  "
            . implode("\n  ", $unexpectedlyPublic),
        );
    }

    /**
     * The mirror: the routes that would leak the library, the files, or the settings
     * must be gated. Asserted against the live registry, not against a belief.
     */
    public function testSensitiveRoutesAreNotPublic(): void
    {
        $registry = new PublicRouteRegistry();

        foreach (self::MUST_BE_GATED as $path) {
            self::assertFalse(
                $registry->isPublic($path),
                sprintf('"%s" must require authentication but PublicRouteRegistry treats it as public.', $path),
            );
        }
    }

    /** The allowlist is only meaningful if the login route is actually on it. */
    public function testTheLoginRouteIsPublic(): void
    {
        $registry = new PublicRouteRegistry();

        self::assertTrue($registry->isPublic('/login'));
        self::assertTrue($registry->isPublic('/api/health'));
        self::assertTrue($registry->isPublic('/hooks/triggers/12'));
        self::assertFalse($registry->isPublic('/api/v1/triggers/12'));
        self::assertFalse($registry->isPublic('/api/v1/tasks'));
    }

    /**
     * A near-miss must not slip through the prefix match: `/api/v1x/...` is not the
     * external API, and a path that merely *contains* `/login` is not the login page.
     */
    public function testPrefixMatchingDoesNotOverReach(): void
    {
        $registry = new PublicRouteRegistry();

        self::assertFalse($registry->isPublic('/api/v1x/tasks'));
        self::assertFalse($registry->isPublic('/api/v1'));
        self::assertFalse($registry->isPublic('/hooksx/triggers/12'));
        self::assertFalse($registry->isPublic('/settings/login'));
        self::assertFalse($registry->isPublic('/login/../settings/general'));
    }

    /** The scan is worthless if it finds no routes. Pin that it really read them. */
    public function testTheRouteScanActuallyFindsTheRoutingTable(): void
    {
        $routes = $this->registeredRoutes();

        self::assertGreaterThan(150, count($routes), 'Expected the real routing table (200+ routes).');

        $paths = array_column($routes, 'path');
        self::assertContains('/login', $paths);
        self::assertContains('/settings/security', $paths);
        self::assertContains('/ui/media', $paths);
    }

    private function isExpectedPublic(string $path): bool
    {
        foreach (array_keys(self::EXPECTED_PUBLIC) as $allowed) {
            if (str_ends_with($allowed, '/*')) {
                if (str_starts_with($path, substr($allowed, 0, -1))) {
                    return true;
                }
                continue;
            }

            if ($path === $allowed) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{method: string, path: string}> */
    private function registeredRoutes(): array
    {
        return RegisteredRoutes::all();
    }

    /**
     * The media manager's cover route was a fallback no page reached, because a row without a title has no
     * media manager title either, and its address named no version, so it is gone in both spellings.
     */
    public function testTheAppServesNoMediaCoverRouteOfItsOwn(): void
    {
        $covers = array_filter(array_column($this->registeredRoutes(), 'path'), static fn(string $path): bool => stripos($path, '/mediacover') === 0);

        self::assertSame([], array_values($covers));
        self::assertFileDoesNotExist(__DIR__ . '/../../../../src/Web/Controllers/MediaCoverController.php');
    }
    /**
     * THE ALLOWLIST IS PINNED ENTRY BY ENTRY, NOT MERELY SPOT-CHECKED.
     *
     * Every other test here asks whether a particular path is on the right side of the
     * gate. None of them notices an entry being ADDED. And an addition is how a public
     * route gets made: someone debugging a redirect loop drops a path in "temporarily",
     * the suite stays green, and the app has a new anonymous surface with nothing in the
     * diff that reads as a security change.
     *
     * Six entries, each with its reason written beside it in
     * {@see PublicRouteRegistry}. Changing this list means changing this test, which is
     * the review this file exists to force.
     */
    public function testTheAllowlistIsExactlyTheseEntries(): void
    {
        self::assertSame(
            ['/login', '/claim', '/api/health', '/migration-status', '/api/v1/openapi.json', '/ui/system/tray-activity'],
            PublicRouteRegistry::PUBLIC_PATHS,
        );
        self::assertSame(['/ui/system/memory/idle-release'], PublicRouteRegistry::TOKEN_PATHS);
        self::assertSame(['/hooks/'], PublicRouteRegistry::TOKEN_PREFIXES);
    }

}
