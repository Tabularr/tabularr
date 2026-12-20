<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\NamingFormat;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Filename layouts belong with the version tag they feed, not on Libraries.
 *
 * They used to live on Settings to Libraries, with a cross-page link from Tasks,
 * so setting one feature meant bouncing between two pages and the live preview
 * could not see an unsaved layout. The views themselves are the contract: a
 * later move of the controls without the save list (or the other way around)
 * would look saved and do nothing.
 */
final class TaskSettingsFilenameLayoutViewTest extends TestCase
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

    public function testLibrariesPageDoesNotRenderFilenameLayouts(): void
    {
        $html = $this->renderer->render('pages/settings/libraries.php', [
            'libraries'        => [],
            'connections'      => [],
            'library_settings' => [],
        ]);

        self::assertStringNotContainsString('library.sonarr_episode_filename_layout', $html);
        self::assertStringNotContainsString('library.radarr_movie_filename_layout', $html);
        self::assertStringNotContainsString('id="filename-layouts"', $html);
        self::assertStringNotContainsString('Sonarr episode filename layout', $html);
        self::assertStringNotContainsString('Radarr movie filename layout', $html);
    }

    public function testFileNamingPageRendersFilenameLayoutsBesideVersionTags(): void
    {
        $html = $this->renderFileNaming();
        $xpath = $this->xpath($html);

        self::assertSame(1, $this->queryCount($xpath, '//*[@name="library.sonarr_episode_filename_layout"]'));
        self::assertSame(1, $this->queryCount($xpath, '//*[@name="library.radarr_movie_filename_layout"]'));
        self::assertSame(1, $this->queryCount($xpath, '//h2[normalize-space()="Naming Formats"]/ancestor::section[1][.//*[@name="library.sonarr_episode_filename_layout"] and .//*[@name="library.radarr_movie_filename_layout"]]'));
        self::assertStringNotContainsString('/settings/libraries#filename-layouts', $html);
        self::assertStringNotContainsString('library.sonarr_episode_filename_layout', $this->renderTasks());
    }

    /**
     * Naming Formats holds every Sonarr and Radarr format, each with its own Automatic source, and
     * an empty format shows the built-in format a rename uses in its place.
     */
    public function testNamingFormatsHoldEveryFormatWithItsOwnSource(): void
    {
        $xpath = $this->xpath($this->renderFileNaming());

        foreach (NamingFormat::cases() as $format) {
            $section = '//section[@id="naming-formats"]';
            self::assertSame(1, $this->queryCount($xpath, $section . '//*[@name="' . $format->key() . '"][@placeholder="' . $format->fallback() . '"]'), $format->label());
            self::assertSame(1, $this->queryCount($xpath, $section . '//input[@type="hidden"][@name="' . $format->sourceKey() . '"][@value="automatic"]'), $format->label());
            self::assertSame(1, $this->queryCount($xpath, $section . '//strong[normalize-space()="' . $format->label() . '"]'), $format->label());
        }
        self::assertSame(NamingFormat::TRASH_SERIES_FOLDER, Cast::toString($xpath->evaluate('string(//input[@name="library.sonarr_series_folder_format"]/@value)')));
        self::assertSame('', trim(Cast::toString($xpath->evaluate('string(//textarea[@name="library.sonarr_episode_filename_layout"])'))));
        self::assertSame(2, $this->queryCount($xpath, '//button[@data-layout-pull]'));
    }

    /**
     * Copy Formats from Sonarr and Copy Formats from Radarr fill every format of their media
     * manager, so they stand in the section's header rather than on one format's row, each off while
     * there is no such connection, and their status lines open the card.
     */
    public function testTheCopyButtonsStandAtTheTopOfTheSection(): void
    {
        $xpath = $this->xpath($this->renderFileNaming());
        $header = '//section[@id="naming-formats"]/header[@class="settings-section-head"]/div[@class="settings-section-actions"]';

        $labels = [];
        foreach ($xpath->query($header . '/button[@data-layout-pull]') ?: [] as $button) {
            $labels[] = trim((string) $button->nodeValue);
        }
        self::assertSame(['Copy Formats from Sonarr', 'Copy Formats from Radarr'], $labels);
        self::assertSame(2, $this->queryCount($xpath, $header . '/button[@data-layout-pull][@disabled]'), 'No connection, so both are off.');
        self::assertSame(0, $this->queryCount($xpath, '//div[contains(@class, "settings-row")]//button[@data-layout-pull]'));
        self::assertSame(2, $this->queryCount($xpath, '//section[@id="naming-formats"]/div[@class="card"]/div[@class="filename-layout-pull-statuses"][1]/div[@role="status"][@id="sonarr-layout-pull-status" or @id="radarr-layout-pull-status"]'));

        $connected = $this->xpath($this->renderer->render('pages/settings/file-naming.php', [
            'values' => [],
            'defaults' => SettingsRegistry::definitions(),
            'sonarrConnectionName' => 'Sonarr',
            'radarrConnectionName' => '',
        ]));
        self::assertSame(0, $this->queryCount($connected, $header . '/button[@data-layout-pull="sonarr"][@disabled]'));
        self::assertSame(1, $this->queryCount($connected, $header . '/button[@data-layout-pull="radarr"][@disabled]'));
    }

    public function testPreviewRefreshesFromTheLayoutFieldsOnTheSameForm(): void
    {
        $html = $this->renderFileNaming();

        self::assertStringContainsString('hx-include="#settings-file-naming-form"', $html);
        self::assertStringContainsString('change delay:200ms from:.js-version-tag-field', $html);
    }

    private function renderTasks(): string
    {
        return $this->renderer->render('pages/settings/tasks.php', [
            'values'               => [],
            'defaults'             => SettingsRegistry::definitions(),
            'automatic'            => [],
            'versionTag'           => [
                'previewHtml'          => '',
                'warning'              => '',
                'warningHtml'          => '',
                'hasServarrConnection' => false,
            ],
            'sonarrConnectionName' => '',
            'radarrConnectionName' => '',
        ]);
    }

    private function renderFileNaming(): string
    {
        return $this->renderer->render('pages/settings/file-naming.php', [
            'values' => [],
            'defaults' => SettingsRegistry::definitions(),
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
