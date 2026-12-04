<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The folder picker keeps navigation and selection as separate controls.
 */
final class FolderPickerViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views');
    }

    public function testRowsUseBreadcrumbChevronsAndSeparateSelectionFromNavigation(): void
    {
        $html = $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [['name' => 'backup', 'path' => '/media/backup']],
            'crumbs' => [
                ['label' => '/', 'path' => '/', 'isCurrent' => false],
                ['label' => 'media', 'path' => '/media', 'isCurrent' => true],
            ],
            'parentPath' => '/media',
        ]);

        self::assertStringContainsString('folder-picker__crumb-sep" aria-hidden="true">›</span>', $html);
        self::assertStringNotContainsString('folder-picker__crumb-sep" aria-hidden="true">/</span>', $html);
        self::assertStringContainsString('data-fp-up', $html);
        self::assertStringContainsString('data-path="/"', $html);
        self::assertStringContainsString('class="folder-picker__row-select" data-fp-checkbox', $html);
        self::assertStringContainsString('class="folder-picker__row-open" data-fp-enter', $html);
        self::assertStringContainsString('btn--icon folder-picker__up', $html);
    }

    public function testFooterNamesSingleAndMultiSelectActions(): void
    {
        $data = [
            'name' => '',
            'target' => '',
            'pickerId' => '',
            'scope' => 'libraries',
            'selectCurrent' => true,
            'children' => [],
            'crumbs' => [],
            'parentPath' => '/media',
            'errorMessage' => '',
        ];

        $single = $this->renderer->render('partials/folder-picker.php', ['multi' => false] + $data);
        $multi = $this->renderer->render('partials/folder-picker.php', ['multi' => true] + $data);

        self::assertStringContainsString('Choose This Folder', $single);
        self::assertStringNotContainsString('Add this folder', $multi);
        self::assertStringNotContainsString('data-fp-select-current', $multi);
        self::assertStringContainsString('data-fp-clear', $multi);
        self::assertStringContainsString('>Clear</button>', $multi);
    }

    public function testSizesAreWrittenOnTheRootOnlyWhenAsked(): void
    {
        $data = [
            'multi' => false,
            'name' => '',
            'target' => '',
            'pickerId' => '',
            'scope' => 'libraries',
            'selectCurrent' => false,
            'children' => [],
            'crumbs' => [],
            'parentPath' => '/media',
            'errorMessage' => '',
        ];

        $plain = $this->renderer->render('partials/folder-picker.php', $data);
        $sized = $this->renderer->render('partials/folder-picker.php', ['fill' => true, 'flush' => true] + $data);

        self::assertStringContainsString('<div class="folder-picker"', $plain);
        self::assertStringContainsString('<div class="folder-picker folder-picker--fill folder-picker--flush"', $sized);
    }
}
