<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Platform\HostPlatform;
use App\Library\Watch\WatcherCapability;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The monitoring dialog and badge describe the selected host's capability. */
final class SettingsLibrariesMonitoringViewTest extends TestCase
{
    /** @return iterable<string, array{HostPlatform}> */
    public static function supportedHosts(): iterable
    {
        yield 'Linux' => [HostPlatform::Linux];
        yield 'Windows' => [HostPlatform::Windows];
    }

    #[DataProvider('supportedHosts')]
    public function testSupportedHostsKeepTheNoteClosedAndShowAnActiveBadge(HostPlatform $platform): void
    {
        $xpath = $this->render($platform, true);

        self::assertSame('Monitor for Changes', $xpath->evaluate('normalize-space(//label[input[@id="path-inotify-enabled"]])'));
        self::assertSame(1, $this->nodeCount($xpath, '//input[@id="path-inotify-enabled" and @name="inotify_enabled" and @checked and not(@disabled)]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="path-inotify-detail" and @hidden]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="path-inotify-detail"]//*[contains(@class, "callout--warning")]'));
        self::assertSame(
            'File changes under this path start a scan of the changed title folder.',
            $xpath->evaluate('string(//span[contains(@class, "badge") and normalize-space()="Live"]/@data-tooltip)'),
        );

        $note = $this->shareNote($xpath);
        if ($platform === HostPlatform::Linux) {
            self::assertSame('This path is on a network share, which does not report changes another machine makes. Keep a scheduled scan for it as well.', $note);
            return;
        }

        self::assertSame('This path is on a network share, which reports changes only when its server supports change notification. Keep a scheduled scan for it as well.', $note);
    }

