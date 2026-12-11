<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A badge, a status line, an empty state, a callout and an alert chip come from their presenter or their script factory.
 *
 * A view that writes `class="badge` by hand drifts from the presenter, which is how the live
 * pills lost their green dot. This reads the view and script sources and refuses a class
 * literal that names one of these components, outside the factories that build them. An alert
 * chip has no script factory, because no script draws one.
 */
final class ComponentMarkupComesFromItsPresenterTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';
    private const string SCRIPTS_DIR = __DIR__ . '/../../../../web/assets/js/app';

    /** Each component's class, and where its markup comes from. */
    private const array COMPONENTS = [
        'badge' => 'App\Web\Presenters\Badge::html() or open(), or badgeHtml() and badgeClass() in app/badge',
        'inline-status' => 'App\Web\Presenters\InlineStatus::html(), or inlineStatusHtml() and setInlineStatus() in app/inline-status',
        'empty-state' => 'App\Web\Presenters\EmptyState::html(), line(), loading() or open(), or the functions in app/empty-state',
        'callout' => 'App\Web\Presenters\Callout::html(), or open() and close(), or StatusCallout, or calloutHtml(), setCallout() and setCalloutText() in app/callout',
        'alert-chip' => 'App\Web\Presenters\AlertChip::state(), note() or opener()',
    ];

    /** The script factories, which alone spell the classes out. */
    private const array FACTORIES = ['badge.js', 'inline-status.js', 'empty-state.js', 'callout.js'];

    /**
     * A class attribute, a `className` assignment or a `classList` call, up to its closing quote.
     * The attribute name is matched whole, so `data-reveal-class` is not one.
     */
    private const string CLASS_LITERAL = '/(?:(?<![\w-])class\s*=\s*|\bclassName\s*=\s*|\bclassList\s*\.\s*(?:add|toggle)\(\s*)(["\'`])(.*?)\1/s';

    public function testNoViewWritesAComponentClass(): void
    {
        $files = self::files(self::VIEWS_DIR, 'php');
        self::assertGreaterThan(100, count($files), 'The view scan found too few views, so it checks nothing.');

        self::assertSame([], self::offenders($files), self::message('views'));
    }

    public function testNoScriptOutsideTheFactoriesWritesAComponentClass(): void
    {
        $files = array_values(array_filter(
            self::files(self::SCRIPTS_DIR, 'js'),
            static fn(string $file): bool => !in_array(basename($file), self::FACTORIES, true),
        ));
        self::assertGreaterThan(100, count($files), 'The script scan found too few scripts, so it checks nothing.');

        self::assertSame([], self::offenders($files), self::message('scripts'));
    }

    #[DataProvider('literalProvider')]
    public function testTheScanReadsEachSpelling(string $source, bool $offends): void
    {
        self::assertSame($offends, self::offendersIn('sample', $source) !== [], $source);
    }

    /** @return array<string, array{string, bool}> */
    public static function literalProvider(): array
    {
        return [
            'an attribute' => ['<span class="badge badge--muted">Off</span>', true],
            'a class built after the name' => ['<span class="badge<?= $tone ?>">On</span>', true],
            'the component after a hook' => ["<div class='hook empty-state'></div>", true],
            'a className assignment' => ['el.className = "inline-status inline-status--sm";', true],
            'a classList call' => ['el.classList.add("empty-state");', true],
            'a template literal' => ['el.className = `badge ${tone}`;', true],
            'an element class' => ['<span class="badge__label"></span>', false],
            'a modifier alone' => ['<span class="hook badge--wrap"></span>', false],
            'a longer name' => ['<span class="badge-count"></span>', false],
            'a data attribute' => ['<div data-reveal-class="badge"></div>', false],
            'a presenter call' => ["<?= Badge::html('On', extra: 'hook') ?>", false],
        ];
    }

    /**
     * Each class literal that names a component, as `file:line class`.
     *
     * @param list<string> $files
     * @return list<string>
     */
    private static function offenders(array $files): array
    {
        $offenders = [];
        foreach ($files as $file) {
            $offenders = [...$offenders, ...self::offendersIn(self::relative($file), (string) file_get_contents($file))];
        }

        return $offenders;
    }

    /** @return list<string> */
    private static function offendersIn(string $label, string $source): array
    {
        if (preg_match_all(self::CLASS_LITERAL, $source, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
            return [];
        }
        $offenders = [];
        foreach ($matches as $match) {
            foreach (array_keys(self::COMPONENTS) as $class) {
                if (preg_match('/(?<![\w-])' . preg_quote($class, '/') . '(?![\w-])/', $match[2][0]) === 1) {
                    $offenders[] = $label . ':' . (substr_count($source, "\n", 0, $match[0][1]) + 1) . ' ' . $class;
                }
            }
        }

        return $offenders;
    }

    private static function message(string $where): string
    {
        $lines = [];
        foreach (self::COMPONENTS as $class => $source) {
            $lines[] = "`{$class}` comes from {$source}.";
        }

        return "These {$where} write a component class by hand. " . implode(' ', $lines)
            . ' See the component catalog in docs/STYLE_GUIDELINES.md.';
    }

    /** @return list<string> */
    private static function files(string $directory, string $extension): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === $extension) {
                $found[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($found);

        return $found;
    }

    private static function relative(string $file): string
    {
        $root = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../../..')) . '/';
        $real = str_replace('\\', '/', (string) realpath($file));

        return str_starts_with($real, $root) ? substr($real, strlen($root)) : basename($file);
    }
}
