<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;
use Tests\Support\Web\NativeTitleScanner;

/**
 * No view and no presenter writes a native `title`, except through `ValueTitle`.
 *
 * The browser shows a native `title` late, in its own font, on one unstyled line, and never on
 * a keyboard focus, so help goes in a `data-tooltip` or a help icon, and a native `title` is
 * only for a value a reader sees clipped. `ValueTitle` writes that one with the
 * `data-title-value` mark beside it. The guard reads where a `title` is written, never what it
 * says, so it knows no message. NativeTitleScanner says which shapes it reads, and the
 * `tabularr/no-native-title` lint rule is the same guard for the scripts.
 * docs/STYLE_GUIDELINES.md "Help tooltip" has the rule.
 */
#[ReadsFolders('src/Web')]
final class NativeTitleGuardTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';
    private const string FIXTURES = __DIR__ . '/data/native-title';

    /** The one class that writes a native title and its mark. */
    private const string HELPER = 'src/Web/Presenters/ValueTitle.php';

    /**
     * The walk reads every PHP file under src/Web and the few outside it that escape markup,
     * so fewer than this is a walk that lost a folder.
     */
    private const int MIN_FILES = 1200;

    public function testNoViewOrPresenterWritesANativeTitle(): void
    {
        $findings = $this->scanTree(new NativeTitleScanner());

        self::assertSame(
            [],
            $findings,
            "A native title shows late and unstyled. Move help to a data-tooltip or a help icon, "
            . "and write a clipped value's title through ValueTitle:\n  " . NativeTitleScanner::describe($findings),
        );
    }

    public function testTheWalkReadsTheWholeTree(): void
    {
        $scanner = new NativeTitleScanner();
        $this->scanTree($scanner);

        self::assertGreaterThanOrEqual(self::MIN_FILES, $scanner->filesRead());
    }

    public function testTheScanFindsEachShapeInAView(): void
    {
        $this->assertFindsTheMarkedLines(self::FIXTURES . '/shapes.phtml');
    }

    public function testTheScanFindsEachShapeInAPresenter(): void
    {
        $this->assertFindsTheMarkedLines(self::FIXTURES . '/presenter.phtml');
    }

    public function testTheHelperIsTheOneFileLeftOut(): void
    {
        $findings = (new NativeTitleScanner())->scanFile(self::ROOT . '/' . self::HELPER, self::HELPER);

        self::assertNotSame([], $findings, 'ValueTitle writes a title, so the scan must see it there');
    }

    private function assertFindsTheMarkedLines(string $path): void
    {
        $marked = [];
        foreach (explode("\n", (string) file_get_contents($path)) as $index => $line) {
            if (preg_match('/native-title(?: -->| \?>)?\s*$/', $line) === 1) {
                $marked[] = $index + 1;
            }
        }
        self::assertNotSame([], $marked, $path . ' marks no line');

        $findings = (new NativeTitleScanner())->scanFile($path, basename($path));
        $reported = array_values(array_unique(array_map(static fn(array $f): int => $f['line'], $findings)));
        sort($reported);

        self::assertSame($marked, $reported, NativeTitleScanner::describe($findings));
    }

    /** Whether a PHP source escapes markup, which a class outside src/Web does when it writes some. */
    private static function escapesHtml(string $source): bool
    {
        return str_contains($source, 'htmlspecialchars(') || str_contains($source, 'ViewEscape::');
    }

    /**
     * @return list<array{file: string, line: int, kind: string, text: string}>
     */
    private function scanTree(NativeTitleScanner $scanner): array
    {
        $base = str_replace('\\', '/', (string) realpath(self::ROOT)) . '/';
        $paths = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/src'));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', (string) $file->getRealPath());
            $relative = substr($path, strlen($base));
            // Outside src/Web, a class writes markup only when it escapes it, and the rest hold
            // command arguments and log lines such as `title="%s"`, which are not attributes.
            if (!str_starts_with($relative, 'src/Web/') && !self::escapesHtml((string) file_get_contents($path))) {
                continue;
            }
            $paths[$relative] = $path;
        }
        ksort($paths);

        $findings = [];
        foreach ($paths as $relative => $path) {
            if ($relative === self::HELPER) {
                continue;
            }
            $findings = array_merge($findings, $scanner->scanFile($path, $relative));
        }

        return $findings;
    }
}
