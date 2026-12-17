<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Web\DelegatedActionScanner;

/**
 * Every delegated action anything names is registered by a module, and every registration is
 * named by something.
 *
 * This is the guard the move to `data-action` needs. An inline `onclick` that called a
 * function nobody defined threw where the reader could see it; a `data-action` nobody
 * registered renders a control that looks right, is clickable, and does nothing. The failure
 * is silent, and it reaches a browser before anybody meets it.
 *
 * Two populations name an action. The views write the attribute, and the modules that build
 * markup in the browser write the same attribute into a string. The second one is read here
 * too, because a control the task picker builds is as able to name an action nobody
 * registered as a partial is.
 *
 * The attribute list is asserted against `actions.js` too, so an attribute added to the
 * dispatcher and not to this scanner cannot leave a whole event kind unchecked.
 */
#[ReadsFolders('src/Web/Views', 'web/assets/js/app')]
final class ViewActionsAreRegisteredTest extends TestCase
{
    private static function viewRoot(): string
    {
        return dirname(__DIR__, 4) . '/src/Web/Views';
    }

    private static function moduleRoot(): string
    {
        return dirname(__DIR__, 4) . '/web/assets/js/app';
    }

    public function testEveryActionNamedAnywhereIsRegistered(): void
    {
        $registered = DelegatedActionScanner::registeredInModules(self::moduleRoot());
        $orphans = array_values(array_filter(
            self::everyNameUsed(),
            static fn(array $found): bool => !in_array($found['action'], $registered, true),
        ));

        self::assertSame(
            [],
            $orphans,
            "These controls name an action no module registered, so each renders, accepts a click and\n"
            . "does nothing. Register it with registerActions() in the module that owns the partial:\n  "
            . DelegatedActionScanner::describe($orphans),
        );
    }

    /**
     * The other direction, which is what keeps a registration from outliving its control.
     *
     * A name is allowed to be absent from both populations when the attribute is assembled
     * rather than written, so those are listed here by name. The list is short on purpose: a
     * registration that belongs to nothing is dead code, and the only way to tell the two
     * apart is to say which is which.
     */
    public function testEveryRegisteredActionIsNamedBySomething(): void
    {
        $used = array_map(
            static fn(array $found): string => $found['action'],
            self::everyNameUsed(),
        );

        // The task monitor's file rows build their preview controls in PHP, passing the
        // action to a closure, so the name is a string literal there rather than an
        // attribute. The three appear as attributes in the history timeline and the trash
        // table too, which is why only the trash-file one needs naming here, with the staged
        // output's preview, which only a task monitor row offers. The task
        // monitor's page buttons are drawn by the shared pager from a `pageAttributes`
        // template, so their action is an array value too. The task monitor's "Open task"
        // button is built by task-monitor.js from a Retry's response. The More button of a folded
        // option list is written by the OptionLines presenter. A help page's tab chips and shots are
        // written by the HelpPageMarkup presenter into the built help fragments. A settings
        // choice's radios are written by the SettingsChoice presenter, and a growth chart's
        // switches by the GrowthChart presenter. The footer's link of the Posters view is written by the
        // PostersSummary presenter. The check box of a file or a unit a finished dry run found is
        // written by the FoundFilesChoice presenter.
        $builtRatherThanWritten = ['preview.open-trash', 'preview.open-staged', 'task-monitor.go-to-page', 'task-monitor.open-task', 'option-lines.open', 'help.tab', 'help.shot', 'settings.choice', 'growth-chart.choose', 'posters-view.untitled', 'task-monitor.found-file-chosen'];

        $unused = array_values(array_diff(
            DelegatedActionScanner::registeredInModules(self::moduleRoot()),
            $used,
            $builtRatherThanWritten,
        ));

        self::assertSame(
            [],
            $unused,
            'These actions are registered and nothing names them: ' . implode(', ', $unused),
        );
    }

    /**
     * The floor under both: a scan that stopped reading the views would report clean.
     *
     * A lower bound rather than an exact count, because a partial added tomorrow should not
     * fail this. WO1 item 6 moved 157 inline handlers and 9 `hx-on` attributes onto this
     * mechanism, and they collapsed into far fewer names than sites, which is the count
     * being floored here.
     */
    public function testTheScanReallyReadsTheViews(): void
    {
        self::assertGreaterThan(
            100,
            count(DelegatedActionScanner::usedInViews(self::viewRoot())),
            'The scan found almost no delegated actions, so its clean answers above mean nothing.',
        );
        self::assertGreaterThan(
            5,
            count(DelegatedActionScanner::usedInModules(self::moduleRoot())),
            'The module scan found almost nothing, so the markup built in the browser is unchecked.',
        );
        self::assertGreaterThan(
            30,
            count(DelegatedActionScanner::registeredInModules(self::moduleRoot())),
            'The registration scan found almost nothing, so every action would read as an orphan.',
        );
    }

    /**
     * The attribute list here and the one in the dispatcher are the same list.
     *
     * An attribute the dispatcher answers for and this scanner does not know about would
     * leave every control using it unchecked, which is exactly the silence the file exists
     * to remove.
     */
    /**
     * Both populations, in one list.
     *
     * @return list<array{file: string, line: int, action: string}>
     */
    private static function everyNameUsed(): array
    {
        return array_merge(
            DelegatedActionScanner::usedInViews(self::viewRoot()),
            DelegatedActionScanner::usedInModules(self::moduleRoot()),
        );
    }

    public function testTheScannerKnowsEveryAttributeTheDispatcherReads(): void
    {
        $source = (string) file_get_contents(self::moduleRoot() . '/actions.js');
        self::assertSame(1, preg_match('/const ATTRIBUTES = \{(.*?)\n\};/s', $source, $block));

        $table = (string) ($block[1] ?? '');
        self::assertNotSame('', $table, 'actions.js no longer declares an ATTRIBUTES table.');
        self::assertSame(
            count(DelegatedActionScanner::ATTRIBUTES),
            preg_match_all('/^\s{4}\w+: "(\w+)",$/m', $table, $matches),
        );
        $fromDispatcher = array_map(
            // The dataset spelling back to the attribute: `actionChange` is
            // `data-action-change`.
            static fn(string $key): string => 'data-' . strtolower((string) preg_replace('/([A-Z])/', '-$1', $key)),
            $matches[1],
        );

        sort($fromDispatcher);
        $known = DelegatedActionScanner::ATTRIBUTES;
        sort($known);

        self::assertSame($known, $fromDispatcher);
    }
}
