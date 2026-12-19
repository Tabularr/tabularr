<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Automatic\AutomaticSettings;
use App\Config\SettingsRegistry;
use App\Core\Files\LongNamePolicy;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Long Name Handling section at the top of File naming: the choice, the sentence saying what
 * Automatic picked, and the Windows Path Limit row that shows only for Fit Windows Paths.
 */
final class FileNamingLongNamesViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
    }

    public function testTheMessagesNameThePageAndTheRowTheUserFinds(): void
    {
        self::assertSame(NameMark::of(AppLink::text(SettingsDestination::FileNaming) . SettingsPath::LATER_ARROW . SettingsPath::held('Long Name Handling')), LongNamePolicy::SETTINGS_REFERENCE);

        $xpath = $this->render([], HostPlatform::Linux);
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="long-names"]//strong[normalize-space()="Long Name Handling"]'));
    }

    public function testTheSectionComesFirst(): void
    {
        $xpath = $this->render([], HostPlatform::Linux);
        $sections = $xpath->query('//section[contains(@class, "settings-section")]');
        self::assertNotFalse($sections);
        $first = $sections->item(0);

        self::assertInstanceOf(DOMElement::class, $first);
        self::assertSame('long-names', $first->getAttribute('id'));
    }

    public function testAutomaticShowsItsDerivation(): void
    {
        $xpath = $this->render([], HostPlatform::Linux);

        self::assertSame(1, $this->queryCount($xpath, '//*[@data-automatic-resolved-for="library.long_names" and not(@hidden)]//span[normalize-space()="Fit File Names, because Tabularr runs on Linux"]'));
    }

    public function testAPinnedChoiceHidesTheDerivation(): void
    {
        $xpath = $this->render(['library.long_names' => 'refuse'], HostPlatform::Linux);

        self::assertSame(1, $this->queryCount($xpath, '//*[@data-automatic-resolved-for="library.long_names" and @hidden]'));
    }

    /** @return iterable<string, array{array<string, string>, HostPlatform, bool}> */
    public static function pathLimitVisibility(): iterable
    {
        yield 'Automatic on Windows' => [[], HostPlatform::Windows, true];
        yield 'Automatic on Linux' => [[], HostPlatform::Linux, false];
        yield 'Fit Windows Paths on Linux' => [['library.long_names' => 'fit_windows_paths'], HostPlatform::Linux, true];
        yield 'Fit File Names on Windows' => [['library.long_names' => 'fit_file_names'], HostPlatform::Windows, false];
        yield 'Refuse on Windows' => [['library.long_names' => 'refuse'], HostPlatform::Windows, false];
    }

    /** @param array<string, string> $values */
    #[DataProvider('pathLimitVisibility')]
    public function testThePathLimitRowShowsOnlyForFitWindowsPaths(array $values, HostPlatform $platform, bool $shown): void
    {
        $xpath = $this->render($values, $platform);
        $row = '//*[@data-resolved-choice-for="library.long_names"][.//input[@name="library.windows_path_limit" and @min="64" and @max="32767"]]';

        self::assertSame(1, $this->queryCount($xpath, $row));
        self::assertSame($shown ? 0 : 1, $this->queryCount($xpath, $row . '[@hidden]'));
    }

    /** @param array<string, string> $values */
    private function render(array $values, HostPlatform $platform): DOMXPath
    {
        $html = $this->renderer->render('pages/settings/file-naming.php', [
            'values'               => $values,
            'defaults'             => SettingsRegistry::definitions(),
            'showAdvancedSettings' => false,
            'longNamesAutomatic'   => (new AutomaticSettings(platform: $platform))->longNames(),
        ]);

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function queryCount(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }
}
