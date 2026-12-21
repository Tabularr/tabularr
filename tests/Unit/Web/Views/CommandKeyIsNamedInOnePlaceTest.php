<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Config\CommandKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A text that names the Ctrl key takes it from `CommandKey`, or from `commandKey()` in a script,
 * because a person on a Mac holds Cmd and a Ctrl written into the text is wrong there. A click with
 * a key held is written with a plus sign, as "Ctrl+click".
 *
 * The rule is CODING_STANDARDS "The key a command is held with".
 */
#[CoversClass(CommandKey::class)]
final class CommandKeyIsNamedInOnePlaceTest extends TestCase
{
    private const string REPOSITORY = __DIR__ . '/../../../..';

    /** @var array<string, string> The files that write the key themselves, each with the reason. */
    private const array WRITES_THE_KEY = [
        'src/Web/Config/CommandKey.php' => 'It decides the key.',
        'src/Web/Config/KeyboardChord.php' => 'It holds the one spelling a saved key has on every computer.',
        'src/Web/Config/KeyboardKeyClaims.php' => 'It lists chords in that spelling and writes each through the chord reader.',
        'src/Web/Config/KeyboardShortcut.php' => 'It holds the default chords in that spelling.',
        'src/Web/Views/partials/settings/status/update-card.php' => 'Its keys are pressed in the Finder of the Mac that Tabularr runs on.',
        'web/assets/js/app/key-caps.js' => 'It reads the key the server decided.',
        'web/assets/js/app/shortcuts.js' => 'It builds a chord in the one spelling.',
    ];

    public function testNoTextOfAViewOrAScriptWritesTheKeyItself(): void
    {
        $found = [];
        $read = ['php' => 0, 'js' => 0];
        $files = (new Finder())->files()->in([self::REPOSITORY . '/src/Web', self::REPOSITORY . '/web/assets/js/app'])->name(['*.php', '*.js']);
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr((string) $file->getRealPath(), strlen((string) realpath(self::REPOSITORY)) + 1));
            $read[$file->getExtension()]++;
            $lines = self::linesThatWriteTheKey($file->getExtension(), $file->getContents());
            if (isset(self::WRITES_THE_KEY[$path])) {
                self::assertNotSame([], $lines, $path . ' no longer writes the key, so take it out of the list.');
                continue;
            }
            foreach ($lines as $line) {
                $found[] = $path . ':' . $line;
            }
        }

        self::assertGreaterThan(300, $read['php']);
        self::assertGreaterThan(150, $read['js']);
        self::assertSame([], $found, 'These texts write Ctrl or Cmd themselves. Take it from CommandKey::current() in PHP and from commandKey() in a script.');
    }

    /**
     * A click with a key held is written with a plus sign, as "Ctrl+click" and "Shift+click", as a
     * chord is, in a text of a view or a script and in the docs and the manual, because one text
     * that writes "Ctrl-click" beside another that writes "Ctrl+click" reads as two different
     * actions.
     */
    public function testAClickWithAKeyIsWrittenWithAPlusSign(): void
    {
        $keyClick = '/(?:\b(?:Ctrl|Cmd|Command|Control|Shift|Alt|Option|Meta)|>|\})-click/i';
        $found = [];
        $code = (new Finder())->files()->in([self::REPOSITORY . '/src/Web', self::REPOSITORY . '/web/assets/js/app'])->name(['*.php', '*.js']);
        $docs = (new Finder())->files()->in([self::REPOSITORY . '/docs', self::REPOSITORY . '/site/content'])->name('*.md');
        $read = 0;
        foreach ([...$code, ...$docs] as $file) {
            $read++;
            $contents = $file->getContents();
            $texts = match ($file->getExtension()) {
                'php' => self::textsOfPhp($contents),
                'js' => self::withoutComments($contents),
                default => $contents,
            };
            foreach (explode("\n", $texts) as $index => $line) {
                if (preg_match($keyClick, $line) === 1) {
                    $found[] = str_replace('\\', '/', $file->getRelativePathname()) . ':' . ($index + 1);
                }
            }
        }

        self::assertGreaterThan(1000, $read);
        self::assertSame([], $found, 'These texts write a click with a key with a hyphen. Write it with a plus sign, as Ctrl+click.');
    }

    /** @return iterable<string, array{string, string, list<int>}> */
    public static function sources(): iterable
    {
        yield 'a text of a view' => ['php', "<p>Hello</p>\n<p>Ctrl+click a row.</p>", [2]];
        yield 'a string in PHP' => ['php', "<?php\n\$a = 'Undo (Ctrl+Z)';", [2]];
        yield 'the name assistive technology reads' => ['php', '<button aria-keyshortcuts="Control+Z">', [1]];
        yield 'the key of a Mac' => ['php', '<p>Press Cmd+Z.</p>', [1]];
        yield 'a comment in PHP' => ['php', "<?php\n// Ctrl+C copies.\n/** Ctrl */", []];
        yield 'the one place' => ['php', '<p><?= ViewEscape::escape(CommandKey::current()->label()) ?>-click a row.</p>', []];
        yield 'a text of a script' => ['js', "const a = 1;\nconst b = `Use Ctrl+C.`;", [2]];
        yield 'a comment in a script' => ['js', "/**\n * Ctrl+C copies.\n */\nrun(); // Ctrl+C\n", []];
        yield 'the property of an event' => ['js', 'if (event.ctrlKey) { run(); }', []];
    }

    /** @param list<int> $lines */
    #[DataProvider('sources')]
    public function testItFindsTheKeyInATextAndNotInAComment(string $kind, string $source, array $lines): void
    {
        self::assertSame($lines, self::linesThatWriteTheKey($kind, $source));
    }

    /** @return list<int> */
    private static function linesThatWriteTheKey(string $kind, string $source): array
    {
        $texts = $kind === 'php' ? self::textsOfPhp($source) : self::withoutComments($source);
        $lines = [];
        foreach (explode("\n", $texts) as $index => $line) {
            if (preg_match('/\b(?:Ctrl|Cmd)\b|\b(?:Control|Meta)\+/', $line) === 1) {
                $lines[] = $index + 1;
            }
        }

        return $lines;
    }

    /** The markup and the strings of a PHP file, each on its own line, with everything else left out. */
    private static function textsOfPhp(string $source): string
    {
        $texts = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $texts .= $token->is([T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])
                ? $token->text
                : str_repeat("\n", substr_count($token->text, "\n"));
        }

        return $texts;
    }

    /** A script with its comments left out and its line numbers kept. */
    private static function withoutComments(string $source): string
    {
        $source = (string) preg_replace_callback(
            '~/\*.*?\*/~s',
            static fn(array $comment): string => str_repeat("\n", substr_count($comment[0], "\n")),
            $source,
        );

        return (string) preg_replace('~(?<![:"\'`\\\\])//.*$~m', '', $source);
    }
}
