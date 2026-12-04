<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every text of a Settings row sits in an element that gives it its kind's size, weight, and
 * color, as docs/SETTINGS_UI.md "Row recipes" sets out.
 *
 * A row's key holds its title in `<strong>`, its description in `.settings-row-desc`, and its
 * follow-up in `.settings-row-extra`, which holds a link, a button, a disclosure, or a small
 * callout and sets no font of its own. A sentence written straight into `.settings-row-extra` or
 * straight into `.settings-row-key` takes the page's body size and color, so it reads larger than
 * every description around it, as the second line of Show Paths As on Settings → Media Table did.
 *
 * The test reads each view's source rather than a rendered page, because a Settings page needs
 * a running container to render. A PHP block that echoes nothing is dropped, and an echo counts
 * as text when it writes a value or a name, through `ViewEscape::escape()` or
 * `OptionName::html()`, and as an element otherwise, such as `Callout::html()` or `Badge::html()`.
 */
final class SettingsRowTextsTakeTheirStyleTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    /** Elements that never close. */
    private const array VOID = ['br', 'hr', 'img', 'input', 'meta', 'link', 'source', 'wbr', 'col'];

    /** An echo that writes text rather than an element. */
    private const string TEXT_ECHO = '/^<\?=\s*(?:ViewEscape::escape|OptionName::html|CountFormatter::format|[\'"])/';

    /** The classes whose direct text is held, with what each may hold. */
    private const array HOLDERS = [
        'settings-row-extra' => 'a link, a button, a disclosure, or a small callout, never a bare sentence',
        'settings-row-key' => 'its title in <strong>, its description in .settings-row-desc, and its follow-up in .settings-row-extra',
    ];

    public function testNoSettingsRowHoldsBareText(): void
    {
        $findings = [];
        foreach ($this->views() as $relative => $source) {
            foreach ($this->bareTexts($source) as [$class, $line, $text]) {
                $findings[] = sprintf('%s:%d writes "%s" straight into .%s, which holds %s.', $relative, $line, $text, $class, self::HOLDERS[$class]);
            }
        }

        self::assertSame([], $findings, 'Put a description in .settings-row-desc, or an explanation in a small Callout inside .settings-row-extra, as docs/SETTINGS_UI.md "Row recipes" says.');
    }

    public function testTheGuardFindsASentenceStraightInsideAFollowUp(): void
    {
        $source = <<<'HTML'
            <div class="settings-row-key">
                <strong>Show Paths As</strong>
                <span class="settings-row-desc">The paths that Tabularr shows.</span>
                <p class="settings-row-extra" data-path-display-explainer>Server paths are shown as this server stores them (e.g. <?= ViewEscape::escape($path) ?>).</p>
            </div>
            <div class="settings-row-key">Loose sentence.<span class="settings-row-desc">Fine.</span></div>
            <div class="settings-row-extra"><?= Callout::html('Fine.', CalloutTone::Info) ?><?php // fine ?></div>
            HTML;

        self::assertSame(
            [['settings-row-extra', 4], ['settings-row-key', 6]],
            array_map(static fn(array $finding): array => [$finding[0], $finding[1]], $this->bareTexts($source)),
        );
    }

    /**
     * Each bare text a holder writes straight inside itself, with the holder's class, the line,
     * and the text.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private function bareTexts(string $source): array
    {
        // A PHP block that echoes nothing becomes white space of the same lines.
        $source = (string) preg_replace_callback('/<\?php.*?(?:\?>|$)/s', static fn(array $block): string => str_repeat("\n", substr_count($block[0], "\n")), $source);
        preg_match_all('/<\?=.*?\?>|<(\/?)([a-zA-Z][\w-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>|[^<]+|</s', $source, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        $findings = [];
        // Each open element, with the holder class it carries or null.
        $stack = [];
        foreach ($tokens as $token) {
            $whole = (string) $token[0][0];
            $offset = $token[0][1];
            $holder = $stack === [] ? null : $stack[array_key_last($stack)];
            if (str_starts_with($whole, '<?=')) {
                if ($holder !== null && preg_match(self::TEXT_ECHO, $whole) === 1) {
                    $findings[] = [$holder, $this->lineAt($source, $offset), trim($whole)];
                }
                continue;
            }
            $tag = $token[2][0] ?? null;
            if ($tag !== null) {
                $attributes = $token[3][0] ?? '';
                if (($token[1][0] ?? '') === '/') {
                    array_pop($stack);
                } elseif (!in_array(strtolower($tag), self::VOID, true) && !str_ends_with(rtrim($attributes), '/')) {
                    $stack[] = $this->holderOf($attributes);
                }
                continue;
            }
            $text = trim((string) preg_replace('/\s+/', ' ', $whole));
            if ($holder !== null && $text !== '') {
                $findings[] = [$holder, $this->lineAt($source, $offset + strspn($whole, " \t\r\n")), $text];
            }
        }

        // A holder writes the same text in one run, so the first piece of a run speaks for it.
        $runs = [];
        foreach ($findings as $finding) {
            $runs[$finding[0] . ':' . $finding[1]] ??= $finding;
        }

        return array_values($runs);
    }

    /** The holder class an element's attributes carry, or null. */
    private function holderOf(string $attributes): ?string
    {
        if (preg_match('/\bclass="([^"]*)"/', $attributes, $class) !== 1) {
            return null;
        }
        foreach (array_keys(self::HOLDERS) as $holder) {
            if (in_array($holder, preg_split('/\s+/', $class[1]) ?: [], true)) {
                return $holder;
            }
        }

        return null;
    }

    private function lineAt(string $source, int $offset): int
    {
        return substr_count($source, "\n", 0, $offset) + 1;
    }

    /**
     * Every view that draws a Settings row, by its path under src/Web/Views.
     *
     * @return array<string, string>
     */
    private function views(): array
    {
        $views = [];
        $root = (string) realpath(self::VIEWS);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            $path = $file->getPathname();
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (str_contains($source, 'settings-row-extra') || str_contains($source, 'settings-row-key')) {
                $views[str_replace('\\', '/', substr($path, strlen($root) + 1))] = $source;
            }
        }
        ksort($views);
        self::assertNotSame([], $views);

        return $views;
    }
}
