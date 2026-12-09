<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * No source of the web app, its views, presenters, controllers, and services under `src/Web` and
 * its scripts, draws a control whose menu or picker the browser or the operating system draws: a
 * `<select>`, a `<datalist>`, or an `<input>` of type `date`, `time`, `datetime-local`, `month`,
 * `week`, or `color`.
 *
 * Such a menu does not match the app, differs between browsers and the desktop app, and cannot
 * be styled or placed, so a list a person picks from is Tabularr's combobox (`ComboField` in a
 * view, `createComboBox()` in a script) and a date or a time is Tabularr's date field
 * (`DateField` in a view, `dateFieldHtml()` in a script). docs/CODING_STANDARDS.md "Tabularr
 * draws its own menus" states the rule. The scan reads the markup a source writes, in any case as
 * HTML does, and a `createElement()`, a `.type =` or `["type"] =`, a `setAttribute("type", ...)`,
 * or an `Object.assign()` with a `type` that builds one in a script, with the comments blanked,
 * because a comment may name the control it replaces. A script that builds a control from a name
 * it computes at run time is past what a scan of the source can read.
 */
#[ReadsFolders('src/Web', 'web/assets/js/app', 'web/assets/css')]
final class NoBrowserDrawnMenusTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** The input types whose picker the browser or the operating system draws. */
    private const string PICKER_TYPES = 'date|time|datetime-local|month|week|color';

    public function testNoViewPresenterOrScriptDrawsABrowserMenu(): void
    {
        $files = [
            ...self::filesUnder('src/Web', 'php'),
            ...self::filesUnder('web/assets/js/app', 'js'),
        ];
        self::assertGreaterThan(300, count($files), 'The scan reaches the views, the presenters, the controllers, the services, and the scripts.');

        $found = [];
        foreach ($files as $relative) {
            foreach (self::findings(self::withoutComments($relative, (string) file_get_contents(self::ROOT . '/' . $relative))) as $line => $what) {
                $found[] = "$relative:$line  $what";
            }
        }

        self::assertSame([], $found, "A list a person picks from is Tabularr's combobox, and a date or a time is Tabularr's date field.");
    }

    /**
     * No stylesheet styles a `select`, because nothing draws one, so a rule for it styles a control
     * the app never shows and keeps alive a look, such as a chevron drawn in a select's background,
     * that the combobox has taken over. A selector that names `select` beside other controls keeps
     * the others and drops `select`. `user-select` is a property and not a selector, so it is left
     * alone.
     */
    public function testNoStylesheetStylesASelect(): void
    {
        $files = self::filesUnder('web/assets/css', 'css');
        self::assertGreaterThan(50, count($files), 'The scan reaches the stylesheets.');

        $found = [];
        foreach ($files as $relative) {
            // A comment is blanked to spaces with its line breaks kept, so a comment that names a
            // select is not a rule and every line number stays true.
            $css = (string) preg_replace_callback('~/\*.*?\*/~s', static fn(array $comment): string => (string) preg_replace('/[^\n]/', ' ', $comment[0]), (string) file_get_contents(self::ROOT . '/' . $relative));
            preg_match_all('/([^{};]+)\{/', $css, $blocks, PREG_OFFSET_CAPTURE);
            foreach ($blocks[1] as [$selectors, $offset]) {
                if (preg_match('/(?<![\w-])select(?![\w-])/', $selectors) === 1) {
                    $start = $offset + strlen($selectors) - strlen(ltrim($selectors));
                    $found[] = $relative . ':' . (substr_count(substr($css, 0, $start), "\n") + 1) . '  ' . (string) preg_replace('/\s+/', ' ', trim($selectors));
                }
            }
        }

        self::assertSame([], $found, 'Nothing draws a select, so no stylesheet styles one.');
    }

    /**
     * Each way of drawing a browser menu that the scan catches, planted in a source, so the scan
     * is proved to find it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function planted(): iterable
    {
        yield 'a select in a view' => ["<label>Mode <select name=\"mode\" class=\"control\"><?= \$options ?></select></label>", '<select'];
        yield 'a select whose attributes hold PHP' => ["<select id=\"<?= \$id ?>\"\n    data-x=\"<?= \$a->b ?>\">", '<select'];
        yield 'a datalist' => ['<input list="paths"><datalist id="paths"></datalist>', '<datalist'];
        yield 'a date input' => ['<input type="date" name="when">', 'type="date"'];
        yield 'a time input with the type after other attributes' => ["<input class=\"control\"\n    name=\"at\" type='time'>", "type='time'"];
        yield 'an unquoted datetime-local input' => ['<input type=datetime-local name="x">', 'type=datetime-local'];
        yield 'a month input' => ['<input name="m" type="month">', 'type="month"'];
        yield 'a week input' => ['<input type="week">', 'type="week"'];
        yield 'a color input' => ['html += `<input type="color" value="${color}">`;', 'type="color"'];
        yield 'a select a script creates' => ['const list = document.createElement("select");', 'createElement("select")'];
        yield 'a datalist a script creates' => ["const list = document.createElement('datalist');", "createElement('datalist')"];
        yield 'an input a script turns into a date picker' => ['input.type = "date";', '.type = "date"'];
        yield 'an input a script turns into a color picker by its attribute' => ['input.setAttribute("type", "color");', 'setAttribute("type", "color")'];
        yield 'a select a script creates by its name in capitals' => ['const list = document.createElement("SELECT");', 'createElement("SELECT")'];
        yield 'a select written in capitals' => ['html += "<SELECT name=\\"x\\">";', '<SELECT'];
        yield 'an input a script turns into a date picker through brackets' => ["input['type'] = 'date';", "['type'] = 'date'"];
        yield 'an input a script builds with its type assigned at once' => ['Object.assign(input, {type: "time", value: "10:00"});', 'type: "time"'];
    }

    #[DataProvider('planted')]
    public function testTheScanFindsAPlantedBrowserMenu(string $source, string $expected): void
    {
        $findings = self::findings($source);

        self::assertCount(1, $findings, 'The scan finds the one planted control.');
        self::assertStringContainsString($expected, (string) reset($findings));
    }

    public function testTheScanLeavesTabularrsOwnControlsAndCommentsAlone(): void
    {
        $php = "<?php\n/** Stands in for a <select> and an <input type=\"date\">. */\n?>\n"
            . "<?= ComboField::html(\$options, \$value, ['name' => 'mode']) ?>\n"
            . "<input type=\"text\" name=\"when\"><input type=\"checkbox\" data-time=\"1\"><input type=\"datetime\">\n"
            . "<div data-selected=\"1\" class=\"date-field\" data-date-field=\"date\"></div>";
        $script = "// A native <select> once stood here, and createElement(\"select\") built it.\n"
            . "/* input.type = \"date\" */\n"
            . "const box = document.createElement(\"input\");\nbox.type = \"text\";\n"
            . "const field = dateFieldHtml({kind: \"date\"});\nconst url = \"https://example.com/select\";";

        self::assertSame([], self::findings(self::withoutComments('view.php', $php)));
        self::assertSame([], self::findings(self::withoutComments('script.js', $script)));
    }

    /**
     * Each browser menu a source draws, by the line it starts on.
     *
     * @return array<int, string>
     */
    private static function findings(string $source): array
    {
        $patterns = [
            /* A `>` after `?`, `=`, or `-` closes PHP inside the tag or is an arrow of it, and does
               not end the tag. HTML reads a tag's name and a type in any case, so the patterns
               do as well. */
            '/<(?:select|datalist)\b(?:[^>]|(?<=[?=-])>)*>/si',
            '/<input\b(?:[^>]|(?<=[?=-])>)*?\btype\s*=\s*(["\']?)(?:' . self::PICKER_TYPES . ')\1(?![\w-])(?:[^>]|(?<=[?=-])>)*>/si',
            '/\bcreateElement\(\s*(["\'`])(?:select|datalist)\1\s*\)/i',
            '/(?:\.type|\[\s*(["\'`])type\1\s*\])\s*=\s*(["\'`])(?:' . self::PICKER_TYPES . ')\2/i',
            '/\bsetAttribute\(\s*(["\'`])type\1\s*,\s*(["\'`])(?:' . self::PICKER_TYPES . ')\2\s*\)/i',
            '/\bObject\.assign\(\s*[\w.]+\s*,\s*\{[^}]*?\btype\s*:\s*(["\'`])(?:' . self::PICKER_TYPES . ')\1/i',
        ];
        $found = [];
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$text, $offset]) {
                $found[substr_count(substr($source, 0, $offset), "\n") + 1] = (string) preg_replace('/\s+/', ' ', $text);
            }
        }
        ksort($found);

        return $found;
    }

    /** A source with its comments blanked and its lines kept, so a comment that names a `<select>` is not one. */
    private static function withoutComments(string $relative, string $source): string
    {
        $blank = static fn(string $text): string => (string) preg_replace('/[^\n]/', ' ', $text);
        if (str_ends_with($relative, '.php')) {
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
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/' . $directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === $extension) {
                $path = str_replace('\\', '/', $file->getPathname());
                $files[] = $directory . substr($path, (int) strpos($path, '/' . $directory . '/') + strlen($directory) + 1);
            }
        }
        sort($files);

        return $files;
    }
}
