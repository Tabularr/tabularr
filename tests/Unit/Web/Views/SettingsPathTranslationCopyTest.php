<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\ClientFilesystem;
use App\Web\Presenters\PathExample;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * What the Path Translation section *says*.
 *
 * The copy used to print `/srv/library/media/Movies` as the server-path
 * illustration. One developer's mount, hard-coded, and shown as a bare
 * parenthetical with no marker distinguishing an example from a reading of the
 * system. On a Windows install it therefore stated, in the app's own voice, that
 * the server's paths look like a Linux mount point.
 *
 * These tests hold the two properties that stop it recurring: examples are derived
 * from the machines they describe, and every one of them is labeled as an example.
 */
final class SettingsPathTranslationCopyTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $_SESSION['_csrf_token'] = 'view-test-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    public function testNoDevelopmentPathIsBakedIntoTheCopy(): void
    {
        $html = $this->render([]);

        self::assertStringNotContainsString('/srv/library/media', $html);
    }

    public function testTheServerExampleIsShapedByTheMachineRunningTheApp(): void
    {
        self::assertStringContainsString(
            'for example ' . PathExample::serverPath(),
            $this->displayExplainer($this->render([])),
        );
    }

    public function testTheClientExampleFollowsTheConfiguredClientFilesystem(): void
    {
        self::assertStringContainsString(
            'for example ' . PathExample::clientPath(ClientFilesystem::Windows),
            $this->displayExplainer($this->render([], 'windows')),
        );

        self::assertStringContainsString(
            'for example ' . PathExample::clientPath(ClientFilesystem::Posix),
            $this->displayExplainer($this->render([], 'posix')),
        );
    }

    /**
     * The marker is the point: without it the example reads as a statement
     * about this installation rather than an illustration of one.
     */
    public function testEveryExampleIsMarkedAsAnExample(): void
    {
        $html = $this->render([]);

        self::assertSame(
            2,
            substr_count($this->displayExplainer($html), 'for example '),
            'both forms are illustrated, and both illustrations are marked as such',
        );

        foreach ($this->placeholders($html) as $placeholder) {
            self::assertStringStartsWith('for example ', $placeholder);
        }
    }

    /**
     * The explanation says which machine each form belongs to. And it lives BELOW the
     * control, not inside the option labels.
     *
     * That is the regression this pins. The labels used to carry the whole sentence plus
     * a live example ("Server paths. As this server stores them (e.g. D:\Media\…)"),
     * inside a one-line control in the page's narrowest column: closed, it showed a
     * truncated sentence; open, a two-paragraph menu of two items.
     */
    public function testEachOptionExplainsWhichMachineItsPathsBelongTo(): void
    {
        $html = $this->render([]);
        $explainer = $this->displayExplainer($html);

        self::assertStringContainsString('as this server stores them', $explainer);
        self::assertStringContainsString('as the computer you browse from reaches them', $explainer);

        foreach ($this->displayOptionLabels($html) as $value => $label) {
            self::assertLessThanOrEqual(
                20,
                strlen($label),
                sprintf('the "%s" option label belongs in the explainer, not in the control', $value),
            );
        }
    }

    /** Mapping inputs have labels and no example placeholders. */
    public function testMappingRowsUseLabelsWithoutExamplePlaceholders(): void
    {
        $xpath = $this->xpath($this->render(['Z:' => '/srv/media']));
        $rows = $this->element($xpath, '//*[@id="path-translation-rows"]');

        self::assertFalse($rows->hasAttribute('data-server-placeholder'));
        self::assertFalse($rows->hasAttribute('data-client-placeholder'));
        self::assertSame([], $this->placeholders($this->render(['Z:' => '/srv/media'])));
        $inputs = $rows->getElementsByTagName('input');
        self::assertCount(2, $inputs);
        foreach ($inputs as $input) {
            self::assertNotSame('', $input->getAttribute('aria-label'));
        }
    }

    public function testTheDisplayChoiceSaysSoWhenThereIsNothingToTranslateYet(): void
    {
        self::assertStringContainsString('There are no mappings yet', $this->render([]));
        self::assertStringNotContainsString(
            'There are no mappings yet',
            $this->render(['Z:' => '/srv/media']),
        );
    }

    /** @param array<string, string> $clientMounts */
    private function render(array $clientMounts, string $clientFilesystem = 'windows'): string
    {
        return $this->renderer->render('pages/settings/media-table.php', [
            'values'            => [],
            'defaults'          => \App\Config\SettingsRegistry::SETTING_DEFAULTS,
            'columnPresets'     => [],
            'filterPresets'     => [],
            'stylePresets'      => [],
            'libraries'         => [],
            'client_mounts'     => $clientMounts,
            'client_filesystem' => $clientFilesystem,
            'csrfToken'         => 'view-test-token',
        ]);
    }

    /**
     * The "Show Paths As" option labels, keyed by the value they select.
     *
     * @return array<string, string>
     */
    private function displayOptionLabels(string $html): array
    {
        $combo = $this->element($this->xpath($html), '//*[contains(@class, "path-display-combo")]');
        $decoded = json_decode($combo->getAttribute('data-combo'), true);
        self::assertIsArray($decoded);
        $options = $decoded['options'] ?? null;
        self::assertIsArray($options);

        $labels = [];
        foreach ($options as $option) {
            self::assertIsArray($option);
            $value = $option['value'] ?? null;
            $label = $option['label'] ?? null;
            self::assertIsString($value);
            self::assertIsString($label);
            $labels[$value] = $label;
        }
        self::assertSame(['server', 'client'], array_keys($labels));

        return $labels;
    }

    /** The sentence under the "Show Paths As" control, as plain text. */
    private function displayExplainer(string $html): string
    {
        $node = $this->element($this->xpath($html), '//*[@data-path-display-explainer]');

        // Collapse whitespace: the source wraps this paragraph over several lines, and a
        // phrase that happens to straddle a break is still the phrase.
        return trim((string) preg_replace('/\s+/', ' ', $node->textContent));
    }

    /**
     * Placeholders on the mapping-row inputs.
     *
     * @return list<string>
     */
    private function placeholders(string $html): array
    {
        $nodes = $this->xpath($html)->query(
            '//*[@id="path-translation-rows"]//input[@placeholder]'
            . ' | //*[@id="path-translation-rows"]/@*[name()="data-server-placeholder"'
            . ' or name()="data-client-placeholder"]',
        );
        self::assertNotFalse($nodes);

        $out = [];
        foreach ($nodes as $node) {
            $out[] = $node instanceof DOMElement ? $node->getAttribute('placeholder') : (string) $node->nodeValue;
        }

        return $out;
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node, $expression);

        return $node;
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        return new DOMXPath($doc);
    }
}
