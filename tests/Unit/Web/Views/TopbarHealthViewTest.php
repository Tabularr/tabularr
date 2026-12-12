<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The topbar badge always occupies #topbar-health so an OOB swap from Status
 * has a node to replace, whether the install is healthy or not.
 */
final class TopbarHealthViewTest extends TestCase
{
    public function testHealthyStateRendersAHiddenPlaceholder(): void
    {
        $xpath = $this->xpath($this->render([]));

        self::assertSame(1, $this->queryCount($xpath, '//span[@id="topbar-health"][@hidden]'));
        self::assertSame(0, $this->queryCount($xpath, '//a[@id="topbar-health"]'));
        self::assertSame('', $xpath->evaluate('string(//span[@id="topbar-health"]/@hx-swap-oob)'));
    }

    public function testHealthyOobAddsTheSwapAttribute(): void
    {
        $xpath = $this->xpath($this->render([], true));

        self::assertSame('true', $xpath->evaluate('string(//span[@id="topbar-health"]/@hx-swap-oob)'));
    }

    public function testIssuesRenderAWarningBadgeWithCountAndTitle(): void
    {
        $xpath = $this->xpath($this->render([
            new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg was not found', 'msg'),
        ]));

        self::assertSame(1, $this->queryCount($xpath, '//a[@id="topbar-health"][contains(@class, "topbar-health--warning")]'));
        self::assertSame('1', $xpath->evaluate('string(//a[@id="topbar-health"]//span[contains(@class, "topbar-health-count")])'));
        self::assertSame('FFmpeg was not found', $xpath->evaluate('string(//a[@id="topbar-health"]/@data-tooltip)'));
        self::assertSame('/settings/status#health', $xpath->evaluate('string(//a[@id="topbar-health"]/@href)'));
    }

    public function testAnErrorIsTheWorstSeverityTheBadgeWears(): void
    {
        $xpath = $this->xpath($this->render([
            new HealthIssue('boot.errors', HealthSeverity::Error, 'Boot failed', 'msg'),
            new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg was not found', 'msg'),
        ]));

        self::assertSame(1, $this->queryCount($xpath, '//a[@id="topbar-health"][contains(@class, "topbar-health--error")]'));
        self::assertSame('2', $xpath->evaluate('string(//a[@id="topbar-health"]//span[contains(@class, "topbar-health-count")])'));
        $title = $xpath->evaluate('string(//a[@id="topbar-health"]/@data-tooltip)');
        self::assertIsString($title);
        self::assertStringContainsString('2 problems found', $title);
    }

    /**
     * A reminder, such as no password set, is no problem: the badge counts it apart in a calm tone
     * and its words call it a reminder, so a new install shows no problem it does not have.
     */
    public function testAReminderAloneIsCountedAsAReminderInACalmBadge(): void
    {
        $xpath = $this->xpath($this->render([
            new HealthIssue('security.authentication_off', HealthSeverity::Reminder, 'No password is set', 'msg'),
        ]));

        self::assertSame(1, $this->queryCount($xpath, '//a[@id="topbar-health"][contains(@class, "topbar-health--reminder")]'));
        self::assertSame(0, $this->queryCount($xpath, '//a[@id="topbar-health"][contains(@class, "topbar-health--warning")]'));
        self::assertSame('1', $xpath->evaluate('string(//a[@id="topbar-health"]//span[contains(@class, "topbar-health-count")])'));
        self::assertSame('Reminder: No password is set', $xpath->evaluate('string(//a[@id="topbar-health"]/@data-tooltip)'));
        $spoken = $xpath->evaluate('string(//a[@id="topbar-health"]//span[contains(@class, "sr-only")])');
        self::assertIsString($spoken);
        self::assertStringStartsWith('Reminder. Open Settings', trim($spoken));
    }

    public function testRemindersBesideProblemsAreNotCountedAsProblems(): void
    {
        $xpath = $this->xpath($this->render([
            new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg was not found', 'msg'),
            new HealthIssue('library.missing_roots', HealthSeverity::Warning, 'A library folder is missing', 'msg'),
            new HealthIssue('security.authentication_off', HealthSeverity::Reminder, 'No password is set', 'msg'),
        ]));

        self::assertSame(1, $this->queryCount($xpath, '//a[@id="topbar-health"][contains(@class, "topbar-health--warning")]'));
        self::assertSame('2', $xpath->evaluate('string(//a[@id="topbar-health"]//span[contains(@class, "topbar-health-count")])'));
        $title = $xpath->evaluate('string(//a[@id="topbar-health"]/@data-tooltip)');
        self::assertIsString($title);
        self::assertStringStartsWith('2 problems found and 1 reminder. See Settings', $title);
    }

    /**
     * Claims audit 2026-12-12, finding 6: a check that could not read what it looks at found no
     * problem, but nothing was found to be fine either, so the badge stays on screen in a muted gray.
     */
    public function testACheckThatCouldNotRunKeepsAMutedBadge(): void
    {
        $notChecked = HealthIssue::notChecked('connections.unavailable', 'Could not check the connections', 'the record', 'a connection stopped answering');
        $xpath = $this->xpath($this->render([$notChecked]));

        self::assertSame(1, $this->queryCount($xpath, '//a[@id="topbar-health"][contains(@class, "topbar-health--not-checked")]'));
        self::assertSame('1', $xpath->evaluate('string(//a[@id="topbar-health"]//span[contains(@class, "topbar-health-count")])'));
        self::assertSame('Could not check the connections', $xpath->evaluate('string(//a[@id="topbar-health"]/@data-tooltip)'));
        $spoken = $xpath->evaluate('string(//a[@id="topbar-health"]//span[contains(@class, "sr-only")])');
        self::assertIsString($spoken);
        self::assertStringStartsWith('Something not checked. Open Settings', trim($spoken));

        $beside = $this->xpath($this->render([
            new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg was not found', 'msg'),
            $notChecked,
            new HealthIssue('security.authentication_off', HealthSeverity::Reminder, 'No password is set', 'msg'),
        ]));
        self::assertSame('1', $beside->evaluate('string(//a[@id="topbar-health"]//span[contains(@class, "topbar-health-count")])'));
        $title = $beside->evaluate('string(//a[@id="topbar-health"]/@data-tooltip)');
        self::assertIsString($title);
        self::assertStringStartsWith('1 problem found and 1 reminder and 1 thing not checked. See Settings', $title);
    }

    public function testOobBadgeKeepsTheSwapAttributeWhenIssuesRemain(): void
    {
        $xpath = $this->xpath($this->render([
            new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg was not found', 'msg'),
        ], true));

        self::assertSame('true', $xpath->evaluate('string(//a[@id="topbar-health"]/@hx-swap-oob)'));
    }

    /** @param list<HealthIssue> $issues */
    private function render(array $issues, bool $oob = false): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('partials/topbar-health.php', [
                'healthIssues' => $issues,
                'oob'          => $oob,
            ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function queryCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }
}
