<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\AppLink;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SettingsLayout;

/**
 * Every scalar settings page binds its form and marks its navigation link active.
 * Missing form registration leaves Save disabled after an edit.
 */
final class SettingsFormsAreBoundOnEveryPageTest extends TestCase
{
    private const string MAIN_JS = __DIR__ . '/../../../../web/assets/js/app/main.js';
    private const string CATALOG_JS = __DIR__ . '/../../../../web/assets/js/app/settings-page-catalog.js';

    /** @return list<array{SettingsPage}> */
    public static function pageProvider(): array
    {
        return array_map(
            static fn(SettingsPage $page): array => [$page],
            SettingsPage::cases(),
        );
    }

    /** The independent controller page ids used to check registration and rendered navigation. */
    private static function navIdFor(SettingsPage $page): string
    {
        return match ($page) {
            SettingsPage::General      => 'general',
            SettingsPage::MediaTable => 'media-table-settings',
            SettingsPage::Scanning     => 'scanning',
            SettingsPage::Tasks        => 'task-config',
            SettingsPage::Subtitles    => 'subtitles',
            SettingsPage::FileNaming   => 'file-naming',
            SettingsPage::Tools        => 'tools',
            SettingsPage::Database     => 'database',
            SettingsPage::Backups      => 'backups',
            SettingsPage::Events       => 'events',
            SettingsPage::Logs         => 'logs',
            SettingsPage::Trash        => 'trash',
            SettingsPage::Metadata     => 'metadata',
        };
    }

    #[DataProvider('pageProvider')]
    public function testEverySettingsPageHasItsFormBoundInTheCatalog(SettingsPage $page): void
    {
        $source = (string) file_get_contents(self::CATALOG_JS);

        $registration = self::initSettingsFormsRegistration($source);
        $navId = self::navIdFor($page);

        self::assertStringContainsString(
            '"' . $navId . '"',
            $registration,
            sprintf(
                'The %s settings page (activeNav "%s") is not registered for initSettingsForms in '
                . 'settings-page-catalog.js, so its Save Changes button can never leave its disabled state.',
                $page->value,
                $navId,
            ),
        );
    }

    /** The entry point registers the shared controls with the server's catalog. */
    public function testMainRegistersTheSettingsPageCatalog(): void
    {
        $main = (string) file_get_contents(self::MAIN_JS);

        self::assertStringContainsString(
            'import {registerSettingsPageInitializers} from "app/settings-page-catalog";',
            $main,
        );
        self::assertStringContainsString(
            'registerSettingsPageInitializers(window.mediaUiBootstrap?.settingsPageIds || []);',
            $main,
        );
    }

    /** The rendered sidebar activates the same page id the form registration uses. */
    #[DataProvider('pageProvider')]
    public function testTheNavIdMapMatchesWhatTheLayoutLinksTo(SettingsPage $page): void
    {
        $html = SettingsLayout::render(self::navIdFor($page));
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $href = AppLink::url(SettingsDestination::from($page->value));
        $activeLinks = $xpath->query('//nav[contains(@class, "settings-nav")]//a[@href="' . $href
            . '" and contains(concat(" ", @class, " "), " is-active ")]');
        self::assertNotFalse($activeLinks);

        self::assertSame(
            1,
            $activeLinks->count(),
            sprintf('No sidebar link in layout.php marks itself active for the %s page.', $page->value),
        );
    }

    /** Non-vacuity: a drifted pattern must fail loudly rather than match an empty string. */
    public function testTheRegistrationScanFindsTheList(): void
    {
        $registration = self::initSettingsFormsRegistration((string) file_get_contents(self::CATALOG_JS));

        self::assertNotSame('', $registration, 'The initSettingsForms registration block was not found in settings-page-catalog.js.');
        self::assertStringContainsString('"general"', $registration);
    }

    /** The array literal whose entries are registered for `initSettingsForms`. */
    private static function initSettingsFormsRegistration(string $source): string
    {
        if (preg_match('/\[([^\]]*)\]\s*\.forEach\([^)]*\)\s*\{\s*registerPageInit\(\s*\w+\s*,\s*initSettingsForms\s*\);/s', $source, $matches) !== 1) {
            return '';
        }

        return $matches[1];
    }
}
