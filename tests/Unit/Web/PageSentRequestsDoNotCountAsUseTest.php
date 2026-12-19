<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Core\Diagnostics\WebTierActivityStamp;
use App\Core\Diagnostics\WorkerActivity;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A request an open page sends by itself, such as a live update's refresh of the task activity
 * or a timer's request for the library figures, moves neither the web tier's activity stamp nor
 * the serving worker's idle clock, so a tab left open while a task runs no longer keeps every web
 * worker from its idle release. A person's page load and a person's action move both.
 *
 * The decision is exercised for real on the requests a browser sends. The kernel line that reads
 * it is pinned by reading the kernel, as {@see \Tests\Unit\Web\Security\KernelMercureCookieTest}
 * does, because a real dispatch boots the container, the background runner, and a database.
 */
final class PageSentRequestsDoNotCountAsUseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    /** A live update's refresh and a timer's request leave the stamp and the worker's clock alone. */
    public function testARequestThePageSentByItselfMovesNeitherTheStampNorTheWorkersClock(): void
    {
        [$stamp, $worker] = $this->idleTier();

        $this->serve(new Request('GET', '/partials/scan-activity', [], ['HX-Request' => 'true', WorkerActivity::SENT_BY_PAGE_HEADER => '1']), $stamp, $worker);
        $this->serve(new Request('GET', '/partials/library-stats', [], ['HX-Request' => 'true', 'X-Tabularr-Sent-By-Page' => '1']), $stamp, $worker);

        self::assertNull($stamp->lastActivityAt(), 'A refresh nobody started is not use of the app.');
        self::assertEqualsWithDelta(1800.0, $worker->idleSeconds(), 0.001, 'The worker stays as idle as it was.');
        self::assertTrue($worker->hasReleasedSinceLastRequest(), 'The worker keeps nothing new to give back.');
    }

    /** Opening a page, and a click that sends an action, move both. */
    public function testAPersonsPageLoadAndActionMoveTheStampAndTheWorkersClock(): void
    {
        [$stamp, $worker] = $this->idleTier();
        $this->serve(new Request('GET', '/settings/status'), $stamp, $worker);

        self::assertNotNull($stamp->lastActivityAt());
        self::assertEqualsWithDelta(0.0, $worker->idleSeconds(), 0.001);

        [$stamp, $worker] = $this->idleTier();
        $this->serve(new Request('POST', '/ui/tasks/launch', [], ['HX-Request' => 'true']), $stamp, $worker);

        self::assertNotNull($stamp->lastActivityAt());
        self::assertFalse($worker->hasReleasedSinceLastRequest());
    }

    /**
     * A picture a page loads, such as a title's fanart in a row the live update drew again, is part
     * of that page and cannot carry the page's mark, so it is not use. On a Debian 13 guest the
     * fanart a refreshed Media Table asked for moved the stamp with nobody at the tab. Every browser
     * asks for an image with an Accept header that begins with `image/`, while the same address
     * opened as a page asks for HTML and counts.
     */
    public function testAPictureThePageLoadsIsNotUseAndTheSameAddressOpenedAsAPageIs(): void
    {
        $pictures = [
            'Chrome and Edge' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
            'Firefox'         => 'image/avif,image/webp,image/png,image/svg+xml,image/*;q=0.8,*/*;q=0.5',
            'Safari'          => 'image/webp,image/avif,image/jxl,image/heic,image/heic-sequence,video/*;q=0.8,image/png,image/svg+xml,image/*;q=0.8,*/*;q=0.5',
        ];
        foreach ($pictures as $browser => $accept) {
            [$stamp, $worker] = $this->idleTier();
            $this->serve(new Request('GET', '/media/28615/artwork', ['type' => 'fanart'], ['Accept' => $accept]), $stamp, $worker);

            self::assertNull($stamp->lastActivityAt(), $browser . ' loading a picture is not use.');
            self::assertTrue($worker->hasReleasedSinceLastRequest(), $browser . ' loading a picture leaves the worker released.');
        }

        [$stamp, $worker] = $this->idleTier();
        $this->serve(new Request('GET', '/media/28615/artwork', ['type' => 'fanart'], ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8']), $stamp, $worker);
        self::assertNotNull($stamp->lastActivityAt(), 'The picture opened in a tab of its own is a person opening it.');

        [$stamp, $worker] = $this->idleTier();
        $this->serve(new Request('GET', '/media/28615/stream', [], ['Accept' => '*/*', 'Range' => 'bytes=0-']), $stamp, $worker);
        self::assertNotNull($stamp->lastActivityAt(), 'A playing video is use.');
    }

    /** An empty header is no mark, because only the page's own `1` says nobody started it. */
    public function testAnEmptyMarkCountsAsUse(): void
    {
        self::assertTrue(WorkerActivity::countsAsActivity('/media', '', null));
        self::assertFalse(WorkerActivity::countsAsActivity('/media', '1', null));
    }

    /**
     * The kernel hands the request's header to the decision before it stamps either clock, and
     * stamps both only when the decision says the request counts.
     */
    public function testTheKernelReadsTheMarkBeforeItStampsEitherClock(): void
    {
        $kernel = (string) file_get_contents(self::ROOT . '/src/Web/WebKernel.php');

        self::assertMatchesRegularExpression(
            '/if \(\\\\App\\\\Core\\\\Diagnostics\\\\WorkerActivity::countsAsActivity\(\s*\$request->getPath\(\),\s*'
            . '\$request->getHeader\(\\\\App\\\\Core\\\\Diagnostics\\\\WorkerActivity::SENT_BY_PAGE_HEADER\),\s*'
            . '\$request->getHeader\(\'Accept\'\),\s*\)\) \{\s*'
            . '\$this->resolve\(\$container, \\\\App\\\\Core\\\\Diagnostics\\\\WorkerActivity::class\)->stampRequest\(\);\s*'
            . '\$this->resolve\(\$container, \\\\App\\\\Core\\\\Diagnostics\\\\WebTierActivityStamp::class\)->stamp\(\);\s*\}/',
            $kernel,
        );
        self::assertSame(1, substr_count($kernel, '->stampRequest()'), 'No other line stamps the worker.');
    }

    /**
     * A person who types a long text into a dialog's form, or watches a video the browser has
     * already loaded, sends nothing for minutes, so the page sends a presence note once a minute
     * while the person acts. The note moves both clocks as any request of a person's does.
     */
    public function testThePresenceNoteMovesTheStampAndTheWorkersClock(): void
    {
        [$stamp, $worker] = $this->idleTier();
        $this->serve(new Request('GET', WorkerActivity::PRESENCE_PATH, [], ['Accept' => '*/*']), $stamp, $worker);

        self::assertNotNull($stamp->lastActivityAt());
        self::assertFalse($worker->hasReleasedSinceLastRequest());
    }

    /**
     * The page sends its note to the path the server answers, and the server answers it with a
     * GET that does nothing else, so a note costs one empty answer.
     */
    public function testThePageSendsItsPresenceNoteToTheRouteTheServerAnswers(): void
    {
        $module = (string) file_get_contents(self::ROOT . '/web/assets/js/app/page-sent-requests.js');
        self::assertStringContainsString('export const PRESENCE_PATH = "' . WorkerActivity::PRESENCE_PATH . '";', $module);

        $routes = (string) file_get_contents(self::ROOT . '/src/Web/Routing/SystemRoutes.php');
        self::assertStringContainsString(
            "\$router->get(WorkerActivity::PRESENCE_PATH, fn(Request \$r): Response => new Response('', 204, ['Cache-Control' => 'no-store']));",
            $routes,
        );
    }

    /** The page sets the header the server reads, by the same name. */
    public function testThePageSetsTheHeaderTheServerReads(): void
    {
        $module = (string) file_get_contents(self::ROOT . '/web/assets/js/app/page-sent-requests.js');

        self::assertStringContainsString(
            'export const PAGE_SENT_HEADER = "' . WorkerActivity::SENT_BY_PAGE_HEADER . '";',
            $module,
        );
    }

    /**
     * A tier that nobody has used, whose one worker has been idle for half an hour and has
     * already released.
     *
     * @return array{WebTierActivityStamp, WorkerActivity, SettableMonotonicClock}
     */
    private function idleTier(): array
    {
        $clock = new SettableMonotonicClock();
        $worker = new WorkerActivity($clock);
        $clock->advance(1800.0);

        return [new WebTierActivityStamp($this->createTemporaryDirectory('page-sent') . '/' . WebTierActivityStamp::FILE_NAME, $clock), $worker, $clock];
    }

    /** What the kernel does with a request past the guard, as the pinned line above does it. */
    private function serve(Request $request, WebTierActivityStamp $stamp, WorkerActivity $worker): void
    {
        if (WorkerActivity::countsAsActivity($request->getPath(), $request->getHeader(WorkerActivity::SENT_BY_PAGE_HEADER), $request->getHeader('Accept'))) {
            $worker->stampRequest();
            $stamp->stamp();
        }
    }
}
