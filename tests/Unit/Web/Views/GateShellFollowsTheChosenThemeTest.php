<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The pages drawn through layout-gate.php follow the theme a person chose, or the browser's
 * light or dark setting when the browser holds no choice.
 *
 * The shell is drawn while the database cannot be read, such as during the five to ten minutes
 * a large library's database takes to update, so it cannot ask the database which theme the
 * person chose. The other pages keep that choice in the browser's storage under one key, and
 * the shell's first script reads it before anything is painted, so the page never shows one
 * theme and then turns to another. Without a remembered choice the shell's own attribute is the
 * Auto theme, which follows `prefers-color-scheme`.
 */
final class GateShellFollowsTheChosenThemeTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    #[Test]
    public function theShellFollowsTheBrowserUntilAScriptReadsTheChoice(): void
    {
        self::assertMatchesRegularExpression('~<html lang="en" data-theme="auto">~', $this->shell());
    }

    /**
     * Every theme on disk is in the cascade, light first, because the script may pick any of
     * them after the stylesheets were named, and light.css is the `:root` fallback the others
     * override by coming later.
     */
    #[Test]
    public function everyThemeOnDiskIsLoadedWithLightFirst(): void
    {
        preg_match_all('~/assets/css/themes/([\w-]+)\.css~', $this->shell(), $themes);

        $files = glob(self::ROOT . '/web/assets/css/themes/*.css');
        $onDisk = array_map(static fn(string $file): string => basename($file, '.css'), is_array($files) ? $files : []);
        self::assertContains('auto', $onDisk);
        self::assertSame('light', $themes[1][0] ?? null);
        $loaded = $themes[1];
        sort($loaded);
        sort($onDisk);
        self::assertSame($onDisk, $loaded);
    }

    /**
     * The script comes before the stylesheets and before the body, so the attribute is set
     * before the first paint, and it carries the request's nonce, or the policy refuses it.
     */
    #[Test]
    public function theFirstScriptReadsTheRememberedThemeBeforeTheStylesheets(): void
    {
        $shell = $this->shell();

        $script = strpos($shell, '<script nonce="the-nonce" id="gate-theme">');
        $style = strpos($shell, '<style nonce="the-nonce" id="gate-cascade">');
        self::assertIsInt($script, 'The shell carries no script that reads the remembered theme.');
        self::assertIsInt($style);
        self::assertLessThan($style, $script);
        self::assertLessThan(strpos($shell, '<body'), $script);

        $body = (string) substr($shell, $script, (int) strpos($shell, '</script>', $script) - $script);
        self::assertStringContainsString('localStorage.getItem("tabularr-theme")', $body);
        self::assertStringContainsString('setAttribute("data-theme"', $body);
        // Only a theme the shell loaded is applied, so a theme deleted since it was chosen
        // leaves the page on Auto rather than on no theme at all.
        self::assertMatchesRegularExpression('~\["light","auto","dark"[^\]]*\]\.indexOf\(t\)~', $body);
    }

    /** The page that writes the choice and the shell that reads it name the same key. */
    #[Test]
    public function theKeyIsTheOneTheOtherPagesWrite(): void
    {
        $module = (string) file_get_contents(self::ROOT . '/web/assets/js/app/theme-switch.js');

        self::assertMatchesRegularExpression('~export const REMEMBERED_THEME_KEY = "tabularr-theme";~', $module);
    }

    private function shell(): string
    {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = self::ROOT . '/web';
        try {
            return (new CheckedViewRenderer(self::ROOT . '/src/Web/Views'))->render('layout-gate.php', ['pageTitle' => 'Updating the database', 'contentHtml' => '', 'refreshSeconds' => 0, 'cspNonce' => 'the-nonce']);
        } finally {
            if ($documentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $documentRoot;
            }
        }
    }
}
