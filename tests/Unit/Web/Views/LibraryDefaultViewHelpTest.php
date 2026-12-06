<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The help under Default View in the Add Library and Edit Library dialogs of Settings and of
 * Setup names the page it changes by its name, the Media Table, as the sidebar and the manual do,
 * says the view changes nothing else, and leaves what a folder holds to its Media Type, so the
 * choice never reads as a second type for the library.
 *
 * Mirrors: src/Web/Views/partials/settings/libraries/library-modal.php
 * Mirrors: src/Web/Views/partials/setup/libraries.php
 */
final class LibraryDefaultViewHelpTest extends TestCase
{
    #[DataProvider('dialogs')]
    public function testTheHelpNamesTheMediaTable(string $view): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/' . $view);

        self::assertStringContainsString("The <?= OptionName::html('Media Table') ?> switches to this view when you pick this library, and the view changes nothing else.", $source);
        self::assertStringContainsString("<?= OptionName::html('Flat') ?> suits movies and <?= OptionName::html('Folder') ?> suits TV shows.", $source);
        self::assertStringContainsString("<?= OptionName::html('Media Type') ?>", $source, 'The help says that what a folder holds is its Media Type, not the library view.');
        self::assertStringNotContainsString('The Media page switches', $source);
    }

    /** @return iterable<string, array{string}> */
    public static function dialogs(): iterable
    {
        yield 'Settings' => ['partials/settings/libraries/library-modal.php'];
        yield 'Setup' => ['partials/setup/libraries.php'];
    }
}
