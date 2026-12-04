<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Tasks\Execution\TaskRegistry;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * The Default Run Options section of Settings → Tasks, rendered with stand-ins for the
 * closures the page hands it, so each row's description is read as a person sees it.
 */
final class SettingsTasksRunOptionsTest extends TestCase
{
    /**
     * Rename in Media Managers names what waits for Ask Connections to Rescan, because "It
     * needs" left the reader to work out that "it" is the renaming, and the renaming is
     * what `GroupCompletionTracker::queueRename()` skips while that option is off.
     */
    public function testRenameInMediaManagersSaysTheRenamingWaitsForTheRescanOption(): void
    {
        self::assertSame(
            'After Sonarr or Radarr rescans, the files a task changed are renamed to the names Sonarr or Radarr suggests.'
            . ' The renaming happens only when Ask Connections to Rescan is on.',
            $this->description('Rename in Media Managers'),
        );
    }

    private function description(string $label): string
    {
        $xpath = new DOMXPath($this->document());
        $nodes = $xpath->query(
            '//div[contains(@class, "settings-row-key")][strong[normalize-space() = "' . $label . '"]]'
            . '/span[contains(@class, "settings-row-desc")]',
        );
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->count(), 'one row is named ' . $label);
        $node = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $node);

        return (string) preg_replace('/\s+/', ' ', trim($node->textContent));
    }

    private function document(): DOMDocument
    {
        $html = self::render();
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR));

        return $document;
    }

    private static function render(): string
    {
        $val = static fn(string $key): ?string => null;
        $def = static fn(string $key): string => '';
        $bound = static fn(string $key, string $which, string $fallback = ''): string => $fallback;
        $isBool = static fn(mixed $value): bool => $value === '1';
        $toggle = static fn(string $key, bool $on): string => '<input type="checkbox" name="' . $key . '">';
        $adv = static fn(string ...$keys): string => '';
        $sectionHead = static fn(string $id, string $extra = ''): string => '<h2>' . $id . '</h2>';
        $taskDefinitions = (new TaskRegistry())->all();

        ob_start();
        try {
            (static function () use ($val, $def, $bound, $isBool, $toggle, $adv, $sectionHead, $taskDefinitions): void {
                include __DIR__ . '/../../../../../src/Web/Views/partials/settings/tasks/section-run-options.php';
            })();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
