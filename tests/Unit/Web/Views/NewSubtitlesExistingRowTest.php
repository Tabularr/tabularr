<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\Json;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Existing Subtitles row of the New Subtitles section on the Scanning settings page. Its
 * library menu is no setting, so it stays out of the page form's unsaved state. It starts on no
 * choice, offers All Libraries before the libraries, and List Existing Subtitles waits for a
 * choice.
 *
 * Mirrors: src/Web/Views/partials/settings/scanning/section-new-subtitles.php.
 */
final class NewSubtitlesExistingRowTest extends TestCase
{
    public function testTheLibraryMenuIsNoSettingAndStartsOnNoChoice(): void
    {
        $xpath = $this->rendered([['id' => 3, 'name' => 'Anime Shows'], ['id' => 7, 'name' => 'Chinese Shows']]);

        self::assertSame(1, $this->nodeCount($xpath, '//div[@id="new-subtitles-library" and @data-settings-form-exclude]'), 'Choosing a library leaves the page saved.');
        self::assertSame(0, $this->nodeCount($xpath, '//*[@data-settings-ignore]'), 'No script reads data-settings-ignore.');
        $combo = Json::decodeArrayOrEmpty($this->attribute($xpath, '//div[@id="new-subtitles-library"]/@data-combo'));
        self::assertSame('', $combo['value'] ?? null, 'The menu starts on no choice.');
        self::assertSame('Choose a library', $combo['placeholder'] ?? null);
        self::assertSame(
            [['value' => 'all', 'label' => 'All Libraries'], ['value' => '3', 'label' => 'Anime Shows'], ['value' => '7', 'label' => 'Chinese Shows']],
            $combo['options'] ?? null,
        );
        self::assertSame(['all'], $combo['separators'] ?? null, 'A line stands between All Libraries and the libraries.');
        self::assertSame(1, $this->nodeCount($xpath, '//button[@id="new-subtitles-list-existing" and @disabled]'), 'List Existing Subtitles waits for a choice.');
        self::assertStringEndsWith(
            'lists only the subtitles that arrive after List New Subtitles was turned on. The settings above choose which of them are listed.',
            trim((string) preg_replace('/\s+/', ' ', $this->attribute($xpath, 'string(//div[@id="new-subtitles-existing"]//span[@class="settings-row-desc"])'))),
        );
    }

    /** @param list<array{id: int, name: string}> $libraries */
    private function rendered(array $libraries): DOMXPath
    {
        $html = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views')->render('partials/settings/scanning/section-new-subtitles.php', [
            'val' => static fn(string $key): ?string => null,
            'def' => static fn(string $key): string => '1',
            'isBool' => static fn(mixed $value): bool => $value === '1',
            'toggle' => static fn(string $key, bool $on): string => '<input name="' . $key . '">',
            'adv' => static fn(string ...$keys): string => '',
            'bound' => static fn(string $key, string $side, string $fallback = ''): string => '1',
            'sectionHead' => static fn(string $id, string $actions = ''): string => '<header></header>',
            'newSubtitleLibraries' => $libraries,
            'newSubtitleLanguages' => [],
        ]);
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function nodeCount(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }

    private function attribute(DOMXPath $xpath, string $expression): string
    {
        $value = str_starts_with($expression, 'string(') ? $xpath->evaluate($expression) : $xpath->evaluate('string(' . $expression . ')');
        self::assertIsString($value);

        return $value;
    }
}
