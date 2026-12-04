<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Core\Process\DesktopOpenAction;
use PHPUnit\Framework\TestCase;

/**
 * The three action names that cross from the row context menu into a PHP backed enum.
 *
 * ## Why this is gated rather than trusted
 *
 * `POST /ui/desktop/open` is how a browser tab running ON the machine the app is installed
 * on gets the three desktop actions the shell has always had. Play in the default player,
 * the OS "Open with" chooser, reveal in the file manager. The page sends a string;
 * `DesktopOpenAction::tryFrom()` turns it into an enum case or into `null`, and `null` is a
 * 400 the user reads as "Unknown action."
 *
 * A rename on either side is therefore SILENT in the way that matters: nothing throws, no
 * test that exercises one side alone notices, and the menu item simply stops working for the
 * one host that had no other route to it. The shell keeps working throughout, because it
 * never sends these strings at all. Which is exactly how this would survive a hand-test.
 *
 * ## Two vocabularies on purpose
 *
 * The menu's `data-action` values are `desktop-open`, `desktop-open-with` and
 * `desktop-reveal`; the endpoint's are `open`, `open-with` and `reveal`. The prefix says
 * where the item lives in the UI, which is not the endpoint's business, so `desktop-open.js`
 * maps between them in one table. Both halves of that table are checked here.
 */
final class DesktopOpenVocabularyTest extends TestCase
{
    private const string MODULE = 'web/assets/js/app/desktop-open.js';

    public function testEveryActionThePageCanSendIsOneTheEnumAccepts(): void
    {
        $sent = $this->serverActionsInTheModule();

        self::assertNotSame([], $sent, 'The SERVER_ACTIONS table was not found — this gate is reading nothing.');

        foreach ($sent as $menuAction => $serverAction) {
            self::assertNotNull(
                DesktopOpenAction::tryFrom($serverAction),
                sprintf(
                    '%s sends "%s" for the menu\'s "%s", and DesktopOpenAction has no such case. '
                    . 'The endpoint answers that with a 400 and the menu item does nothing.',
                    self::MODULE,
                    $serverAction,
                    $menuAction,
                ),
            );
        }
    }

    /**
     * The other direction: a case the page cannot reach is a menu item nobody can use.
     *
     * Worth asserting separately, because adding a fourth verb to the enum and forgetting the
     * page is the more likely half to get wrong. The enum is where the work happens.
     */
    public function testEveryEnumCaseIsReachableFromTheMenu(): void
    {
        $sent = array_values($this->serverActionsInTheModule());

        foreach (DesktopOpenAction::cases() as $case) {
            self::assertContains(
                $case->value,
                $sent,
                sprintf(
                    'DesktopOpenAction::%s ("%s") is not in %s, so nothing can ask for it.',
                    $case->name,
                    $case->value,
                    self::MODULE,
                ),
            );
        }
    }

    /**
     * And the menu keys really are the `data-action` values context-menus.js renders.
     *
     * The map is only correct if its left-hand side matches what the menu writes into the
     * DOM; a mismatch there means `openOnThisMachine()` looks the action up, finds nothing,
     * and refuses with "Unknown action." before a request is ever made.
     */
    public function testTheMenuKeysAreTheActionsTheMenuActuallyRenders(): void
    {
        $menu = $this->read('web/assets/js/app/context-menus.js');

        foreach (array_keys($this->serverActionsInTheModule()) as $menuAction) {
            $asAttribute = str_contains($menu, 'data-action="' . $menuAction . '"');
            $asCtxItem = preg_match(
                '/ctxItem\(\s*"' . preg_quote($menuAction, '/') . '"\s*,/',
                $menu,
            ) === 1;
            self::assertTrue(
                $asAttribute || $asCtxItem,
                sprintf(
                    '%s maps "%s", which no context-menu item carries as data-action="…" or as ctxItem("%s", …).',
                    self::MODULE,
                    $menuAction,
                    $menuAction,
                ),
            );
        }
    }

    /**
     * @return array<string, string> menu `data-action` => endpoint action
     */
    private function serverActionsInTheModule(): array
    {
        $module = $this->read(self::MODULE);

        $table = [];
        if (preg_match('/const SERVER_ACTIONS = \{(.+?)\};/s', $module, $block) !== 1) {
            return $table;
        }

        preg_match_all('/"([a-z-]+)":\s*"([a-z-]+)"/', $block[1], $pairs, PREG_SET_ORDER);
        foreach ($pairs as $pair) {
            $table[$pair[1]] = $pair[2];
        }

        return $table;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
