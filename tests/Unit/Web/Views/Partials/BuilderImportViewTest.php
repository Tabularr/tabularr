<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\Utils\ImportLimit;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A preset builder's Import carries the size limit the server reads on its file picker, because
 * `app/builder-io` and `app/preset-check` refuse a larger file or paste by that number.
 */
final class BuilderImportViewTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        yield 'column' => ['column'];
        yield 'filter' => ['filter'];
        yield 'style' => ['style'];
    }

    #[DataProvider('kinds')]
    public function testThePickerCarriesTheLimitTheServerReads(string $kind): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/media-table/builder-import-view.php', ['builderKind' => $kind]);

        self::assertStringContainsString('<input type="file" id="' . $kind . '-builder-import-file" accept="application/json,.json" data-most-bytes="' . ImportLimit::MOST_BYTES . '" hidden>', $html);
    }
}
