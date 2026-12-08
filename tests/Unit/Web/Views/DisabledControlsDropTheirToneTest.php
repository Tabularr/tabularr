<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A disabled control drops its tone, so a teal, amber, or red control that cannot be used never
 * reads as one that can, in either theme.
 *
 * docs/STYLE_GUIDELINES.md "Disabled controls" states the rule. The stylesheet that owns each
 * control gives it the `--ctl-disabled-*` tokens while disabled: a button of any tone, a link
 * styled as one, a switch, a checkbox or a radio, a segmented control, a chip, and a choice card.
 * No rule gives a disabled control a tone, and none fades it with opacity, which fades its text.
 */
final class DisabledControlsDropTheirToneTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../../';

    private const string STYLES = self::ROOT . 'web/assets/css/app/';

    /** The tokens of a disabled control. */
    private const array TOKENS = ['--ctl-disabled-bg', '--ctl-disabled-fill', '--ctl-disabled-text'];

    /** A tone, which a disabled control never takes. */
    private const string TONE = '/var\(--(?:accent|ctl-primary|ctl-active|ctl-check-accent|ctl-danger|danger|warning)[\w-]*\)/';

    /** The disabled rules that keep a tone, with the reason. */
    private const array KEEPS_ITS_TONE = [
        '.app-pagination-number.is-current:disabled' => 'The current page is disabled to be inert, and its fill says it is the current one.',
    ];

    #[Test]
    public function theTokensAreNeutralInEveryTheme(): void
    {
        $tokens = (string) file_get_contents(self::STYLES . 'tokens.css');
        foreach (self::TOKENS as $token) {
            if (preg_match('/' . preg_quote($token, '/') . ': ([^;]+);/', $tokens, $value) !== 1) {
                self::fail($token . ' is defined in tokens.css, from neutral tokens, so it holds in every theme.');
            }
            self::assertDoesNotMatchRegularExpression(self::TONE, $value[1], $token . ' names a tone.');
        }
        self::assertStringContainsString('--ctl-disabled-text: var(--text-muted);', $tokens, 'A disabled control\'s text stays readable, a step under ordinary text.');
    }

    /** @return array<string, array{string, string, string}> */
    public static function controls(): array
    {
        return [
            'a button of every tone' => ['buttons.css', '.btn:disabled', 'background: var(--ctl-disabled-bg)'],
            'its text' => ['buttons.css', '.btn:disabled', 'color: var(--ctl-disabled-text)'],
            'a link styled as a button' => ['buttons.css', '.btn--link:disabled', 'background: none'],
            'a switch that is off' => ['switch.css', '.switch input[type="checkbox"]:disabled + .switch-track', 'background: var(--ctl-disabled-bg)'],
            'a switch that is on' => ['switch.css', '.switch input:checked:disabled + .switch-track', 'background: var(--ctl-disabled-fill)'],
            'a checkbox or a radio' => ['base.css', 'input:is([type="checkbox"], [type="radio"]):disabled', '--ctl-check-accent: var(--ctl-disabled-fill)'],
            'a segmented control' => ['segmented-control.css', 'input:disabled + .segmented-control__item', 'background: var(--ctl-disabled-bg)'],
            'a chip' => ['chip.css', 'input:disabled + .chip', 'background: var(--ctl-disabled-bg)'],
            'a choice card' => ['choice-card.css', '.choice-card:hover > :disabled + .choice-card__body::before', 'background: var(--ctl-disabled-bg)'],
            'a choice card\'s title' => ['choice-card.css', '.choice-card > input:disabled + .choice-card__body .choice-card__title', 'color: inherit'],
            'a chip\'s icon' => ['chip.css', 'input:disabled + .chip > i', 'color: inherit'],
            'a chosen segmented item' => ['segmented-control.css', 'input:checked:disabled + .segmented-control__item', 'background: var(--ctl-disabled-fill)'],
            'a chosen segmented button' => ['segmented-control.css', '.segmented-control__item:disabled:is(.is-active, [aria-pressed="true"], [aria-selected="true"])', 'background: var(--ctl-disabled-fill)'],
            'a pressed chip' => ['chip.css', 'input:checked:disabled + .chip', 'background: var(--ctl-disabled-fill)'],
            'a pressed chip button' => ['chip.css', '.chip:disabled:is(.is-active, [aria-pressed="true"])', 'background: var(--ctl-disabled-fill)'],
            'a focused button disabled by aria' => ['buttons.css', '.btn[aria-disabled="true"]:focus-visible', 'outline: 2px solid var(--ctl-focus-border)'],
        ];
    }

    /**
     * The pointer never lights a disabled segmented item, the label of a disabled radio
     * included. The hover rule outweighs the disabled one, so it has to leave both out.
     */
    #[Test]
    public function theHoverLeavesADisabledSegmentedItemAlone(): void
    {
        $hovers = [];
        foreach (self::rules((string) file_get_contents(self::STYLES . 'segmented-control.css')) as [$selectors]) {
            foreach (self::selectorList($selectors) as $selector) {
                if (str_contains($selector, '.segmented-control__item:hover')) {
                    $hovers[] = $selector;
                }
            }
        }

        self::assertNotSame([], $hovers);
        foreach ($hovers as $selector) {
            self::assertMatchesRegularExpression('/:not\([^)]*:disabled\b/', $selector, $selector . ' leaves out a disabled item.');
            self::assertMatchesRegularExpression('/:not\([^)]*:disabled \+ \*/', $selector, $selector . ' leaves out the label of a disabled radio.');
        }
    }

    /**
     * A chosen item or a pressed chip that is disabled still shows it is the chosen one, in
     * the stronger gray a disabled switch that is on takes, and that rule follows the plain
     * disabled one, so it wins.
     */
    #[Test]
    public function aChosenDisabledItemFollowsThePlainDisabledOne(): void
    {
        $pairs = [
            'chip.css' => ['input:disabled + .chip,', 'input:checked:disabled + .chip {'],
            'segmented-control.css' => ['input:disabled + .segmented-control__item {', 'input:checked:disabled + .segmented-control__item {'],
            'buttons.css' => ['.btn[aria-disabled="true"] {', '.btn[aria-disabled="true"]:focus-visible {'],
        ];
        foreach ($pairs as $file => [$plain, $chosen]) {
            $css = (string) file_get_contents(self::STYLES . $file);
            self::assertNotFalse(strpos($css, $chosen), $file . ' has ' . $chosen);
            self::assertLessThan((int) strpos($css, $chosen), (int) strpos($css, $plain), $file);
        }
    }

    #[Test]
    #[DataProvider('controls')]
    public function theOwnerGivesEachControlTheTokens(string $file, string $selector, string $declaration): void
    {
        $found = false;
        foreach (self::rules((string) file_get_contents(self::STYLES . $file)) as [$selectors, $body]) {
            if (in_array($selector, self::selectorList($selectors), true) && str_contains($body, $declaration . ';')) {
                $found = true;
            }
        }

        self::assertTrue($found, $file . ' gives ' . $selector . ' "' . $declaration . '".');
    }

    /**
     * A disabled chip or segmented item follows the rules that press it, so it wins over them at
     * the same weight.
     */
    #[Test]
    public function theDisabledRuleFollowsThePressedOnes(): void
    {
        $pairs = [
            'chip.css' => ['input:checked + .chip {', 'input:disabled + .chip {'],
            'segmented-control.css' => ['input:checked + .segmented-control__item {', 'input:disabled + .segmented-control__item {'],
        ];
        foreach ($pairs as $file => [$pressed, $disabled]) {
            $css = (string) file_get_contents(self::STYLES . $file);
            self::assertLessThan((int) strrpos($css, $disabled), (int) strrpos($css, $pressed), $file);
        }
    }

    /**
     * A rule that turns a control on in a tone, such as a checked switch's teal edge, is followed
     * by a disabled rule that sets the same property, or the tone shows through a disabled one.
     */
    #[Test]
    public function aToneThatTurnsAControlOnIsResetWhileDisabled(): void
    {
        $wrong = [];
        foreach (['buttons.css', 'switch.css', 'chip.css', 'segmented-control.css', 'choice-card.css'] as $file) {
            $rules = self::rules((string) file_get_contents(self::STYLES . $file));
            foreach ($rules as $index => [$selectors, $body]) {
                if (preg_match('/:checked|\.is-active|\[aria-(?:pressed|selected)="true"\]/', $selectors) !== 1 || str_contains($selectors, ':disabled')) {
                    continue;
                }
                foreach (self::declarations($body) as $property => $value) {
                    if (preg_match(self::TONE, $value) === 1 && !self::resetsLater($rules, $index, self::family($property))) {
                        $wrong[] = $file . ': ' . $selectors . ' { ' . $property . ' }';
                    }
                }
            }
        }

        self::assertSame([], $wrong, 'A tone a control takes when on, with no disabled rule after it for that property.');
    }

    /**
     * A button disabled while its work runs, such as Search Match, Check Again, or a card's Set in
     * Plex, keeps its own color, edge, and place, because it is working rather than unusable: the
     * busy rule gives it back the colors of its tone and neither presses it in nor moves it, and its
     * spinning icon and the busy cursor say that it works.
     */
    #[Test]
    public function aBusyButtonKeepsItsColorEdgeAndPlace(): void
    {
        $busy = ['.btn--holds-press.htmx-request:disabled', '.btn:disabled[aria-busy="true"][aria-pressed="true"]', '.btn[data-recheck][aria-busy="true"]:disabled'];
        $found = null;
        foreach (self::rules((string) file_get_contents(self::STYLES . 'buttons.css')) as [$selectors, $body]) {
            if (self::selectorList($selectors) === $busy) {
                $found = self::declarations($body);
            }
        }

        self::assertNotNull($found, 'buttons.css has one rule for the busy buttons.');
        self::assertSame(
            ['cursor' => 'progress', 'color' => 'var(--ctl-text)', 'background' => 'var(--ctl-bg)', 'border-color' => 'var(--ctl-border)'],
            $found,
            'A busy button takes its own colors back and nothing that presses it in or moves it.',
        );
        $toggles = [];
        foreach (self::rules((string) file_get_contents(self::STYLES . 'buttons.css')) as [$selectors, $body]) {
            if (str_contains($selectors, '[aria-pressed="true"]') && str_contains($body, '--ctl-bg:')) {
                $toggles = [...$toggles, ...self::selectorList($selectors)];
            }
        }
        self::assertContains('.btn[aria-pressed="true"]:not([aria-busy="true"])', $toggles, 'A busy button marked pressed, such as the Set in Plex that opened a run, keeps its own colors rather than those of a toggle that is on.');
        self::assertNotContains('.btn[aria-pressed="true"]', $toggles);
    }

    #[Test]
    public function noRuleGivesADisabledControlAToneOrFadesIt(): void
    {
        $buttons = self::namesOnButtons();
        self::assertContains('path-mapping-remove', $buttons);
        self::assertContains('#br-apply', $buttons);
        $wrong = [];
        foreach (glob(self::STYLES . '*.css') ?: [] as $file) {
            foreach (self::rules((string) file_get_contents($file)) as [$selectors, $body]) {
                foreach (self::selectorList($selectors) as $selector) {
                    if (!self::isAnAccentControlDisabled($selector, $buttons) || isset(self::KEEPS_ITS_TONE[$selector])) {
                        continue;
                    }
                    if (preg_match(self::TONE, $body) === 1) {
                        $wrong[] = basename($file) . ': ' . $selector . ' takes a tone';
                    }
                    if (preg_match('/(?:^|;)\s*opacity:\s*+(?!1\s*(?:;|$))/', $body) === 1) {
                        $wrong[] = basename($file) . ': ' . $selector . ' fades with opacity';
                    }
                }
            }
        }

        self::assertSame([], $wrong);
    }

    /** @return array<string, array{string, bool}> */
    public static function selectors(): array
    {
        return [
            'a disabled button' => ['.btn:disabled', true],
            'a button disabled by aria' => ['.btn[aria-disabled="true"]', true],
            'a disabled switch track' => ['.switch input[type="checkbox"]:disabled + .switch-track', true],
            'a disabled segmented item' => ['input:disabled + .segmented-control__item', true],
            'a disabled chip' => ['.chip:disabled', true],
            'a field' => ['.control:disabled', false],
            'an enabled button' => ['.btn:hover:not(:disabled, [aria-disabled="true"])', false],
            'a menu row' => ['.menu-item:disabled', false],
            'a feature\'s name for a button' => ['.path-mapping-remove:disabled', true],
            'a button by its id' => [':where(#br-apply):disabled', true],
            'an id that is no button' => ['#other:disabled', false],
        ];
    }

    #[Test]
    #[DataProvider('selectors')]
    public function theGuardKnowsADisabledAccentControl(string $selector, bool $expected): void
    {
        self::assertSame($expected, self::isAnAccentControlDisabled($selector, ['path-mapping-remove', '#br-apply']));
    }

    /**
     * Whether a selector styles a disabled accent control: a button, a switch, a segmented item,
     * a chip, or a choice card, or a class or an id that a view or a script puts on a button.
     *
     * @param list<string> $buttons
     */
    private static function isAnAccentControlDisabled(string $selector, array $buttons): bool
    {
        $bare = (string) preg_replace('/:not\([^)]*\)/', '', $selector);
        if (preg_match('/:disabled|\[aria-disabled="true"\]/', $bare) !== 1) {
            return false;
        }
        if (preg_match('/\.(?:btn|switch|segmented-control__item|chip|choice-card)\b/', $bare) === 1) {
            return true;
        }
        preg_match_all('/(\.-?[A-Za-z_][\w-]*|#[A-Za-z_][\w-]*)/', $bare, $names);
        foreach ($names[1] as $name) {
            if (in_array(ltrim($name, '.'), $buttons, true) || in_array($name, $buttons, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The classes, and the ids as `#id`, that a view or a script writes on a `.btn`.
     *
     * @return list<string>
     */
    private static function namesOnButtons(): array
    {
        $files = glob(self::ROOT . 'web/assets/js/app/*.js') ?: [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . 'src/Web', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        $names = [];
        foreach ($files as $file) {
            preg_match_all('/<[a-z]+\b[^<>]*>/', (string) file_get_contents($file), $tags);
            foreach ($tags[0] as $tag) {
                // A script escapes the quotes of the markup it writes, which a backslash, \x5c, leads.
                if (preg_match('/\bclass=\x5c?"([^"\x5c]*)/', $tag, $class) !== 1 || preg_match('/(?:^|\s)btn(?:\s|$)/', $class[1]) !== 1) {
                    continue;
                }
                foreach (preg_split('/\s+/', $class[1]) ?: [] as $name) {
                    if ($name !== 'btn' && !str_starts_with($name, 'btn--') && preg_match('/^[a-z][\w-]*$/', $name) === 1) {
                        $names[$name] = true;
                    }
                }
                if (preg_match('/\bid=\x5c?"([A-Za-z][\w-]*)/', $tag, $id) === 1) {
                    $names['#' . $id[1]] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * Whether a rule after the one at `$index` sets that family while disabled.
     *
     * @param list<array{string, string}> $rules
     */
    private static function resetsLater(array $rules, int $index, string $family): bool
    {
        foreach (array_slice($rules, $index + 1) as [$selectors, $body]) {
            if (preg_match('/:disabled|\[aria-disabled="true"\]/', $selectors) !== 1) {
                continue;
            }
            foreach (array_keys(self::declarations($body)) as $property) {
                if (self::family($property) === $family) {
                    return true;
                }
            }
        }

        return false;
    }

    /** What part of a control a property paints: its edge, its fill, or its text. */
    private static function family(string $property): string
    {
        return match (true) {
            str_starts_with($property, 'border') => 'border',
            str_starts_with($property, 'background') => 'background',
            default => $property,
        };
    }

    /** @return array<string, string> */
    private static function declarations(string $body): array
    {
        $found = [];
        foreach (explode(';', $body) as $declaration) {
            [$property, $value] = array_map(trim(...), explode(':', $declaration, 2) + [1 => '']);
            if ($property !== '') {
                $found[$property] = $value;
            }
        }

        return $found;
    }

    /** @return list<string> */
    private static function selectorList(string $selectors): array
    {
        return array_map(static fn(string $one): string => trim((string) preg_replace('/\s+/', ' ', $one)), preg_split('/,(?![^(]*\))/', $selectors) ?: []);
    }

    /** @return list<array{string, string}> Each rule's selectors and declarations, comments removed. */
    private static function rules(string $css): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        preg_match_all('/([^{};]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER);

        return array_map(static fn(array $match): array => [trim($match[1]), trim((string) preg_replace('/\s+/', ' ', $match[2]))], $matches);
    }
}
