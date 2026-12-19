<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Backup\SetAsideFile;
use App\Backup\SetAsideFolder;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The card of set-aside files on Settings > Backups: one row for each file with what it was, the
 * date it was set aside, its size, and a Delete that asks first, and nothing at all when there are none.
 */
final class SetAsideFilesCardTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
    }

    public function testEachSetAsideFileIsARowWithItsDelete(): void
    {
        $xpath = $this->xpath([
            new SetAsideFile(SetAsideFolder::Databases, 'tabularr.db.set-aside-20261219-000021', 'tabularr.db', '2026-12-19 00:00:21', 7_280_000_000),
            new SetAsideFile(SetAsideFolder::Data, 'config.json.set-aside-20261219-000021', 'config.json', '2026-12-19 00:00:21', 4_000),
        ]);

        self::assertSame('', self::text($xpath, 'string(//div[@id="set-aside-files"]/@hidden)'));
        self::assertSame(2, self::nodes($xpath, 'count(//tbody/tr)'));
        self::assertStringContainsString('A copy of the library database', self::text($xpath, 'string(//tbody/tr[1])'));
        self::assertStringContainsString('A copy of the settings file', self::text($xpath, 'string(//tbody/tr[2])'));

        $delete = '//tbody/tr[1]//button[normalize-space()="Delete"]';
        self::assertSame('{"folder":"databases","name":"tabularr.db.set-aside-20261219-000021"}', self::text($xpath, 'string(' . $delete . '/@hx-vals)'));
        self::assertSame(
            'This deletes tabularr.db.set-aside-20261219-000021, the copy of the library database that Tabularr set aside. It may be the only copy of what a newer version of Tabularr recorded, and deleting it cannot be undone.',
            self::text($xpath, 'string(' . $delete . '/@hx-confirm)'),
        );
        self::assertSame('danger', self::text($xpath, 'string(' . $delete . '/@data-confirm-variant)'));
        self::assertStringStartsWith('2 set-aside files, ', trim(self::text($xpath, 'string(//div[contains(@class, "data-table-foot")])')));
    }

    /** With none, the card is there to be drawn again in place and shows nothing. */
    public function testNoSetAsideFileShowsNothing(): void
    {
        $xpath = $this->xpath([]);

        self::assertSame(1, self::nodes($xpath, 'count(//div[@id="set-aside-files"][@hidden])'));
        self::assertSame('', trim(self::text($xpath, 'string(//div[@id="set-aside-files"])')));
    }

    /** A delete the file system refused says why above the list. */
    public function testARefusedDeleteSaysWhy(): void
    {
        $xpath = $this->xpath([], 'Tabularr could not delete x, because the system said: Permission denied.');

        self::assertSame(0, self::nodes($xpath, 'count(//div[@id="set-aside-files"][@hidden])'));
        self::assertStringContainsString('Permission denied', self::text($xpath, 'string(//*[@role="alert"])'));
    }

    private static function text(DOMXPath $xpath, string $expression): string
    {
        $value = $xpath->evaluate($expression);
        self::assertIsString($value);

        return $value;
    }

    private static function nodes(DOMXPath $xpath, string $expression): int
    {
        $value = $xpath->evaluate($expression);
        self::assertIsFloat($value);

        return max(0, (int) $value);
    }

    /** @param list<SetAsideFile> $files */
    private function xpath(array $files, string $problem = ''): DOMXPath
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $this->renderer->render('partials/settings/backups/set-aside-files.php', ['files' => $files, 'problem' => $problem]));

        return new DOMXPath($document);
    }
}
