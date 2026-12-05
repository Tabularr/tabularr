<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the HTMX parameter scoping shared by every directory setting and the
 * server-first visual order of the General page's path-translation editor.
 */
final class SettingsPathInputsViewTest extends TestCase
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

    public function testEveryDirectoryInputSubmitsOnlyItsOwnValueAndValidatesOnInputOnly(): void
    {
        $this->assertDirectoryInputContract($this->xpath($this->renderer->render('pages/settings/trash.php', $this->scalarPayload())), 'trash_dir');
        $this->assertDirectoryInputContract($this->xpath($this->renderer->render('pages/settings/tasks.php', $this->scalarPayload() + ['automatic' => []])), 'temp_dir');
        $this->assertDirectoryInputContract($this->xpath($this->renderMediaTable([])), 'transcode_dir');
        $this->assertDirectoryInputContract($this->xpath($this->renderer->render('pages/settings/backups.php', $this->scalarPayload())), 'db_backup_dir');
    }

    /**
     * Every control on the shell fills the row's control column, the combobox mount and the
     * directory path included, so the right edges line up down the page. The rule lives in
     * settings-shell.css and names both.
     */
    public function testStandardAndPathControlsUseTheirSharedWidths(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-shell.css');

        if (preg_match('/\.settings-page \.settings-row-value > :where\((.*?)\n\) \{\s*width: 100%;/s', $css, $match) !== 1) {
            self::fail('settings-shell.css no longer gives every control in .settings-row-value the full column width.');
        }
        self::assertStringContainsString('[data-combo]', $match[1]);
        self::assertStringContainsString('.settings-input-path', $match[1]);
        self::assertStringContainsString('.dir-status-wrap', $match[1]);

        foreach (['trash_dir', 'temp_dir', 'db_backup_dir'] as $name) {
            $page = match ($name) {
                'trash_dir' => 'trash',
                'temp_dir' => 'tasks',
                default => 'backups',
            };
            $payload = $this->scalarPayload() + ($page === 'tasks' ? ['automatic' => []] : []);
            $input = $this->element(
                $this->xpath($this->renderer->render('pages/settings/' . $page . '.php', $payload)),
                '//input[@name="' . $name . '"]',
            );
            self::assertStringContainsString('settings-input-path', $input->getAttribute('class'));
        }
    }

    public function testPathTranslationDisplaysServerPathBeforeClientPrefix(): void
    {
        $xpath = $this->xpath($this->renderMediaTable(['Z:' => '/srv/media']));

        self::assertSame(
            'Server Path',
            trim($this->element($xpath, '//*[@class="path-mapping-columns"]/span[1]')->textContent),
        );
        self::assertSame(
            'Client Root',
            trim($this->element($xpath, '//*[@class="path-mapping-columns"]/span[3]')->textContent),
        );

        $inputs = $xpath->query('//*[@id="path-translation-rows"]/*[contains(@class, "path-mapping-row")][1]/input');
        self::assertNotFalse($inputs);
        self::assertCount(2, $inputs);
        self::assertInstanceOf(DOMElement::class, $inputs[0]);
        self::assertInstanceOf(DOMElement::class, $inputs[1]);
        self::assertSame('server_path[]', $inputs[0]->getAttribute('name'));
        self::assertSame('client_prefix[]', $inputs[1]->getAttribute('name'));

        self::assertSame('windows', $this->clientFilesystemValue($xpath));

        $addButton = $this->element($xpath, '//*[@id="add-path-translation"]');
        self::assertStringNotContainsString('path-mapping-add', $addButton->getAttribute('class'));
    }

    public function testPathTranslationRendersTheSavedPosixFilesystemSelected(): void
    {
        $xpath = $this->xpath($this->renderMediaTable(['/mnt/media' => '/srv/media'], 'posix'));

        self::assertSame('posix', $this->clientFilesystemValue($xpath));

        // The path-display example follows the chosen filesystem's syntax. Only the
        // example is asserted here. The rest of the wording belongs to
        // SettingsPathTranslationCopyTest, so a copy edit does not fail this test too.
        // It reads the explainer under the control rather than an option label: the
        // labels are two words now, precisely so a one-line control is not asked to hold
        // a sentence and a path.
        $explainer = $this->element($xpath, '//*[@data-path-display-explainer]')->textContent;
        // Scoped to the CLIENT half of the sentence: the server example beside it is
        // shaped by the host, which on Windows legitimately has backslashes in it.
        $clientHalf = substr($explainer, (int) strpos($explainer, 'Client Paths'));
        self::assertStringContainsString('/mnt/media/Movies', $clientHalf);
        self::assertStringNotContainsString('\\', $clientHalf);
    }

    public function testPathDisplayComboboxUsesTheWidePathLayout(): void
    {
        $xpath = $this->xpath($this->renderMediaTable([]));

        $combo = $this->element($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " path-display-combo ")]');
        $value = $combo->parentNode;
        self::assertInstanceOf(DOMElement::class, $value);
        self::assertStringContainsString('settings-row-value--path-display', $value->getAttribute('class'));
        // The explainer sits under the row's label, in the text column, rather than under
        // the control, so the control column stays one control wide.
        $explainer = $this->element($xpath, '//*[@data-path-display-explainer]');
        self::assertInstanceOf(DOMElement::class, $explainer->parentNode);
        self::assertStringContainsString('settings-row-key', $explainer->parentNode->getAttribute('class'));
    }

    public function testMediaTableRestoresPathTranslationHeadingAndTranscodeDefaultHint(): void
    {
        $xpath = $this->xpath($this->renderMediaTable([]));

        // The heading names the section that HOLDS the editor. "Show paths as" shares
        // it, and only the editor itself is fenced off as form-excluded.
        $headings = $xpath->query(
            '//section[contains(@class,"settings-section")]'
            . '[.//*[@id="path-translation-block"]]'
            . '/header[contains(@class,"settings-section-head")][.//i[contains(@class,"fa-right-left")]]',
        );
        self::assertNotFalse($headings);
        self::assertCount(1, $headings);
        // "Show paths as" moved under that heading, and stayed out of the excluded block.
        $inSubsection = $xpath->query('//section[contains(@class,"settings-section")]//*[contains(@class,"path-display-combo")]');
        self::assertNotFalse($inSubsection);
        self::assertCount(1, $inSubsection);
        $inExcludedBlock = $xpath->query('//*[@id="path-translation-block"]//*[contains(@class,"path-display-combo")]');
        self::assertNotFalse($inExcludedBlock);
        self::assertCount(0, $inExcludedBlock);
        $filesystem = $this->element($xpath, '//*[@id="client-filesystem-combo"]');
        self::assertInstanceOf(DOMElement::class, $filesystem->parentNode);
        self::assertStringContainsString('settings-row-value', $filesystem->parentNode->getAttribute('class'));

        $transcode = $this->element($xpath, '//input[@name="transcode_dir"]');
        self::assertSame('default-hint-transcode-dir', $transcode->getAttribute('aria-describedby'));
        self::assertStringContainsString('settings-input-path', $transcode->getAttribute('class'));
    }

    /**
     * The Client Filesystem choice, read off the combobox that renders it.
     *
     * It was a bare `<select>`. The last one in Settings, which showed: a native select
     * draws the platform's own control, so that row alone had a different height, chevron
     * and menu from every neighbor. The value now lives in the combobox's `data-combo`
     * JSON, exactly like the path-display choice directly above it.
     */
    private function clientFilesystemValue(DOMXPath $xpath): string
    {
        $combo = $this->element($xpath, '//*[@id="client-filesystem-combo"]');
        $config = json_decode($combo->getAttribute('data-combo'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertSame('client_filesystem', $config['name'] ?? null);
        $value = $config['value'] ?? null;
        self::assertIsString($value);

        return $value;
    }

    private function assertDirectoryInputContract(DOMXPath $xpath, string $name): void
    {
        $input = $this->element($xpath, '//input[@name="' . $name . '"]');
        self::assertSame($name, $input->getAttribute('hx-params'));
        self::assertFalse($input->hasAttribute('readonly'));
        // The directory-exists status is feedback for when the user edits the
        // field, not a default-state banner. So validation must fire on input
        // only, never on page load (which would stamp "This folder exists." under
        // every populated field the moment the page renders).
        self::assertSame('input changed delay:500ms', $input->getAttribute('hx-trigger'));

        $button = $this->element(
            $xpath,
            '//input[@name="' . $name . '"]/ancestor::*[@data-directory-control]'
            . '//*[@data-directory-picker]',
        );
        self::assertTrue($button->hasAttribute('hidden'));
        self::assertStringContainsString('Choose ', $button->getAttribute('aria-label'));
    }

    /** @return array<string, mixed> */
    private function scalarPayload(): array
    {
        return ['values' => [], 'defaults' => \App\Config\SettingsRegistry::SETTING_DEFAULTS, 'restoreReportHtml' => ''];
    }

    /** @param array<string, string> $mounts */
    private function renderMediaTable(array $mounts, string $filesystem = 'windows'): string
    {
        return $this->renderer->render('pages/settings/media-table.php', $this->scalarPayload() + [
            'columnPresets' => [], 'filterPresets' => [], 'stylePresets' => [], 'libraries' => [],
            'client_mounts' => $mounts, 'client_filesystem' => $filesystem,
            'transcodeDirDefault' => 'C:\\data\\transcode',
        ]);
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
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
}
