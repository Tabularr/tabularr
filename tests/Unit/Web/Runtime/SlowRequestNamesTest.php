<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Runtime;

use App\Core\Diagnostics\WorkerActivity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Runtime\SlowRequestNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Web\RegisteredRoutes;

#[CoversClass(SlowRequestNames::class)]
final class SlowRequestNamesTest extends TestCase
{
    /** The Events row of a slow request can name it only when somebody gave its route a name. */
    public function testEveryRegisteredRouteHasAName(): void
    {
        $routes = RegisteredRoutes::all();
        self::assertGreaterThan(500, count($routes));

        $unnamed = [];
        foreach ($routes as $route) {
            if (!SlowRequestNames::knows($route['method'], self::address($route['path']))) {
                $unnamed[] = $route['method'] . ' ' . $route['path'];
            }
        }

        self::assertSame([], $unnamed, 'Give each route a name in SlowRequestNames, which the Events page shows when the request is slow.');
    }

    /** A key no route matches any more names nothing, and a misspelled one leaves its route to a broader key. */
    public function testEveryKeyNamesARegisteredRoute(): void
    {
        $routes = array_map(static fn(array $route): array => [$route['method'], preg_replace('/\\{[^}]+\\}/', '{}', $route['path'])], RegisteredRoutes::all());
        $unused = [];
        foreach (self::keys() as $key) {
            [$method, $path] = str_contains($key, ' ') ? explode(' ', $key, 2) : ['', $key];
            $below = str_ends_with($path, '/*');
            // A `{}` of the key is any part of a route, whether the route names the part or leaves it open.
            $pattern = '~^' . str_replace('\\{\\}', '[^/]+', preg_quote($below ? substr($path, 0, -2) : $path, '~')) . ($below ? '(/|$)' : '$') . '~';
            $named = array_any($routes, static fn(array $route): bool => ($method === '' || $route[0] === $method) && preg_match($pattern, (string) $route[1]) === 1);
            if (!$named) {
                $unused[] = $key;
            }
        }

        self::assertSame([], $unused);
    }

    public function testNoRouteIsListedTwice(): void
    {
        $keys = self::keys();

        self::assertSame([], array_keys(array_filter(array_count_values($keys), static fn(int $count): bool => $count > 1)));
    }

    /** A key as broad as these would name every route added later, and none of them by what it is. */
    public function testNoKeyNamesAWholePartOfTheApp(): void
    {
        self::assertSame([], array_values(array_intersect(self::keys(), ['/*', '/ui/*', '/partials/*', '/api/*', 'GET /settings/*', '/settings/*'])));
    }

    public function testAPageIsCalledByTheNameTheAppShows(): void
    {
        foreach (AppDestination::cases() as $page) {
            self::assertSame(
                NameMark::fromStars('The *' . $page->label() . '* page took longer than expected to respond.'),
                SlowRequestNames::sentence('GET', $page->value),
            );
        }
        foreach (SettingsDestination::cases() as $page) {
            if ($page === SettingsDestination::Index) {
                continue;
            }
            $name = array_find(SettingsPath::cases(), static fn(SettingsPath $path): bool => $path->name === $page->name);
            self::assertNotNull($name, $page->name);
            self::assertSame(
                NameMark::fromStars('The *' . $name->page() . '* page of *Settings* took longer than expected to respond.'),
                SlowRequestNames::sentence('GET', '/settings/' . $page->value),
            );
        }
        self::assertSame(NameMark::fromStars('The *Media Table* took longer than expected to respond.'), SlowRequestNames::sentence('GET', '/media'));
    }

