<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure;

use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MercureSettingsTest extends TestCase
{
    public function testConstructAndReadProperties(): void
    {
        $settings = new MercureSettings(
            hubUrl      : 'http://127.0.0.1:3000/.well-known/mercure',
            jwt         : null,
            publisherKey: 'my-secret',
            enabled     : true,
        );

        self::assertSame('http://127.0.0.1:3000/.well-known/mercure', $settings->hubUrl);
        self::assertNull($settings->jwt);
        self::assertSame('my-secret', $settings->publisherKey);
        self::assertTrue($settings->enabled);
    }

    public function testConstructWithJwtAndNoPublisherKey(): void
    {
        $settings = new MercureSettings(
            hubUrl      : 'https://example.com/hub',
            jwt         : 'eyJhbGciOi...',
            publisherKey: null,
            enabled     : true,
        );

        self::assertSame('eyJhbGciOi...', $settings->jwt);
        self::assertNull($settings->publisherKey);
    }

    public function testDisabled(): void
    {
        $settings = new MercureSettings(
            hubUrl      : 'http://localhost:3000/hub',
            jwt         : null,
            publisherKey: null,
            enabled     : false,
        );

        self::assertFalse($settings->enabled);
    }

    //
    // isLoopbackHub()
    //

    public function testIsLoopbackHubWithLocalhost(): void
    {
        $settings = new MercureSettings('http://localhost:3000/hub', null, null, true);
        self::assertTrue($settings->isLoopbackHub());
    }

    public function testIsLoopbackHubWithIpv4Loopback(): void
    {
        $settings = new MercureSettings('http://127.0.0.1:3000/hub', null, null, true);
        self::assertTrue($settings->isLoopbackHub());
    }

    /**
     * `http://[::1]:3000/hub` is the only RFC-3986-legal way to write an IPv6 loopback
     * URL, and parse_url hands back the host WITH its brackets. `[::1]`, never `::1`.
     * Every copy of this check compared against the bare literal, so the correct
     * spelling was the one spelling none of them recognized.
     *
     * This test previously asserted false and called it "the current behavior". It was
     * describing the bug rather than the contract: the caller is deciding whether to
     * bypass the proxy for a hub that is unambiguously on this machine.
     */
    public function testIsLoopbackHubWithBracketedIpv6Loopback(): void
    {
        $settings = new MercureSettings('http://[::1]:3000/hub', null, null, true);
        self::assertTrue($settings->isLoopbackHub());
    }

    /** A non-loopback IPv6 host must still be treated as remote. */
    public function testIsNotLoopbackHubWithABracketedRoutableIpv6Address(): void
    {
        $settings = new MercureSettings('http://[2001:db8::1]:3000/hub', null, null, true);
        self::assertFalse($settings->isLoopbackHub());
    }

    /**
     * A hostname that merely starts with "127." is not an address. The old check was a
     * `str_starts_with($host, '127.')` prefix test, so `127.example.com`. A perfectly
     * ordinary registrable domain. Was classified as loopback, which would have handed
     * a remote browser a relative subscribe path pointing at its own machine.
     */
    public function testAHostnameBeginningWith127IsNotLoopback(): void
    {
        $settings = new MercureSettings('http://127.example.com:3000/hub', null, null, true);
        self::assertFalse($settings->isLoopbackHub());
    }

    public function testIsLoopbackHubWith127Prefix(): void
    {
        $settings = new MercureSettings('http://127.0.0.99:8080/hub', null, null, true);
        self::assertTrue($settings->isLoopbackHub());
    }

    public function testIsNotLoopbackHubWithExternalHost(): void
    {
        $settings = new MercureSettings('https://mercure.example.com/hub', null, null, true);
        self::assertFalse($settings->isLoopbackHub());
    }

    public function testIsNotLoopbackHubWithInternalIp(): void
    {
        $settings = new MercureSettings('http://192.168.1.1:3000/hub', null, null, true);
        self::assertFalse($settings->isLoopbackHub());
    }

    public function testIsLoopbackHubCaseInsensitive(): void
    {
        $settings = new MercureSettings('http://LocalHost:3000/hub', null, null, true);
        self::assertTrue($settings->isLoopbackHub());
    }

    public function testSubscribeUrlEmptyBaseUsesDefaultPathWithTopics(): void
    {
        $settings = new MercureSettings('', null, null, true);
        self::assertSame(
            '/.well-known/mercure?match=%2Ftasks&match=%2Fmem',
            $settings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        );
    }

    public function testSubscribeUrlLoopbackBaseCollapsesToRelativePath(): void
    {
        // A loopback subscribe base must never be handed to a remote browser. Collapse to path.
        $settings = new MercureSettings('', null, null, true, 'http://127.0.0.1:7676/.well-known/mercure');
        self::assertSame('/.well-known/mercure?match=%2Ftasks', $settings->subscribeUrl([MercureTopics::tasks()]));
    }

    public function testSubscribeUrlNonLoopbackBaseIsKeptAbsolute(): void
    {
        $settings = new MercureSettings('', null, null, true, 'https://mercure.example.com/.well-known/mercure');
        self::assertSame(
            'https://mercure.example.com/.well-known/mercure?match=%2Ftasks',
            $settings->subscribeUrl([MercureTopics::tasks()]),
        );
    }

    public function testSubscribeUrlSkipsBlankTopics(): void
    {
        $settings = new MercureSettings('', null, null, true, '/.well-known/mercure');
        self::assertSame('/.well-known/mercure?match=%2Ftasks', $settings->subscribeUrl(['', ' ', MercureTopics::tasks()]));
    }

    /**
     * The costliest consequence of the bracketed-IPv6 gap, and the reason it is worth
     * fixing rather than documenting.
     *
     * This URL is what the server embeds in the page for the browser's EventSource. A
     * loopback base is collapsed to a same-origin path precisely because a remote
     * browser resolving `[::1]` would connect to ITS OWN machine, where nothing is
     * listening. Live updates would then be silently dead for every user except the
     * operator sitting at the server console, who sees it work perfectly. That
     * asymmetry is close to unattributable from a bug report.
     */
    public function testSubscribeUrlCollapsesABracketedIpv6LoopbackBase(): void
    {
        $settings = new MercureSettings('', null, null, true, 'http://[::1]:7676/.well-known/mercure');
        self::assertSame('/.well-known/mercure?match=%2Ftasks', $settings->subscribeUrl([MercureTopics::tasks()]));
    }

    /**
     * The control for the test above: a remote base is still handed over
     * whole. Without this, an implementation that collapsed everything would pass.
     */
    public function testSubscribeUrlKeepsARoutableIpv6BaseAbsolute(): void
    {
        $settings = new MercureSettings('', null, null, true, 'http://[2001:db8::1]:7676/.well-known/mercure');
        self::assertSame(
            'http://[2001:db8::1]:7676/.well-known/mercure?match=%2Ftasks',
            $settings->subscribeUrl([MercureTopics::tasks()]),
        );
    }

    /**
     * `subscribeUrl()` answers the same question as `isLoopbackHub()` but about a
     * different URL, which is why it carried its own inline copy of the check rather
     * than calling the method next to it. Both now route through one authority, and
     * this pins that they cannot disagree. A base and a hub on the same host must be
     * classified the same way.
     *
     * @param string $host a URL host, written the way a user would configure it
     */
    #[DataProvider('hostsAndWhetherTheyAreLoopback')]
    public function testTheHubCheckAndTheSubscribeCheckAgree(string $host, bool $isLoopback): void
    {
        $url = 'http://' . $host . ':7676/.well-known/mercure';

        $hubSaysLoopback = (new MercureSettings($url, null, null, true))->isLoopbackHub();
        // subscribeUrl() collapses to a bare path exactly when it considers the base loopback.
        $subscribeSaysLoopback = (new MercureSettings('', null, null, true, $url))->subscribeUrl() === '/.well-known/mercure';

        self::assertSame($isLoopback, $hubSaysLoopback, 'isLoopbackHub() disagrees for ' . $host);
        self::assertSame($isLoopback, $subscribeSaysLoopback, 'subscribeUrl() disagrees for ' . $host);
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function hostsAndWhetherTheyAreLoopback(): iterable
    {
        yield 'localhost'              => ['localhost', true];
        yield 'mixed-case localhost'   => ['LocalHost', true];
        yield 'ipv4 loopback'          => ['127.0.0.1', true];
        yield 'elsewhere in 127/8'     => ['127.0.0.99', true];
        yield 'bracketed ipv6 loopback' => ['[::1]', true];
        yield 'lan address'            => ['192.168.1.1', false];
        yield 'public hostname'        => ['mercure.example.com', false];
        yield 'hostname starting 127.' => ['127.example.com', false];
        yield 'routable ipv6'          => ['[2001:db8::1]', false];
    }
    /**
     * The presence API is `<hub>/subscriptions`, and a hub URL that ends in a slash is
     * the ordinary way to write one. Without the `rtrim()` it becomes
     * `…/mercure//subscriptions`, which the hub answers with a 404. Read by
     * {@see \App\Realtime\Mercure\Presence\MercurePresenceClient} as "presence unknown"
     * and by the fail-closed policies as "suppress", so badges stop updating and the
     * only symptom is a real-time feature quietly doing nothing.
     *
     * Kills `MercureSettings.php:70:UnwrapRtrim`.
     */
    public function testTheSubscriptionsUrlToleratesATrailingSlashOnTheHubUrl(): void
    {
        $withSlash = new MercureSettings('http://127.0.0.1:7676/.well-known/mercure/', null, 'k', true);
        $without = new MercureSettings('http://127.0.0.1:7676/.well-known/mercure', null, 'k', true);

        self::assertSame('http://127.0.0.1:7676/.well-known/mercure/subscriptions', $withSlash->subscriptionsApiUrl());
        self::assertSame($without->subscriptionsApiUrl(), $withSlash->subscriptionsApiUrl());
    }

    /**
     * A subscribe base that carries its own query string keeps it, and the topics are
     * appended to it rather than replacing it. Three separate mutants say otherwise.
     * The `!== ''` test, its two negated forms, and the empty-query ternary, and each
     * of them silently drops whatever the operator put in that URL (a hub that wants an
     * `?apikey=` is the real case).
     *
     * Kills `MercureSettings.php:99:NotIdentical`, `:99` both negation mutants and
     * `:111:Ternary`.
     */
    public function testAQueryOnTheSubscribeBaseSurvivesAlongsideTheTopics(): void
    {
        $settings = new MercureSettings('', null, null, true, 'https://mercure.example.com/hub?apikey=abc');

        $topic = MercureTopics::task(1);

        self::assertSame(
            'https://mercure.example.com/hub?apikey=abc&match=' . rawurlencode($topic),
            $settings->subscribeUrl([$topic]),
        );
    }

    /**
     * A LOOPBACK subscribe base collapses to its own path, not to the default one.
     * {@see testSubscribeUrlLoopbackBaseCollapsesToRelativePath()} uses a base whose
     * path already IS `/.well-known/mercure`, so replacing the parsed path with the
     * default constant changes nothing there. A deployment that serves the hub at
     * `/hub` would be handed a path that 404s.
     *
     * Kills `MercureSettings.php:104:Coalesce`, `:104:Ternary` and `:105:Identical`.
     */
    public function testALoopbackBaseCollapsesToItsOwnPathNotTheDefaultOne(): void
    {
        $settings = new MercureSettings('', null, null, true, 'http://127.0.0.1:7676/hub');

        self::assertSame('/hub', $settings->subscribeUrl());
        self::assertSame(
            '/hub?match=' . rawurlencode(MercureTopics::tasks()),
            $settings->subscribeUrl([MercureTopics::tasks()]),
        );
    }

    /**
     * A configured value that is nothing but whitespace is no value. Without the trim
     * the base becomes a path of spaces and every EventSource points at it.
     *
     * Kills `MercureSettings.php:92:UnwrapTrim`.
     */
    public function testAWhitespaceOnlySubscribeBaseFallsBackToTheDefaultPath(): void
    {
        $settings = new MercureSettings('', null, null, true, "  \t ");

        self::assertSame('/.well-known/mercure', $settings->subscribeUrl());
    }

}
