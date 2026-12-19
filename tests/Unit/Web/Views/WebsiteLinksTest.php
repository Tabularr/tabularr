<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\AppVersion;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The app's links to its website: the Help page, the system menu and the update card.
 *
 * Each one opens in a new tab, which a browser shows as a tab and the desktop window hands
 * to the user's own browser. Each reads its address from {@see AppVersion}.
 */
final class WebsiteLinksTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
    }

    public function testTheHelpPageLinksTheWebsiteTheReleaseNotesAndFeedback(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/help/index.php', [
            'index'       => null,
            'hits'        => [],
            'query'       => '',
            'missingHtml' => '',
        ]));

        $this->assertOpensOutside($this->element($xpath, '//section[@id="help-online"]//a[@href="' . AppVersion::WEBSITE . '"]'));
        $this->assertOpensOutside($this->element($xpath, '//section[@id="help-online"]//a[@href="' . AppVersion::CHANGELOG_URL . '"]'));
        $labels = [];
        foreach ($xpath->query('//section[@id="help-online"]//div[@class="settings-row-key"]/strong') ?: [] as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $labels[] = trim($node->textContent);
        }
        self::assertSame(['Website', 'Release Notes', 'Feedback'], $labels);

        $feedback = $this->element($xpath, '//section[@id="help-online"]//a[starts-with(@href, "' . AppVersion::FEEDBACK_URL . '#version=")]');
        $this->assertOpensOutside($feedback);
        self::assertSame('Send Feedback', trim($feedback->textContent));
    }

    public function testTheSystemMenuLinksTheWebsiteWithOrWithoutASupervisor(): void
    {
        $xpath = $this->xpath($this->renderLayout());

        $link = $this->element($xpath, '//*[@id="system-menu-panel"]//a[@href="' . AppVersion::WEBSITE . '"]');
        $this->assertOpensOutside($link);
        self::assertStringContainsString('system-menu-item', $link->getAttribute('class'));
        self::assertSame('menuitem', $link->getAttribute('role'));
        self::assertSame('Website', trim($link->textContent));

        $help = $this->element($xpath, '//*[@id="system-menu-panel"]//a[@href="/help"]');
        self::assertFalse($help->hasAttribute('target'), 'Help is a page of the app.');
        self::assertSame('menuitem', $help->getAttribute('role'));
        self::assertSame('Help', trim($help->textContent));

        $feedback = $this->element($xpath, '//*[@id="system-menu-panel"]//a[starts-with(@href, "' . AppVersion::FEEDBACK_URL . '#version=")]');
        $this->assertOpensOutside($feedback);
        self::assertSame('menuitem', $feedback->getAttribute('role'));
        self::assertSame('Send Feedback', trim($feedback->textContent));
    }

    public function testTheUpdateCardLinksTheNotesItIsGiven(): void
    {
        $notes = 'https://example.test/releases/0.2.0-beta';
        $xpath = $this->xpath($this->renderUpdateCard($notes));

        $link = $this->element($xpath, '//a[@href="' . $notes . '"]');
        $this->assertOpensOutside($link);
        self::assertSame('Release Notes', trim($link->textContent));
    }

    private function assertOpensOutside(DOMElement $link): void
    {
        self::assertSame('_blank', $link->getAttribute('target'));
        self::assertSame('noopener noreferrer', $link->getAttribute('rel'));
    }

    private function renderLayout(): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            return $this->renderer->render('layout.php', [
                'activeNav'   => 'general',
                'contentHtml' => '',
                'csrfToken'   => 'test-token',
                'pageTitle'   => 'Website links test',
                'theme'       => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    private function renderUpdateCard(string $notesUrl): string
    {
        return $this->renderer->render('partials/settings/status/update-card.php', [
            'state'          => 'available',
            'currentVersion' => '0.1.0-beta',
            'latestVersion'  => '0.2.0-beta',
            'channel'        => AppVersion::channelKey(),
            'checkedAt'      => '',
            'notesUrl'       => $notesUrl,
            'error'          => '',
            'canApply'       => false,
            'throughTray'      => false,
            'configured'     => true,
            'channelPin'     => '',
            'channelChoices' => [],
            'csrfToken'      => 'csrf-token',
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function element(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