    #[DataProvider('requestsOfAPage')]
    public function testARequestOfAPageSaysWhatItWasDoing(string $method, string $path, string $sentence): void
    {
        self::assertSame(NameMark::fromStars($sentence), SlowRequestNames::sentence($method, $path));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function requestsOfAPage(): iterable
    {
        yield 'a search' => ['GET', '/ui/media/search', 'Searching the library took longer than expected.'];
        yield 'a part of the media table' => ['GET', '/ui/media/rows', 'The *Media Table* took longer than expected to respond.'];
        yield 'one row of it' => ['GET', '/ui/media/rows/812', 'The *Media Table* took longer than expected to respond.'];
        yield 'the player that starts' => ['GET', '/ui/files/12/hls/0/probe', 'Starting the video player took longer than expected.'];
        yield 'a part of a video' => ['GET', '/ui/files/12/hls/0/seg_00004.ts', 'Loading the next part of a video in the player took longer than expected.'];
        yield 'a poster' => ['GET', '/media/44/artwork', 'Loading a poster took longer than expected.'];
        yield 'a save in Settings' => ['POST', '/settings/general/save', 'Saving a change in *Settings* took longer than expected.'];
        yield 'a connection test' => ['POST', '/settings/connections/test', 'Testing a connection took longer than expected.'];
        yield 'a delete in Settings' => ['POST', '/settings/connections/delete', 'Deleting a connection took longer than expected.'];
        yield 'another delete in Settings' => ['DELETE', '/ui/settings/extension-groups/audio', 'Making a change in *Settings* took longer than expected.'];
        yield 'showing a secret' => ['POST', '/ui/settings/notifications/4/reveal', 'Showing a secret of a notification took longer than expected.'];
        yield 'a delete among the saved paths' => ['POST', '/partials/path-lists/favorites/delete', 'Changing the saved paths took longer than expected.'];
        yield 'the saved paths' => ['GET', '/partials/path-lists/favorites', 'Reading the saved paths took longer than expected.'];
        yield 'a button that only starts a task' => ['POST', '/partials/settings/backup-create', 'Starting to create a backup took longer than expected.'];
        yield 'the button of a notice, which waits for its answer' => ['POST', '/ui/tasks/live-notices/nfo-schedule', 'Adding a schedule took longer than expected.'];
        yield 'the Save of Setup, which waits until the step is marked' => ['POST', '/setup/libraries/saved', 'Saving a step of *Setup* took longer than expected.'];
        yield 'signing in, not its page' => ['POST', '/login', 'Signing in took longer than expected.'];
        yield 'a HEAD request, as a GET' => ['HEAD', '/staged', 'The *Staged Files* page took longer than expected to respond.'];
        yield 'an address no route serves' => ['GET', '/no-such-page', 'Answering an address that Tabularr does not have took longer than expected.'];
    }

    /** A delete, a removal, and a read are never called a save, whatever broader key they fall under. */
    public function testNoDeleteAndNoReadIsCalledASave(): void
    {
        $wrong = [];
        foreach (RegisteredRoutes::all() as $route) {
            $sentence = (string) SlowRequestNames::sentence($route['method'], self::address($route['path']));
            $deletes = $route['method'] === 'DELETE' || preg_match('~/(delete|remove|discard|revoke|clear)$~', $route['path']) === 1;
            if (($deletes && preg_match('/^(Saving|Reading|Opening|Uploading)\b/', $sentence) === 1)
                || ($route['method'] === 'GET' && preg_match('/^(Saving|Changing|Deleting|Removing)\b/', $sentence) === 1)) {
                $wrong[] = $route['method'] . ' ' . $route['path'] . ': ' . $sentence;
            }
        }

        self::assertSame([], $wrong);
    }

    /** Two files, or two searches, are one row that counts up, so no sentence holds what the address names. */
    public function testTwoAddressesOfOneRouteSayTheSame(): void
    {
        self::assertSame(SlowRequestNames::sentence('GET', '/ui/media/1/detail'), SlowRequestNames::sentence('GET', '/ui/media/99/detail'));
    }

    #[DataProvider('requestsNobodyWaitsFor')]
    public function testARequestNobodyWaitsForHasNoRow(string $method, string $path): void
    {
        self::assertTrue(SlowRequestNames::knows($method, $path));
        self::assertNull(SlowRequestNames::sentence($method, $path));
    }

    /** @return iterable<string, array{string, string}> */
    public static function requestsNobodyWaitsFor(): iterable
    {
        yield 'the stop a closed player leaves behind' => ['POST', '/ui/files/812/hls/0/stop'];
        yield 'the stop of a staged file' => ['POST', '/ui/staged/3/outputs/0/hls/0/stop'];
        yield 'the stop of a copy in the trash' => ['POST', '/ui/trash-copies/3/hls/0/stop'];
        yield 'a player that says it still plays' => ['POST', '/ui/files/812/hls/0/alive'];
        yield 'the memory release of the background runner' => ['POST', WorkerActivity::RELEASE_PROBE_PATH];
        yield 'the question of the Windows tray' => ['GET', '/ui/system/tray-activity'];
        yield 'a program that watches whether Tabularr runs' => ['GET', '/api/health'];
    }

    /** The button a person presses to release memory is waited for, unlike the runner's own release. */
    public function testTheMemoryReleaseAPersonPressesHasARow(): void
    {
        self::assertSame('Releasing memory took longer than expected.', SlowRequestNames::sentence('POST', '/ui/system/memory/release'));
    }

    private static function address(string $route): string
    {
        return (string) preg_replace('/\\{[^}]+\\}/', '7', $route);
    }

    /** @return list<string> */
    private static function keys(): array
    {
        $class = new ReflectionClass(SlowRequestNames::class);
        $pages = $class->getConstant('PAGES');
        $actions = $class->getConstant('ACTIONS');
        $nobody = $class->getConstant('NOBODY_WAITS');
        self::assertIsArray($pages);
        self::assertIsArray($actions);
        self::assertIsArray($nobody);

        return array_values(array_filter([...array_keys($pages), ...array_keys($actions), ...$nobody], is_string(...)));
    }
}
