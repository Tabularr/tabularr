<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * A native select draws its chevron in a cell as wide as the combobox's toggle, so a select
 * and a combobox side by side in a dialog end in the same chevron. The browser's own arrow sits
 * a few pixels from the border whatever the padding says, which put the New Order chevron of
 * Set Episode Order in Plex against its right edge.
 */
#[ReadsFolders('web/assets/js')]
final class SelectDrawsTheComboboxChevronTest extends TestCase
{
    private const string FORMS = 'web/assets/css/app/forms.css';
    private const string COMBOBOX = 'web/assets/css/app/combobox.css';

    /** @return iterable<string, array{string, string, string}> the select's selector, the toggle's, and the input's */
    public static function sizes(): iterable
    {
        yield 'the default size' => ['select.control', '.combobox-toggle', '.combobox .combobox-input'];
        yield 'the small size' => ['select.control.control--sm', '.combobox--sm .combobox-toggle', '.combobox--sm .combobox-input'];
    }

    #[DataProvider('sizes')]
    public function testTheChevronCellIsAsWideAsTheToggle(string $select, string $toggle, string $input): void
    {
        self::assertSame(self::declaration(self::COMBOBOX, $toggle, 'width'), self::declaration(self::FORMS, $select, '--ctl-chevron-cell'));
        $cell = (int) self::declaration(self::COMBOBOX, $toggle, 'width');
        self::assertSame(self::declaration(self::COMBOBOX, $input, 'padding-right'), ($cell + 2) . 'px', 'the combobox keeps 2px of slack past its toggle');
    }

    public function testTheSelectDrawsItsOwnChevronInTheCell(): void
    {
        self::assertSame('none', self::declaration(self::FORMS, 'select.control', 'appearance'));
        self::assertSame('calc(var(--ctl-chevron-cell) + 2px)', self::declaration(self::FORMS, 'select.control', 'padding-right'));
        self::assertSame('calc(var(--ctl-chevron-cell) + 2px)', self::declaration(self::FORMS, 'select.control.control--sm', 'padding-right'));
        self::assertStringContainsString('var(--text) calc', self::declaration(self::FORMS, 'select.control', 'background-image'), 'the strokes take the color of the combobox chevron');
    }

    /**
     * A rule that styles every select of a container leaves a `.control` select to forms.css,
     * because a `background` or `padding` shorthand there replaces the chevron and its cell
     * while the select keeps `appearance: none`, so the select shows no arrow at all. Such a
     * rule outranks forms.css when it sits in a later stylesheet of the same layer or in a later
     * layer, as `.shared-builder-row select` did for the sort rules of the track preset builder.
     */
    public function testNoRuleForEverySelectReplacesTheChevronOfAControlSelect(): void
    {
        $found = [];
        foreach (glob(dirname(__DIR__, 4) . '/web/assets/css/app/*.css') ?: [] as $path) {
            if (str_ends_with($path, '/forms.css')) {
                continue;
            }
            $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($path));
            preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
            foreach ($blocks as [, $list, $body]) {
                if (preg_match('/(?:^|;)\s*(?:background|padding):/', $body) !== 1) {
                    continue;
                }
                foreach (explode(',', $list) as $selector) {
                    $selector = (string) preg_replace('/\s+/', ' ', trim($selector));
                    if (preg_match('/(?:^|[\s>+~])select(?![\w-])/', $selector) === 1 && !str_contains($selector, ':not(.control)')) {
                        $found[] = basename($path) . ': ' . $selector;
                    }
                }
            }
        }

