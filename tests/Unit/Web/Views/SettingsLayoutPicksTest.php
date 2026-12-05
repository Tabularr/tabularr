<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The layout rules of settings rows, section heads, Field Order, and the Title Tags cards. Each
 * rule is a stylesheet's, so each is read from its sheet.
 */
final class SettingsLayoutPicksTest extends TestCase
{
    private const string STYLES = __DIR__ . '/../../../../web/assets/css/app/';

    /** A lone action button keeps its width. Create Formats once filled its column. */
    #[Test]
    public function aButtonInAStackedColumnStandsAtItsEnd(): void
    {
        self::assertMatchesRegularExpression('/\.settings-page \.settings-row-value--stack > \.btn \{\s+align-self: flex-end;/', $this->sheet('settings-shell.css'));
    }

    /**
     * A section's actions take at most half its head and wrap there. A save message on Field
     * Order squeezed the title into a column of single words, and at 1,024 px Backup History's
     * three buttons ran over the rail.
     */
    #[Test]
    public function aSectionsActionsTakeAtMostHalfTheHeadAndWrap(): void
    {
        preg_match('/\n\.settings-section-actions \{([^}]*)\}/', $this->sheet('settings-shell.css'), $rule);
        $body = $rule[1] ?? '';

        self::assertStringContainsString('flex-wrap: wrap;', $body);
        self::assertStringContainsString('max-width: 50%;', $body);
        self::assertStringContainsString('min-width: 0;', $body);
        self::assertStringNotContainsString('flex: none;', $body);
    }

    /**
     * Below 960 px a section's actions stand on a line of their own under the description, lined up
     * with its text, so the narrow rule lifts the wide rule's half-width limit. With the limit the box
     * never took the whole line, and its indent pushed Status's Measure Now to the middle of the head.
     */
    #[Test]
    public function aSectionsActionsTakeTheirOwnLineBelow960Pixels(): void
    {
        preg_match('/@media \(width < 960px\) \{(?:(?!@media).)*?\n    \.settings-section-actions \{([^}]*)\}/s', $this->sheet('settings-shell.css'), $rule);
        $body = $rule[1] ?? '';

        self::assertStringContainsString('flex-basis: 100%;', $body);
        self::assertStringContainsString('max-width: none;', $body);
        self::assertStringContainsString('justify-content: flex-start;', $body);
        self::assertStringContainsString('padding-left: calc(30px + var(--space-6));', $body);
    }

    /** Field Order's Not Used line shows only while a source stands under it. */
    #[Test]
    public function theNotUsedLineHidesWhileNothingIsUnderIt(): void
    {
        self::assertMatchesRegularExpression('/\.metadata-priority-unused:last-child \{\s+display: none;/', $this->sheet('settings-connections.css'));
    }

    /** A Title Tags card's name wraps rather than ending in an ellipsis, and its head stands on the first line. */
    #[Test]
    public function aTitleTagsCardNameWraps(): void
    {
        $css = $this->sheet('settings-title-tags-page.css');
        preg_match('/\.ttag-sync-app-name \{([^}]*)\}/', $css, $name);
        preg_match('/\.ttag-sync-app-head \{([^}]*)\}/', $css, $head);

        self::assertStringNotContainsString('white-space: nowrap', $name[1] ?? '');
        self::assertStringNotContainsString('text-overflow', $name[1] ?? '');
        self::assertStringContainsString('align-items: flex-start;', $head[1] ?? '');
    }

    /**
     * The master and detail frame keeps the gap a section keeps to the next block, from the
     * section's own rule, so New Library Paths stands apart from the libraries above it.
     */
    #[Test]
    public function theMasterAndDetailFrameKeepsTheSectionGap(): void
    {
        self::assertMatchesRegularExpression('/\n\.settings-section,\n\.settings-master-frame \{\s+margin-bottom: var\(--space-11\);\s+\}/', $this->sheet('settings-shell.css'));
        self::assertDoesNotMatchRegularExpression('/(^|\n)[^\n{]*(\.library-list|#new-paths|\.settings-master-frame)[^\n{]*\{[^}]*margin/', $this->sheet('settings-libraries.css'));
    }

    private function sheet(string $name): string
    {
        return (string) file_get_contents(self::STYLES . $name);
    }
}
