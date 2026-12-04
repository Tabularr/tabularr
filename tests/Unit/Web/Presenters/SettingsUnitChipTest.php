<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Execution\Models\MasterOptions;
use App\Web\Presenters\SettingsUnitChip;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The unit chip is a *label* of a number field, not a value in it, and it sits
 * on the far right so it does not float in the spinner's hover-only gutter.
 * The assertions below pin those facts. The chip submitting, and the
 * stylesheet parking it at the trailing padding instead of inset by the
 * arrows. Because both fail silently on screen.
 */
final class SettingsUnitChipTest extends TestCase
{
    #[Test]
    public function itRendersTheUnitAsTheAffixUnitRatherThanFieldContent(): void
    {
        $html = SettingsUnitChip::html('MB');

        self::assertSame('<span class="control-affix-unit">MB</span>' . "\n", $html);
        self::assertStringNotContainsString('<input', $html);
        self::assertStringNotContainsString('name=', $html);
    }

    /**
     * A field whose 0 means something of its own, such as a time limit whose 0 means no limit,
     * says that meaning in the chip while it holds 0, and the chip carries the unit and the
     * label so `app/control-affix` keeps it in step with what is typed.
     */
    #[Test]
    public function itSaysTheZeroLabelInPlaceOfTheUnitWhileTheFieldHoldsZero(): void
    {
        self::assertSame(
            '<span class="control-affix-unit" data-unit="seconds" data-zero-label="No Limit">No Limit</span>' . "\n",
            SettingsUnitChip::withZeroLabel('seconds', MasterOptions::UNLIMITED_LABEL, '0'),
        );
        self::assertStringContainsString('>seconds</span>', SettingsUnitChip::withZeroLabel('seconds', MasterOptions::UNLIMITED_LABEL, '30'));
        self::assertStringContainsString('>second</span>', SettingsUnitChip::withZeroLabel('seconds', MasterOptions::UNLIMITED_LABEL, '1'));
    }

    /** Settings, Tasks gives both default time limits the chip that says No Limit at 0. */
    #[Test]
    public function theDefaultTimeLimitsOnSettingsTasksSayNoLimitAtZero(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/settings/tasks/section-run-options.php');

        foreach (['tasks.default_file_time_limit_seconds', 'tasks.default_run_time_limit_seconds'] as $key) {
            self::assertStringContainsString("SettingsUnitChip::withZeroLabel('seconds', MasterOptions::UNLIMITED_LABEL, \$val('{$key}') ?? \$def('{$key}'))", $view, $key);
        }
    }

    #[Test]
    public function itEmitsNothingWhenThereIsNoUnit(): void
    {
        self::assertSame('', SettingsUnitChip::html(''));
        self::assertSame('', SettingsUnitChip::html('   '));
    }

    #[Test]
    public function itEscapesAValueThatWouldOtherwiseCloseTheTag(): void
    {
        $html = SettingsUnitChip::html('MB"><script>alert(1)</script>');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&quot;', $html);
    }

    /**
     * Variable-length units ("MB" vs "seconds") are sized by JS into
     * `--control-unit-width`. The chip is pinned to `--ctl-padding-x` from the
     * trailing edge. Not inset by the spinner gutter, which is invisible
     * until hover and made the chip look adrift. The fallback has to be wide
     * enough that a no-JS render still keeps "SECONDS" inside the field.
     */
    #[Test]
    public function theStylesheetPinsTheChipToTheTrailingEdge(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/forms.css');

        self::assertStringContainsString('.control-affix-unit', $css);
        self::assertStringContainsString('right: var(--ctl-padding-x);', $css);
        self::assertStringContainsString('--control-unit-width', $css);
        self::assertStringContainsString('pointer-events: none', $css);
        self::assertStringNotContainsString('::-webkit-inner-spin-button', $css);
    }

    /**
     * The old sibling suffix is how a unit ended up outside the viewport while
     * its input still fitted. A leftover class means a field was added without
     * wrapping it in `.control-affix`.
     */
    #[Test]
    public function viewsAndStylesNoLongerUseTheDetachedSuffixClass(): void
    {
        $root = dirname(__DIR__, 4);
        $hits = [];
        foreach ([$root . '/src/Web/Views', $root . '/web/assets/css', $root . '/web/assets/js'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                if (!str_contains($contents, 'settings-unit')) {
                    continue;
                }
                $hits[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }

        self::assertSame([], $hits, 'leftover .settings-unit — the unit chip now lives in .control-affix-unit');
    }
}
