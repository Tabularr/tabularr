<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The two push toggles must not open checked when the caller says nothing.
 *
 * Both partials read their checked state out of scope with a `??` fallback, and both used
 * to fall back to `true`. That is the pre-checked default coming back through the door: a
 * dialog that forgot to pass the resolved state would render a checked Ask Connections to
 * Rescan no matter what the settings said, and the user's next click would push to a server
 * they never chose to tell.
 *
 * A caller that passes nothing has expressed no preference, and under docs/CONNECTIONS.md
 * "Scan requests" no preference means send nothing.
 *
 * These render the partial with an EMPTY scope on purpose. That is the exact condition
 * the fallback exists for, and the only one that exercises it.
 */
final class PushTogglePartialDefaultsTest extends TestCase
{
    /** @param array<string, mixed> $vars */
    private function render(string $partial, array $vars = []): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/' . $partial, $vars);
    }

    /**
     * @return array<string, array{string, string}> partial => posted field name
     */
    public static function pushTogglePartials(): array
    {
        return [
            'ask connections' => ['ctx-dialog-ask-connections-toggle.php', 'ask_connections_to_rescan'],
        ];
    }

    /**
     * Nothing in scope at all so nothing checked, and the control still renders.
     *
     * This one does NOT exercise the fallback on its own. With an empty scope the
     * availability flag is also absent and defaults to false, and the markup ticks on
     * `$enabled && $checked`. So an empty scope renders unchecked whichever way the
     * fallback goes. Kept as the plain statement of the end-to-end expectation; the test
     * below is the one that actually pins the fallback.
     */
    #[DataProvider('pushTogglePartials')]
    public function testAPushToggleRendersUncheckedWhenTheCallerPassesNothing(string $partial, string $field): void
    {
        $html = $this->render($partial);

        self::assertStringContainsString('name="' . $field . '"', $html, 'the control must still render');
        self::assertDoesNotMatchRegularExpression(
            '/name="' . preg_quote($field, '/') . '"[^>]*\schecked/',
            $html,
            $partial . ' opened checked with nothing in scope — a push box must never do that',
        );
    }

    /**
     * THE ONE THAT PINS THE FALLBACK: the target IS available, and the caller passed no
     * checked state.
     *
     * This is the only shape that isolates it. The markup ticks on
     * `$enabled && $defaultChecked`, so the fallback's value is unobservable while
     * `$enabled` is false. Which is why the empty-scope test above passes against both
     * spellings and proves nothing by itself. Here `enabled` is true, so a `?? true`
     * fallback renders `checked` and a `?? false` one does not.
     *
     * Verified by measurement, not assumption: with the fallback restored to `?? true`
     * this test fails, and the empty-scope test above still passes.
     */
    #[DataProvider('pushTogglePartials')]
    public function testAnAvailableTargetStaysUncheckedWhenTheCallerPassesNoCheckedState(string $partial, string $field): void
    {
        // Only the availability half is supplied; the checked state is deliberately absent.
        $html = $this->render($partial, [
            'askConnectionsData' => ['enabled' => true],
        ]);

        self::assertDoesNotMatchRegularExpression(
            '/name="' . preg_quote($field, '/') . '"[^>]*\sdisabled/',
            $html,
            'the target is available, so the control must be usable — otherwise this test is vacuous',
        );
        self::assertDoesNotMatchRegularExpression(
            '/name="' . preg_quote($field, '/') . '"[^>]*\schecked/',
            $html,
            $partial . ' fell back to a checked push box when the caller expressed no preference',
        );
    }

    /**
     * The mirror, so the assertion above cannot pass because the partial stopped honoring
     * the flag altogether. Availability plus an explicit `true` is what checks it.
     */
    public function testTheToggleIsStillCheckedWhenTheCallerSaysSo(): void
    {
        $html = $this->render('ctx-dialog-ask-connections-toggle.php', [
            'askConnectionsData'           => ['enabled' => true],
            'askConnectionsDefaultChecked' => true,
        ]);

        self::assertMatchesRegularExpression('/name="ask_connections_to_rescan"[^>]*\schecked/', $html);
    }

    /** The label says what the box does, so the help is only what else a move or rename does, and no text names one connection. */
    public function testTheHelpSaysOnlyWhatElseTheBoxDoes(): void
    {
        $answer = ['enabled' => true, 'names' => ['Sonarr Main', 'Plex']];
        $tip = fn(string $context): string => $this->render('ctx-dialog-ask-connections-toggle.php', [
            'askConnectionsData' => $answer, 'askConnectionsContext' => $context, 'operationModeData' => ['movingTitle' => true],
        ]);

        self::assertStringNotContainsString('data-tooltip', $tip('upload'));
        self::assertStringContainsString('data-after-summary="ask connections to rescan"', $tip('upload'));
        self::assertStringNotContainsString('Sonarr Main', $tip('upload') . $tip('move') . $tip('rename'));
        self::assertStringContainsString('Sonarr, Radarr, or Lidarr takes the title&#039;s new folder when the destination is under the same connection.', $tip('move'));
        self::assertStringContainsString('data-title-helper=', $tip('move'));
        self::assertStringContainsString('For a whole title or artist folder, Sonarr, Radarr, or Lidarr takes the new name first.', $tip('rename'));
        self::assertStringNotContainsString('data-tooltip', $tip('rename-file'), 'A file rename changes no folder a media manager holds.');
    }

    /**
     * An explicit `true` is still not enough on its own: an unavailable target keeps the
     * box disabled and unchecked, so a dialog cannot check its way past a path no server
     * covers. This is the pre-existing rule, pinned here because the fallback change sits
     * right beside the `&&` that enforces it.
     */
    #[DataProvider('pushTogglePartials')]
    public function testAnUnavailableTargetStaysUncheckedEvenWhenTheCallerAsksForACheck(string $partial, string $field): void
    {
        $html = $this->render($partial, [
            'askConnectionsData'           => ['enabled' => false],
            'askConnectionsDefaultChecked' => true,
        ]);

        self::assertMatchesRegularExpression('/name="' . preg_quote($field, '/') . '"[^>]*\sdisabled/', $html);
        self::assertDoesNotMatchRegularExpression(
            '/name="' . preg_quote($field, '/') . '"[^>]*\schecked/',
            $html,
        );
    }

    /**
     * A dead box says why it is dead, in a line under it that describes the box.
     *
     * Before this, the row was grayed out and silent: the reader could see the app would not
     * tell Plex and had nowhere to find out why.
     */
    #[DataProvider('pushTogglePartials')]
    public function testAnUnavailableToggleShowsTheResolversReasonUnderIt(string $partial, string $field): void
    {
        $html = $this->render($partial, [
            'askConnectionsData' => [
                'enabled' => false,
                'reason'  => 'Nothing in this selection is inside a configured library path.',
            ],
        ]);

        self::assertSame(1, preg_match(
            '/<input[^>]*aria-describedby="([^"]+)"[^>]*\sdisabled>/',
            $html,
            $match,
        ), $partial . ' ties no reason to its box');
        self::assertStringContainsString(
            '<small class="field-help field-help--reason" id="' . ($match[1] ?? '') . '">Nothing in this selection is inside a configured library path.</small>',
            $html,
            $partial . ' dropped the reason the resolver gave it',
        );
        self::assertStringContainsString('is-disabled', $html);
        self::assertStringNotContainsString('data-tooltip', $html);
        self::assertStringNotContainsString('help-icon', $html);
    }

    /**
     * A caller that resolved availability but passed no sentence still gets one. The
     * partial's own fallback is the floor: silence is the state this whole test exists to
     * stop shipping.
     */
    #[DataProvider('pushTogglePartials')]
    public function testAnUnavailableToggleWithNoReasonStillSaysSomething(string $partial, string $field): void
    {
        $html = $this->render($partial, [
            'askConnectionsData' => ['enabled' => false],
        ]);

        self::assertMatchesRegularExpression(
            '/<small class="field-help field-help--reason" id="[^"]+">No connection [^<]+</',
            $html,
            $partial . ' left a disabled row with no reason',
        );
    }

    /**
     * The label carries no `title`, live or dead.
     *
     * The browser shows a label's `title` over everything inside it, so a title there puts a
     * second hover on top of the label's own.
     */
    #[DataProvider('pushTogglePartials')]
    public function testNoToggleCarriesALabelTitle(string $partial, string $field): void
    {
        foreach ([true, false] as $enabled) {
            $html = $this->render($partial, [
                'askConnectionsData' => ['enabled' => $enabled, 'reason' => 'Off.'],
            ]);

            self::assertDoesNotMatchRegularExpression(
                '/<label[^>]*\stitle=/',
                $html,
                $partial . ' put a title on a ' . ($enabled ? 'live' : 'dead') . ' row',
            );
        }
    }
}