    /** The dialog has no Scan This Path box, and its footer saves or saves and scans. */
    public function testTheFooterOffersSaveAndSaveAndScan(): void
    {
        $xpath = $this->render(HostPlatform::Linux, true);

        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="path-scan-after-save"]'));
        $labels = [];
        foreach ($xpath->query('//*[@id="path-modal"]//*[contains(@class, "modal-footer__actions")]/button') ?: [] as $button) {
            self::assertInstanceOf(\DOMElement::class, $button);
            $labels[] = trim($button->textContent);
        }
        self::assertSame(['Cancel', 'Save', 'Save and Scan'], $labels);
        self::assertSame(1, $this->nodeCount($xpath, '//button[@id="save-scan-path-btn" and @name="scan_after_save" and @value="1" and contains(@class, "btn--primary")]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="path-modal"]//*[contains(@class, "modal-footer")]/button[1][@id="path-modal-back" and @hidden]'));
    }

    /**
     * The button that returns from the title folder exceptions or the metadata fields to the form
     * carries the Back icon, so it reads Back, because Done would say the choices were saved.
     */
    public function testTheButtonThatReturnsToTheFormReadsBack(): void
    {
        $xpath = $this->render(HostPlatform::Linux, true);

        $labels = [];
        foreach ($xpath->query('//button[@id="path-modal-back"]') ?: [] as $button) {
            self::assertInstanceOf(\DOMElement::class, $button);
            $labels[] = trim($button->textContent);
        }
        self::assertSame(['Back'], $labels);
    }

    /** The Watch column says Live, Off, or that the limit leaves the path unwatched. */
    public function testTheWatchColumnNamesEachPathsState(): void
    {
        $xpath = $this->render(HostPlatform::Linux, true, null, [
            ['path' => '/media/movies', 'inotify_enabled' => true],
            ['path' => '/media/series', 'inotify_enabled' => true],
            ['path' => '/media/music', 'inotify_enabled' => false],
        ], [
            '/media/movies' => ['state' => 'watched', 'directories' => 120, 'complete' => true],
            '/media/series' => ['state' => 'limit', 'directories' => 9000, 'complete' => false],
        ]);

        $badges = [];
        foreach (iterator_to_array($xpath->query('//tr[contains(@class, "library-path-row")]') ?: []) as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);
            $badges[$row->getAttribute('data-path-path')] = $xpath->evaluate('normalize-space(td[contains(@class, "library-col-watch")]//span[contains(@class, "badge")])', $row);
        }

        self::assertSame(['/media/movies' => 'Live', '/media/series' => 'Limit reached', '/media/music' => 'Off'], $badges);
        self::assertSame('120 folders', $xpath->evaluate('string(//tr[@data-path-path="/media/movies"]/@data-path-watch-folders)'));
        self::assertSame('at least 9,000 folders', $xpath->evaluate('string(//tr[@data-path-path="/media/series"]/@data-path-watch-folders)'));
    }

    #[DataProvider('supportedHosts')]
    public function testUnsupportedHostsShowTheCapabilityReasonInTheNoticeAndBadge(HostPlatform $platform): void
    {
        $capability = $this->capability($platform, false);
        $xpath = $this->render($platform, false);
        $expected = 'Filesystem monitoring is inactive on this server: ' . $capability->unsupportedReason() . '.';

        self::assertSame($expected, $this->noticeText($xpath));
        self::assertSame($expected, $xpath->evaluate('string(//span[contains(@class, "badge") and normalize-space()="Inactive"]/@data-tooltip)'));
        self::assertSame(0, $this->nodeCount($xpath, '//input[@id="path-inotify-enabled"]/@disabled'));
        self::assertSame(1, $this->nodeCount($xpath, '//span[contains(@class, "badge--muted") and normalize-space()="Inactive"]'));

        if ($platform === HostPlatform::Windows) {
            self::assertStringNotContainsString('inotify', $expected);
            self::assertStringContainsString('php.ini', $expected);
        }
    }

    public function testAnUnsupportedPlatformShowsItsReasonWithoutAnotherHostsCaveats(): void
    {
        $xpath = $this->render(HostPlatform::Other, false, 'Tabularr cannot monitor folders for changes on BSD');

        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="path-inotify-detail" and not(@hidden)]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="path-inotify-detail"]//*[contains(@class, "callout--info") and not(@hidden)]'));
        $detail = $xpath->evaluate('normalize-space(//*[@id="path-inotify-detail"])');
        self::assertIsString($detail);
        self::assertStringContainsString('BSD', $detail);
    }

    public function testAMacNamesTheNetworkShareCaveat(): void
    {
        $xpath = $this->render(HostPlatform::MacOs, true, '');

        self::assertStringContainsString('does not report changes another machine makes', $this->shareNote($xpath));
    }

    public function testReasonsAreEscapedInTheNoticeAndBadge(): void
    {
        $reason = 'A <script> cannot load "watching".';
        $xpath = $this->render(HostPlatform::Windows, false, $reason);
        $expected = 'Filesystem monitoring is inactive on this server: ' . $reason;

        self::assertSame($expected, $this->noticeText($xpath));
        self::assertSame($expected, $xpath->evaluate('string(//span[contains(@class, "badge") and normalize-space()="Inactive"]/@data-tooltip)'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="path-inotify-detail"]//script'));
    }

    public function testAnAbsentReasonLeavesACompleteInactiveSentence(): void
    {
        $xpath = $this->render(HostPlatform::Windows, false, '');
        $expected = 'Filesystem monitoring is inactive on this server.';

        self::assertSame($expected, $this->noticeText($xpath));
        self::assertSame($expected, $xpath->evaluate('string(//span[contains(@class, "badge") and normalize-space()="Inactive"]/@data-tooltip)'));
    }

    private function capability(HostPlatform $platform, bool $supported): WatcherCapability
    {
        return new WatcherCapability(
            $platform,
            static fn(): bool => $supported,
            new HostPackageManager(HostDistribution::Debian, 'Debian'),
            static fn(): bool => $supported,
        );
    }

    /** The share note's sentence, with the callout's no-break spaces read as spaces. It stays hidden until validate-path marks a share. */
    private function shareNote(DOMXPath $xpath): string
    {
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="path-inotify-share-note" and @hidden]'));
        $text = $xpath->evaluate('normalize-space(//*[@id="path-inotify-share-note"]/span)');
        self::assertIsString($text);

        return str_replace("\u{00A0}", ' ', $text);
    }

    /** The warning's sentence, with the callout's no-break spaces read as spaces. */
    private function noticeText(DOMXPath $xpath): string
    {
        $text = $xpath->evaluate('normalize-space(//*[@id="path-inotify-detail"]//*[contains(@class, "callout--warning")]/span)');
        self::assertIsString($text);

        return str_replace("\u{00A0}", ' ', $text);
    }

    private function nodeCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    /**
     * Renders the whole page so its includes receive the same capability reason.
     *
     * @param list<array{path: string, inotify_enabled: bool}>|null $paths
     * @param array<string, array{state: string, directories: int, complete: bool}> $watchScope
     */
    private function render(HostPlatform $platform, bool $supported, ?string $reason = null, ?array $paths = null, array $watchScope = []): DOMXPath
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('pages/settings/libraries.php', [
            'libraries' => [[
                'config_key' => 'movies', 'name' => 'Movies',
                'paths' => $paths ?? [['path' => '/media/movies', 'inotify_enabled' => true]],
            ]],
            'watch_scope' => $watchScope,
            'watcherPlatform' => $platform,
            'inotify_supported' => $supported,
            'inotify_unsupported_reason' => $reason ?? $this->capability($platform, $supported)->unsupportedReason(),
        ]);
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