        self::assertSame([], $found);
    }

    /**
     * Every select in a view or a script takes Tabularr's standard dropdown style, `control`, so
     * it draws the combobox chevron in its cell rather than the browser's own arrow, which sits
     * against the border and lines up with nothing beside it. The Upload step of Edit Subtitles,
     * the picker of a received subtitle, and the custom rules of the Tracks Preset Builder once
     * drew the browser's arrow, because their selects carried no such class.
     */
    public function testEverySelectTakesTheStandardDropdownStyle(): void
    {
        $root = dirname(__DIR__, 4);
        $files = [...self::filesUnder($root . '/src', 'php'), ...self::filesUnder($root . '/web/assets/js', 'js')];
        self::assertGreaterThan(100, count($files), 'the scan must reach the views and the scripts');

        $found = [];
        foreach ($files as $path) {
            foreach (self::selectTags(self::withoutComments($path)) as $line => $tag) {
                $classes = preg_match('/\bclass=(["\'])(.*?)\1/s', $tag, $match) === 1 ? preg_split('/\s+/', trim($match[2])) : [];
                if (!in_array('control', $classes ?: [], true)) {
                    $found[] = substr($path, strlen($root) + 1) . ':' . $line;
                }
            }
        }
        $planted = self::selectTags('<select class="form-control" name="a"><?= $x ?></select>' . "\n" . '<select id="<?= $id ?>" class="control control--sm">');

        self::assertSame([1 => '<select class="form-control" name="a">', 2 => '<select id="<?= $id ?>" class="control control--sm">'], $planted, 'the scan reads a tag whose attributes hold PHP');
        self::assertSame([], $found, 'Each select carries `control control--sm`, or `control` at the default size.');
    }

    /**
     * A state or a size of `.control` in forms.css sets a background color, never the
     * `background` shorthand, because the shorthand also clears the background image that draws
     * a select's chevron, so a select marked modified would lose its arrow.
     */
    public function testNoStateOfAControlReplacesTheChevronOfASelect(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::FORMS));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        $found = [];
        foreach ($blocks as [, $list, $body]) {
            foreach (explode(',', $list) as $selector) {
                $selector = (string) preg_replace('/\s+/', ' ', trim($selector));
                if (str_contains($selector, '.control.') && preg_match('/(?:^|;)\s*background:/', $body) === 1) {
                    $found[] = $selector;
                }
            }
        }

        self::assertSame([], $found);
        self::assertSame('var(--modified-bg)', self::declaration(self::FORMS, '.control.is-modified', 'background-color'));
    }

    /**
     * Each `<select ...>` tag of a source, by the line it starts on. A `>` inside `?>`, `=>` or
     * `->` belongs to PHP within the tag and does not end it.
     *
     * @return array<int, string>
     */
    private static function selectTags(string $source): array
    {
        preg_match_all('/<select\b(?:[^>]|(?<=[?=-])>)*>/s', $source, $matches, PREG_OFFSET_CAPTURE);
        $tags = [];
        foreach ($matches[0] as [$tag, $offset]) {
            $tags[substr_count(substr($source, 0, $offset), "\n") + 1] = (string) preg_replace('/\s+/', ' ', $tag);
        }

        return $tags;
    }

    /** A source with its comments blanked and its lines kept, so a comment that names `<select>` is not a select. */
    private static function withoutComments(string $path): string
    {
        $source = (string) file_get_contents($path);
        $blank = static fn(string $text): string => (string) preg_replace('/[^\n]/', ' ', $text);
        if (str_ends_with($path, '.php')) {
            $out = '';
            foreach (token_get_all($source) as $token) {
                $out .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? $blank($token[1]) : $token[1]) : $token;
            }

            return $out;
        }

        return (string) preg_replace_callback('~/\*.*?\*/|(?<![:"\'\\\\])//[^\n]*~s', static fn(array $match): string => $blank($match[0]), $source);
    }

    /** @return list<string> */
    private static function filesUnder(string $directory, string $extension): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === $extension) {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($files);

        return $files;
    }

    /** The value of the last block of the stylesheet that names the selector and gives the property. */
    private static function declaration(string $stylesheet, string $selector, string $property): string
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . $stylesheet));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        $value = '';
        foreach ($blocks as [, $list, $body]) {
            $names = array_map(static fn(string $one): string => (string) preg_replace('/\s+/', ' ', trim($one)), explode(',', $list));
            if (in_array($selector, $names, true) && preg_match('/(?:^|;)\s*' . preg_quote($property, '/') . ':\s*([^;]+)/', $body, $match) === 1) {
                $value = (string) preg_replace('/\s+/', ' ', trim($match[1]));
            }
        }

        return $value;
    }
}
