<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Presenters\DefaultSortFields;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

final class DefaultSortFieldsTest extends TestCase
{
    public function testEachFieldIsNamedAsTheColumnPickerNamesIt(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $options = DefaultSortFields::options();

        self::assertSame(['file.file_path', 'file.file_size', 'file.filename', 'title.title', 'title.release_year', 'file.created_at'], array_column($options, 'value'));
        foreach ($options as $option) {
            self::assertSame($columns[$option['value']]['label'], $option['label'], $option['value']);
        }
        self::assertSame('Filename', $options[2]['label']);
        self::assertSame('File Added', $options[5]['label']);
    }

    public function testTheSettingsPageOffersThem(): void
    {
        $_SESSION['_csrf_token'] = 'view-test-token';
        try {
            $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('pages/settings/media-table.php', [
                'values' => [], 'defaults' => \App\Config\SettingsRegistry::SETTING_DEFAULTS, 'columnPresets' => [], 'filterPresets' => [],
                'stylePresets' => [], 'libraries' => [], 'client_mounts' => [], 'client_filesystem' => 'windows', 'csrfToken' => 'view-test-token',
            ]);
        } finally {
            unset($_SESSION['_csrf_token']);
        }

        self::assertStringContainsString('&quot;value&quot;:&quot;file.filename&quot;,&quot;label&quot;:&quot;Filename&quot;', $html);
        self::assertStringNotContainsString('File Name', $html);
        self::assertStringNotContainsString('Date Added', $html);
    }
}
