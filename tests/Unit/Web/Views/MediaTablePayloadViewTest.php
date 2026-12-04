<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The media page emits only the catalog projections needed before a builder opens. */
final class MediaTablePayloadViewTest extends TestCase
{
    public function testTheBootstrapCarriesOnlyConditionLabels(): void
    {
        $catalog = [['group' => 'file', 'label' => 'File', 'fields' => [['field' => 'filename', 'label' => 'Filename']]]];
        $html = $this->render(['conditionLabels' => $catalog]);

        self::assertSame(1, preg_match('/conditionLabels: (.+),/', $html, $matches));
        $catalogJson = $matches[1] ?? '';
        self::assertNotSame('', $catalogJson);
        self::assertSame($catalog, json_decode($catalogJson, true, 512, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('filterBuilderCatalog:', $html);
        self::assertStringNotContainsString('styleBuilderCatalog:', $html);
        self::assertStringContainsString('id="filter-builder-modal"', $html);
        self::assertStringContainsString('id="style-builder-modal"', $html);
    }

    public function testColumnCatalogStaysOutOfTheBootstrap(): void
    {
        $metadata = [['key' => 'file.filename', 'label' => 'Filename']];
        $sortKeys = ['file.filename' => 'filename'];
        $html = $this->render(['columnMetadata' => $metadata, 'columnSortKeys' => $sortKeys]);

        self::assertSame(1, preg_match('/columnSortKeys: (.+),/', $html, $matches));
        $sortJson = $matches[1] ?? '';
        self::assertNotSame('', $sortJson);
        self::assertSame($sortKeys, json_decode($sortJson, true, 512, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('columnMetadata:', $html);
        self::assertStringNotContainsString('columnBuilderGroups:', $html);
        self::assertStringNotContainsString('data-column-metadata=', $html);
        self::assertStringContainsString('id="column-builder-rows"', $html);
        self::assertStringContainsString('id="column-builder-modal"', $html);
    }

    public function testTableFlagsAndLibrarySelectionStayInTheirMarkup(): void
    {
        foreach ([false, true] as $enabled) {
            $html = $this->render([
                'state' => ['library_ids' => '12'],
                'activeLibraryIds' => ['12'],
                'treeGuideLines' => $enabled,
                'folderRowStyle' => $enabled ? 'accent' : 'not a style',
                'autoExpandColumns' => $enabled,
                'tablePinnedColumns' => $enabled,
            ]);

            self::assertDoesNotMatchRegularExpression(
                '/^\s+(?:visibleColumnKeys|activeLibraryIds|treeGuideLines|folderRowStyle|autoExpandColumns|tablePinnedColumns|mercureUrl):/m',
                $html,
            );
            self::assertStringContainsString('data-folder-row-style="' . ($enabled ? 'accent' : 'dim') . '"', $html);
            foreach (['tree-guide-lines', 'auto-expand-columns', 'pinned-columns'] as $flag) {
                self::assertStringContainsString('data-' . $flag . '="' . ($enabled ? '1' : '0') . '"', $html);
            }
            self::assertMatchesRegularExpression('/<input(?=[^>]*id="filter-library-ids")(?=[^>]*value="12")[^>]*>/', $html);
        }
    }

    public function testTheLayoutSuppliesTheMercureUrlOnce(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $url = '/.well-known/mercure?match=media';
        $page = $this->render(['mercureUrl' => $url]);
        $html = $renderer->render('layout.php', [
            'contentHtml' => $page,
            'activeNav' => 'media-table',
            'mercureUrl' => $url,
            'csrfToken' => 'payload-view-test',
        ]);

        self::assertSame(1, substr_count($html, $url));
        self::assertStringContainsString('window.mediaUiBootstrap.mercureUrl = "' . $url . '";', $html);
    }

    /** @param array<string, mixed> $overrides */
    private function render(array $overrides = []): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('pages/media-table.php', array_replace([
                'state' => [],
                'libraries' => [],
                'columnPresets' => [],
                'filterPresets' => [],
                'stylePresets' => [],
                'columnMetadata' => [],
                'columnBuilderGroups' => [],
                'visibleColumnConfigs' => [],
                'taskDefinitions' => [],
                'libraryPaths' => [],
                'filterBuilderCatalog' => [],
                'filterLookupData' => [],
                'deferInitialTableFetch' => true,
            ], $overrides));
    }
}
