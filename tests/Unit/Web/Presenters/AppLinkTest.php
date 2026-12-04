<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\SettingsPath;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * References preserve page identity, encode deep links and escape user supplied labels.
 */
final class AppLinkTest extends TestCase
{
    public function testSettingsReferenceUsesTheSharedPathAndMarkup(): void
    {
        $xpath = $this->xpath(AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health'));

        self::assertSame(SettingsPath::Status->value, $xpath->evaluate('string(//span[@class="text-emphasis"])'));
        self::assertSame('Status', $xpath->evaluate('string(//a[@class="reference-link"])'));
        self::assertSame(SettingsPath::Status->value, $xpath->evaluate('string(//a/@aria-label)'));
        self::assertSame('/settings/status?setting=status.health#health', $xpath->evaluate('string(//a/@href)'));
    }

    /** A link never leaves "Settings →" at the end of a line, so the page's name inside the link is held too. */
    public function testASettingsLinkHoldsThePathOnOneLine(): void
    {
        $xpath = $this->xpath(AppLink::html(SettingsDestination::MediaTable));

        self::assertSame(SettingsPath::MediaTable->value, $xpath->evaluate('string(//span[@class="text-emphasis"])'));
        self::assertSame("Media\u{00A0}Table", $xpath->evaluate('string(//a[@class="reference-link"])'));
        self::assertSame(SettingsPath::MediaTable->value, AppLink::text(SettingsDestination::MediaTable));
        self::assertSame('Task Dashboard', AppLink::text(AppDestination::Tasks), 'A main page is not a Settings path.');
    }

    public function testQueryAndFragmentAreEncodedAndHtmlHrefIsEscaped(): void
    {
        $query = ['view' => 'group:12', 'q' => 'a & "b"'];
        $expected = '/settings/tags?view=group%3A12&q=a%20%26%20%22b%22&setting=tags%26one#tag%20groups';
        self::assertSame($expected, AppLink::url(SettingsDestination::Tags, setting: 'tags&one', section: 'tag groups', query: $query));
        $html = AppLink::html(SettingsDestination::Tags, setting: 'tags&one', section: 'tag groups', query: $query);
        self::assertStringContainsString('&amp;q=', $html);
        self::assertSame($expected, $this->xpath($html)->evaluate('string(//a/@href)'));
    }

    public function testActionLabelsEscapeMarkupAndKeepTheDestination(): void
    {
        $label = '<img src=x onerror="alert(1)"> & Add integration';
        $html = AppLink::html(SettingsDestination::Security, query: ['integration' => 'add'], label: $label);
        $xpath = $this->xpath($html);

        self::assertSame($label, $xpath->evaluate('string(//a)'));
        self::assertSame($label, $xpath->evaluate('string(//a/@aria-label)'));
        self::assertSame('/settings/security?integration=add', $xpath->evaluate('string(//a/@href)'));
        self::assertSame(0.0, $xpath->evaluate('count(//img)'));
        self::assertStringNotContainsString('Settings', $html);
    }

    public function testMainPagesUseTheActualRoutesAndTheirOwnNames(): void
    {
        self::assertSame('/tasks?job=42', AppLink::url(AppDestination::Tasks, query: ['job' => 42]));
        self::assertSame('Task Dashboard', $this->xpath(AppLink::html(AppDestination::Tasks))->evaluate('string(//a)'));
        self::assertSame('/staged?job=42', AppLink::url(AppDestination::Staged, query: ['job' => 42]));
        self::assertSame('Staged Files', $this->xpath(AppLink::html(AppDestination::Staged))->evaluate('string(//a)'));
        self::assertSame('/settings', AppLink::url(SettingsDestination::Index));
        self::assertSame('Settings', $this->xpath(AppLink::html(SettingsDestination::Index))->evaluate('string(//span)'));
    }

    public function testTheExplicitSettingOverridesAQuerySetting(): void
    {
        self::assertSame('/settings/status?setting=status.health', AppLink::url(SettingsDestination::Status, setting: 'status.health', query: ['setting' => 'other']));
    }

    public function testEverySettingsPageHasADestination(): void
    {
        $views = dirname(__DIR__, 4) . '/src/Web/Views/pages/settings';
        $pages = [];
        foreach (glob($views . '/*.php') ?: [] as $path) {
            $pages[] = basename($path, '.php');
        }
        $destinations = array_map(static fn(SettingsDestination $page): string => $page->value, SettingsDestination::cases());
        $destinations = array_values(array_filter($destinations, static fn(string $slug): bool => $slug !== ''));
        sort($pages);
        sort($destinations);
        self::assertSame($pages, $destinations);
        self::assertSame('Media Tools', SettingsDestination::Tools->label());
        self::assertSame('Title Tags', SettingsDestination::Tags->label());
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);

        return new DOMXPath($document);
    }
}
