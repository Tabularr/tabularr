<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The Title Tags page calls each Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby it syncs with a connection,
 * the name Settings > Connections gives it, and never an app.
 *
 * The test reads every text a person reads on the page and in its dialogs, which are the string
 * literals and the markup of its views, presenters, controllers, queries, and scripts, the
 * messages of `src/Library/TitleTags`, and the manual page that explains the page. A word "app"
 * joined to a path, a key, a class name, a variable, or a call is code, so it is left alone, and
 * so is a text that reads as no sentence, such as a key or a route. {@see self::ALLOWED} lists
 * the texts where "app" means Tabularr itself or a program in general.
 */
final class TitleTagsPageSaysConnectionTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** The files whose texts the page shows, as patterns under the repository root. */
    private const array FILES = [
        'src/Web/Views/pages/settings/tags.php',
        'src/Web/Views/partials/settings/tags/*.php',
        'src/Web/Presenters/Tag*.php',
        'src/Web/Presenters/TitleTag*.php',
        'src/Web/Controllers/TitleTag*.php',
        'src/Web/Query/Tag*.php',
        'src/Library/TitleTags/*.php',
        'src/Library/TitleTags/*/*.php',
        'web/assets/js/app/settings-title-tags*.js',
        'site/content/manual/settings/title-tags.md',
    ];

    /** Texts where "app" means Tabularr or a program in general, each with the reason. */
    private const array ALLOWED = [
        // MediaInfo's own name for the HDR10+ metadata, which a rule matches as written.
        'SMPTE ST 2094 App 4',
    ];

    /** The word "app" that stands alone, as a word a person reads rather than part of code. */
    private const string APP = '/(?<![\w\-\/.:#$\\\\])[Aa]pps?(?:\'s|’s)?(?![\w\-\/:(=\\\\])/u';

    /**
     * No text on the page calls a connection an app, because Settings > Connections is where a
     * person finds, adds, and turns on each of them.
     */
    public function testNoTextOnTheTitleTagsPageCallsAConnectionAnApp(): void
    {
        $found = [];
        foreach ($this->files() as $file) {
            foreach ($this->texts($file) as [$line, $text]) {
                if ($this->readsAsProse($text) && preg_match(self::APP, $this->withoutAllowed($text)) === 1) {
                    $found[] = substr($file, strlen(self::ROOT) + 1) . ':' . $line . '  ' . trim((string) preg_replace('/\s+/', ' ', $text));
                }
            }
        }

        self::assertSame([], $found, "These texts call a connection an app. Say connection, as Settings > Connections does, in a whole sentence:\n" . implode("\n", $found));
    }

    /** The guard finds the word in each kind of text it reads, so a scan that reads nothing cannot pass. */
    public function testTheGuardFindsTheWordInEachKindOfText(): void
    {
        self::assertSame(1, preg_match(self::APP, 'Pushes to the linked app'));
        self::assertSame(1, preg_match(self::APP, 'Send to Apps'));
        self::assertSame(1, preg_match(self::APP, 'that app’s own tag settings'));
        self::assertSame(0, preg_match(self::APP, 'import from "app/confirm"'));
        self::assertSame(0, preg_match(self::APP, 'the ttag-sync-app-when span'));
        self::assertSame(0, preg_match(self::APP, 'echo $app and more'));
        self::assertNotSame([], $this->files());
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = [];
        foreach (self::FILES as $pattern) {
            $files = [...$files, ...(glob(self::ROOT . '/' . $pattern) ?: [])];
        }

        return array_values(array_unique($files));
    }

    /**
     * The texts of one file a person can read, each with its line.
     *
     * @return list<array{int, string}>
     */
    private function texts(string $file): array
    {
        $code = (string) file_get_contents($file);

        return match (pathinfo($file, PATHINFO_EXTENSION)) {
            'md' => $this->markdownTexts($code),
            'js' => $this->scriptTexts($code),
            default => $this->phpTexts($code),
        };
    }

    /** @return list<array{int, string}> */
    private function phpTexts(string $code): array
    {
        $texts = [];
        foreach (token_get_all($code) as $token) {
            if (!is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;
            if ($id === T_INLINE_HTML) {
                foreach ($this->markupTexts($text) as $part) {
                    $texts[] = [$line, $part];
                }
            } elseif ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                foreach (str_contains($text, '<') ? $this->markupTexts($text) : [$text] as $part) {
                    $texts[] = [$line, $part];
                }
            }
        }

        return $texts;
    }

    /** @return list<array{int, string}> */
    private function scriptTexts(string $code): array
    {
        $texts = [];
        preg_match_all('/(["\'`])((?:\\\\.|(?!\1)[^\\\\])*)\1/s', $code, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($matches as $match) {
            $line = substr_count($code, "\n", 0, $match[0][1]) + 1;
            foreach (str_contains($match[2][0], '<') ? $this->markupTexts($match[2][0]) : [$match[2][0]] as $part) {
                $texts[] = [$line, $part];
            }
        }

        return $texts;
    }

    /** @return list<array{int, string}> */
    private function markdownTexts(string $code): array
    {
        $texts = [];
        $body = (string) preg_replace('/\A---\n.*?\n---\n/s', '', $code);
        $offset = substr_count($code, "\n") - substr_count($body, "\n");
        foreach (explode("\n", $body) as $i => $line) {
            // A code span, a link's target, and a page or task reference are no words a person reads as prose.
            $texts[] = [$i + 1 + $offset, (string) preg_replace(['/`[^`]*`/', '/\]\([^)]*\)/', '/\{[^}]*\}/'], ['', ']', ''], $line)];
        }

        return $texts;
    }

    /**
     * The words between the tags of a piece of markup, and the values of the attributes a person
     * reads or hears.
     *
     * @return list<string>
     */
    private function markupTexts(string $html): array
    {
        $texts = [];
        preg_match_all('/(?:aria-label|data-tooltip|placeholder|title)="([^"]*)"/', $html, $matches);
        foreach ($matches[1] as $value) {
            $texts[] = $value;
        }
        $texts[] = (string) preg_replace('/<[^>]*>/', ' ', $html);

        return $texts;
    }

    /**
     * Whether a text reads as words a person reads rather than a key, a path, a route, or a
     * query, whose table aliases may be called app.
     */
    private function readsAsProse(string $text): bool
    {
        return preg_match('/[A-Za-z][,.]? [A-Za-z]/', $text) === 1
            && preg_match('/\b(?:SELECT|INSERT|UPDATE|DELETE|FROM|JOIN|WHERE)\b/', $text) !== 1;
    }

    private function withoutAllowed(string $text): string
    {
        return str_replace(self::ALLOWED, '', $text);
    }
}
