<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A unit field, a described choice card, a dialog row that opens with a box and a joined field
 * take their layout from a class in the markup.
 *
 * The stylesheets use no `:has()`, so they read `control-affix--with-unit`,
 * `choice-card--with-desc`, the `modal-form-row--check` family and a join's `has-end`, and
 * every renderer of the child sets the class on the wrapper that holds it.
 */
final class ChildDependentModifiersAreInTheMarkupTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    #[Test]
    public function theStylesheetsReadTheModifiersRatherThanTestingTheChildren(): void
    {
        $forms = (string) file_get_contents(self::ROOT . '/web/assets/css/app/forms.css');
        $choiceCard = (string) file_get_contents(self::ROOT . '/web/assets/css/app/choice-card.css');

        self::assertDoesNotMatchRegularExpression('/:has\([^)]*control-affix-unit/', $forms);
        self::assertDoesNotMatchRegularExpression('/:has\([^)]*choice-card__desc/', $choiceCard);
        self::assertStringContainsString('.control-affix--with-unit > input[type="number"]', $forms);
        self::assertStringContainsString('.choice-card--with-desc > input', $choiceCard);
    }

    #[Test]
    public function everyUnitChipSitsInAWrapperThatCarriesTheUnitModifier(): void
    {
        $missing = [];
        foreach ($this->sources() as $path => $source) {
            $offset = 0;
            while (preg_match('/SettingsUnitChip::html\(|class="control-affix-unit"/', $source, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $at = $m[0][1];
                $offset = $at + 1;
                $wrapper = strrpos(substr($source, 0, $at), 'class="control-affix');
                if ($wrapper === false || !str_contains(substr($source, $wrapper, $at - $wrapper), 'control-affix--with-unit')) {
                    $missing[] = $path . ':' . (substr_count(substr($source, 0, $at), "\n") + 1);
                }
            }
        }

        self::assertSame([], $missing, 'A unit chip whose .control-affix wrapper lacks control-affix--with-unit');
    }

    #[Test]
    public function everyChoiceCardDescriptionSitsInACardThatCarriesTheDescriptionModifier(): void
    {
        $missing = [];
        foreach ($this->sources() as $path => $source) {
            $offset = 0;
            while (preg_match('/class="choice-card__desc"|"choice-card__desc"/', $source, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $at = $m[0][1];
                $offset = $at + strlen($m[0][0]);
                $card = $this->lastCardBefore(substr($source, 0, $at));
                if ($card === null || !str_contains(substr($source, $card, $at - $card), 'choice-card--with-desc')) {
                    $missing[] = $path . ':' . (substr_count(substr($source, 0, $at), "\n") + 1);
                }
            }
        }

        self::assertSame([], $missing, 'A .choice-card__desc whose .choice-card lacks choice-card--with-desc');
    }

    #[Test]
    public function everyDialogRowThatOpensWithABoxOrAToggleCarriesItsModifier(): void
    {
        $wrong = [];
        foreach ($this->sources() as $path => $source) {
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $offset = 0;
            while (preg_match('/class="(modal-form-control[^"]*)"[^>]*>/', $source, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $at = $m[0][1];
                $offset = $at + strlen($m[0][0]);
                if (preg_match_all('/class="([^"]*\bmodal-form-row\b[^"]*)"/', substr($source, 0, $at), $rows) < 1) {
                    continue;
                }
                $rowClass = (string) end($rows[1]);
                $expected = $this->rowModifiers($m[1][0], substr($source, $offset, 300));
                foreach (['modal-form-row--check', 'modal-form-row--field-check', 'modal-form-row--switch'] as $modifier) {
                    if (in_array($modifier, $expected, true) !== str_contains($rowClass, $modifier)) {
                        $wrong[] = $path . ':' . (substr_count(substr($source, 0, $at), "\n") + 1) . ' ' . $modifier;
                    }
                }
            }
        }

        self::assertSame([], $wrong, 'A dialog row whose modifier does not match the control it opens with');
    }

    #[Test]
    public function everyJoinThatRendersAShownEndCarriesTheEndState(): void
    {
        $wrong = [];
        foreach ($this->sources() as $path => $source) {
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $offset = 0;
            while (preg_match('/class="(control-join\b[^"]*)"[^>]*>/', $source, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $at = $m[0][1];
                $offset = $at + strlen($m[0][0]);
                $ends = $this->joinEnds(substr($source, $offset));
                $shown = array_filter($ends, static fn(string $end): bool => preg_match('/\shidden[\s>]/', $end) !== 1);
                $line = $path . ':' . (substr_count(substr($source, 0, $at), "\n") + 1);
                if ($ends === []) {
                    $wrong[] = $line . ' holds no end';
                } elseif (($shown !== []) !== in_array('has-end', explode(' ', $m[1][0]), true)) {
                    $wrong[] = $line;
                }
            }
        }

        self::assertSame([], $wrong, 'A .control-join whose has-end does not match whether an end renders shown');
    }

    /**
     * The opening tags of the `control-join__end` buttons in the join this text starts inside.
     *
     * @return list<string>
     */
    private function joinEnds(string $text): array
    {
        $ends = [];
        $depth = 1;
        preg_match_all('/<div\b|<\/div>|<button\b[^>]*>/', $text, $tags);
        foreach ($tags[0] as $tag) {
            if ($tag === '<div') {
                $depth++;
            } elseif ($tag === '</div>') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif (str_contains($tag, 'control-join__end')) {
                $ends[] = $tag;
            }
        }

        return $ends;
    }

    /**
     * The modifiers a row needs for a control with these classes that opens with this text.
     * Leading whitespace and PHP blocks that print nothing are skipped.
     *
     * @return list<string>
     */
    private function rowModifiers(string $controlClass, string $after): array
    {
        $opening = (string) preg_replace('/^(?:\s+|<\?php(?!\s*=)(?:(?!\?>).)*\?>)+/s', '', $after);
        if (preg_match('/^(?:<\?=\s*(?:ToggleSwitch::html|TagSyncDialogPresenter::toggleHtml)\(|<label class="switch)/', $opening) === 1) {
            return ['modal-form-row--check', 'modal-form-row--switch'];
        }
        if (str_contains(' ' . $controlClass . ' ', ' field--inline-checks ')
            || preg_match('/^<input type="(?:checkbox|radio)"/', $opening) === 1) {
            return ['modal-form-row--check'];
        }

        return str_starts_with($opening, '<label class="field-check"') ? ['modal-form-row--field-check'] : [];
    }

    /** The offset of the last `choice-card` class value in the text, which is the card a description sits in. */
    private function lastCardBefore(string $text): ?int
    {
        $card = null;
        foreach (['"choice-card"', '"choice-card '] as $needle) {
            $found = strrpos($text, $needle);
            if ($found !== false && ($card === null || $found > $card)) {
                $card = $found;
            }
        }

        return $card;
    }

    /**
     * @return array<string, string> source text keyed by its path under the repository
     */
    private function sources(): array
    {
        $sources = [];
        foreach (['src/Web/Views' => '.php', 'web/assets/js/app' => '.js'] as $dir => $extension) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $dir));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || !str_ends_with($file->getFilename(), $extension)) {
                    continue;
                }
                $relative = $dir . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT . '/' . $dir) + 1));
                $sources[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        self::assertNotSame([], $sources);

        return $sources;
    }
}
