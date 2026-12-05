<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every list that shows bullets or numbers stands at the one indent `--list-indent` gives it.
 *
 * base.css sets `padding-inline-start: var(--list-indent)` on every ul and ol inside `:where()`,
 * which has no specificity, so any class that sets its own start padding wins over it. A list
 * drawn without markers, such as a list of rows or a picker, sets `list-style: none` and keeps
 * its own padding. A list with markers that sets its own start padding moves its bullets or
 * numbers away from every other list, which the tests below refuse.
 */
final class ListsWithMarkersShareOneIndentTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../../';

    /** The markup that draws a list: views, presenters, services, and the scripts that build one. */
    private const array SOURCES = ['src/Web', 'web/assets/js/app'];

    /** A declaration that sets the padding at the start of a list's lines. */
    private const string START_PADDING = '/(?:^|;)\s*(padding(?:-left|-inline-start|-inline)?)\s*:/';

    /** A declaration that takes a list's markers away. */
    private const string NO_MARKERS = '/(?:^|;)\s*list-style(?:-type)?\s*:\s*none\b/';

    /** @var array<string, list<array{selector: string, body: string}>>|null */
    private static ?array $rules = null;

    /** The token holds the indent, and base.css gives it to every ul and ol without specificity. */
    #[Test]
    public function everyListTakesTheIndentFromTheToken(): void
    {
        $tokens = (string) file_get_contents(self::ROOT . 'web/assets/css/app/tokens.css');
        self::assertMatchesRegularExpression('/--list-indent\s*:\s*2em\s*;/', $tokens);

        $base = array_filter(
            self::rules()['base.css'] ?? [],
            static fn(array $rule): bool => self::selectors($rule['selector']) === [':where(ul, ol)'],
        );
        self::assertCount(1, $base, 'base.css has one :where(ul, ol) rule.');
        self::assertMatchesRegularExpression('/(?:^|;)\s*padding-inline-start\s*:\s*var\(--list-indent\)\s*;/', array_values($base)[0]['body']);
    }

    /**
     * No rule whose subject is a list class with markers sets the padding at the start of its
     * lines, so the list keeps the indent of the token.
     */
    #[Test]
    public function noListWithMarkersSetsItsOwnIndent(): void
    {
        $markerless = self::classesWithoutMarkers();
        $indented = [];
        foreach (self::listClasses() as $class => $where) {
            if (isset($markerless[$class])) {
                continue;
            }
            foreach (self::rules() as $file => $rules) {
                foreach ($rules as $rule) {
                    foreach (self::selectors($rule['selector']) as $selector) {
                        if (preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', self::subject($selector)) === 1
                            && preg_match(self::START_PADDING, $rule['body'], $match) === 1) {
                            $indented[] = $file . ': ' . $selector . ' sets ' . $match[1] . ' on the list in ' . $where;
                        }
                    }
                }
            }
        }

        self::assertSame([], $indented, 'A list with bullets or numbers takes its indent from --list-indent, so remove its own start padding.');
    }

    /**
     * No rule whose subject is a bare ul or ol sets its start padding, unless it takes the
     * markers away too, so a list in help text or a preview stands where every other list does.
     */
    #[Test]
    public function noRuleIndentsAListByItsElement(): void
    {
        $indented = [];
        foreach (self::rules() as $file => $rules) {
            foreach ($rules as $rule) {
                foreach (self::selectors($rule['selector']) as $selector) {
                    if ($selector === ':where(ul, ol)' || preg_match('/(?<![\w.#-])(?:ul|ol)(?![\w-])/', self::subject($selector)) !== 1) {
                        continue;
                    }
                    if (preg_match(self::START_PADDING, $rule['body'], $match) === 1 && preg_match(self::NO_MARKERS, $rule['body']) !== 1) {
                        $indented[] = $file . ': ' . $selector . ' sets ' . $match[1];
                    }
                }
            }
        }

        self::assertSame([], $indented, 'A list with bullets or numbers takes its indent from --list-indent, so remove its own start padding.');
    }

    /** The scan finds the lists it is meant to check, so a parser that finds nothing fails here rather than passing. */
    #[Test]
    public function theScanFindsTheListsWithMarkers(): void
    {
        $classes = self::listClasses();
        $markerless = self::classesWithoutMarkers();

        self::assertGreaterThan(40, count($classes));
        foreach (['gate-steps', 'modal-steps', 'modal-points', 'webhook-steps', 'report-notes', 'confirm-dialog__list', 'path-mapping-report-paths'] as $class) {
            self::assertArrayHasKey($class, $classes, 'The scan finds the ' . $class . ' list.');
            self::assertArrayNotHasKey($class, $markerless, 'The ' . $class . ' list shows its markers.');
        }
        foreach (['help-list', 'step-progress', 'pm-candidates'] as $class) {
            self::assertArrayHasKey($class, $markerless, 'The ' . $class . ' list shows no markers.');
        }
    }

    /**
     * Every class on a ul or ol in the markup, with the first file that sets it. A list a script
     * builds with `createElement()` and `className`, or with `el()`, counts too.
     *
     * @return array<string, string>
     */
    private static function listClasses(): array
    {
        $classes = [];
        foreach (self::SOURCES as $source) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . $source, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['php', 'js'], true)) {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getPathname());
                $relative = substr($path, (int) strpos($path, $source));
                $text = (string) file_get_contents($path);
                $attributes = [];
                preg_match_all('/<(?:ul|ol)\b[^>]*?\bclass=\\\\?["\']([^"\'\\\\]*)/', $text, $matches);
                array_push($attributes, ...$matches[1]);
                preg_match_all('/\bel\(\s*["\'](?:ul|ol)["\']\s*,\s*(?:\{[^}]*?\bclass(?:Name)?["\']?\s*:\s*)?["\']([^"\']*)/', $text, $matches);
                array_push($attributes, ...$matches[1]);
                preg_match_all('/createElement\(\s*["\'](?:ul|ol)["\']\s*\)/', $text, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [$call, $offset]) {
                    $after = substr($text, $offset + strlen($call), 400);
                    if (preg_match('/\.className\s*=\s*["\'`]([^"\'`$]*)|\.classList\.add\(([^)]*)\)/', $after, $named) === 1) {
                        $attributes[] = str_replace(['"', "'", ','], ' ', $named[1] !== '' ? $named[1] : ($named[2] ?? ''));
                    }
                }
                foreach ($attributes as $attribute) {
                    foreach (preg_split('/\s+/', $attribute) ?: [] as $class) {
                        if (preg_match('/^[a-z][\w-]*$/', $class) === 1) {
                            $classes[$class] ??= $relative;
                        }
                    }
                }
            }
        }

        return $classes;
    }

    /**
     * The classes a rule takes the markers away from, where the class is in the rule's subject.
     *
     * @return array<string, true>
     */
    private static function classesWithoutMarkers(): array
    {
        $classes = [];
        foreach (self::rules() as $rules) {
            foreach ($rules as $rule) {
                if (preg_match(self::NO_MARKERS, $rule['body']) !== 1) {
                    continue;
                }
                foreach (self::selectors($rule['selector']) as $selector) {
                    preg_match_all('/\.([a-z][\w-]*)/', self::subject($selector), $matches);
                    foreach ($matches[1] as $class) {
                        $classes[$class] = true;
                    }
                }
            }
        }

        return $classes;
    }

    /** The last compound selector, the element the rule styles. */
    private static function subject(string $selector): string
    {
        $parts = preg_split('/\s*[>+~]\s*|\s+(?![^(]*\))/', $selector) ?: [];

        return (string) end($parts);
    }

    /** @return list<string> */
    private static function selectors(string $list): array
    {
        $selectors = [];
        foreach (preg_split('/,(?![^(]*\))/', $list) ?: [] as $selector) {
            $selectors[] = trim((string) preg_replace('/\s+/', ' ', $selector));
        }

        return $selectors;
    }

    /**
     * The app's style rules by stylesheet, each the innermost block with its selector, so a rule
     * inside a media query counts as the same rule.
     *
     * @return array<string, list<array{selector: string, body: string}>>
     */
    private static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        self::$rules = [];
        foreach (glob(self::ROOT . 'web/assets/css/app/*.css') ?: [] as $path) {
            $css = (string) preg_replace('/\/\*.*?\*\//s', '', (string) file_get_contents($path));
            preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
            foreach ($blocks as $block) {
                self::$rules[basename($path)][] = ['selector' => trim($block[1]), 'body' => ';' . $block[2]];
            }
        }

        return self::$rules;
    }
}
