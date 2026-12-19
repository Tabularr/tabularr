<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The Status column of the Edit Subtitles list is as wide as the widest chips the list shows,
 * so no chip is cut. The list is one grid whose rows share its columns, so a column sized to its
 * content lines up in every row, and the width each layout names only limits how far the column
 * grows: past it, two chips of one row wrap within the column, and a single chip, such as
 * Waiting in Staged Files or Reads as with the longest code the language detector names, keeps
 * its whole width, because a chip never wraps.
 */
final class SubtitleManagerStatusColumnTest extends TestCase
{
    private const string CSS = '/web/assets/css/app/subtitle-manager.css';

    public function testTheStatusColumnSizesToItsChipsAndOnlyLimitsItsGrowth(): void
    {
        $css = $this->css();

        preg_match_all('/--sm-col-status:\s*([^;]+);/', $css, $values);
        $sized = array_values(array_filter($values[1], static fn(string $value): bool => trim($value) !== '0px'));
        self::assertNotSame([], $sized);
        foreach ($sized as $value) {
            self::assertMatchesRegularExpression('/^fit-content\(\d+px\)$/', trim($value), 'the column fits its chips, and its width only limits its growth');
        }
    }

    public function testEveryRowSharesTheColumnsOfOneGrid(): void
    {
        $css = $this->css();

        self::assertMatchesRegularExpression('/\.sm-tree \{[^}]*display: grid;[^}]*grid-template-columns: var\(--sm-cols\);/', $css);
        foreach ([".sm-video,\n.sm-tracks", ".sm-tree-head,\n.sm-row"] as $selector) {
            self::assertMatchesRegularExpression('/' . preg_quote($selector, '/') . ' \{[^}]*grid-template-columns: subgrid;/', $css, $selector . ' takes the columns of the list');
        }
    }

    public function testTwoChipsWrapWithinTheColumnAndNoneIsCut(): void
    {
        preg_match('/\.sm-row-track > \.sm-stt \{([^}]*)\}/', $this->css(), $rule);

        self::assertStringContainsString('flex-wrap: wrap;', $rule[1] ?? '');
        self::assertStringNotContainsString('overflow', $rule[1] ?? '');
    }

    /**
     * The chips the test above keeps whole: the waiting chip, and Reads as with the longest code
     * the language detector can name, which are two letters, as `zh` is.
     */
    public function testTheWidestChipsAreTheWaitingChipAndAReadsAsCode(): void
    {
        $presenter = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Services/SubtitleManager/SubtitleTreePresenter.php');
        $detector = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Services/SubtitleManager/SubtitleSourceDetailsReader.php');

        self::assertStringContainsString("'label' => 'Waiting in Staged Files'", $presenter);
        self::assertStringContainsString("'label' => 'Reads as ' . \$details->readsAs", $presenter);
        self::assertStringContainsString('return strtolower((string) $detection->language);', $detector);
    }

    private function css(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 4) . self::CSS));
    }
}
