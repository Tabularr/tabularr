<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Web\ScriptInlineHandlerScanner;

/**
 * The app's own JavaScript writes no inline handler and compiles no string as code.
 *
 * {@see ViewsCarryTheCspNonceTest} holds the same count at zero for the views, and for a
 * while that was read as the whole population. It was not: nine `on*=` attributes lived in
 * the template strings of `task-picker.js`, `templates.js` and `color-picker.js`, and every
 * one of them reached the DOM and was refused the moment its control was pressed. The
 * combobox compiled its footer button's action with `new Function` inside a catch, so the
 * three "Edit … presets…" buttons threw `EvalError` and did nothing.
 *
 * Neither failure is visible to a console pass. A browser reports an inline handler when it
 * fires rather than when it parses, and a refused compile is an exception the caller
 * swallowed. A static scan is the instrument.
 */
#[ReadsFolders('web/assets/js')]
final class ScriptsCarryNoRefusedJavaScriptTest extends TestCase
{
    /**
     * The walk must never collapse to a handful of files.
     *
     * A scan that collects nothing passes every assertion below, which is the shape of guard
     * that reports clean on the day it stops working.
     */
    private const int MIN_SCRIPT_FILES = 90;

    private static function scriptRoot(): string
    {
        return dirname(__DIR__, 4) . '/web/assets/js';
    }

    public function testTheWalkReachesTheWholeScriptTree(): void
    {
        self::assertGreaterThanOrEqual(
            self::MIN_SCRIPT_FILES,
            count(ScriptInlineHandlerScanner::scriptFiles(self::scriptRoot())),
            'Script discovery collapsed, so this gate would pass without reading anything.',
        );
    }

    public function testNoModuleWritesAnInlineHandlerAttribute(): void
    {
        $findings = ScriptInlineHandlerScanner::ofKind(
            ScriptInlineHandlerScanner::scan(self::scriptRoot()),
            ScriptInlineHandlerScanner::INLINE_HANDLER,
        );

        self::assertSame(
            [],
            $findings,
            "These strings build an inline on*= handler, which the enforced Content Security\n"
            . "Policy refuses when the control is pressed. Give the element a data-action and\n"
            . "register the behavior in the module that owns it, per web/assets/js/app/actions.js:\n  "
            . ScriptInlineHandlerScanner::describe($findings),
        );
    }

    public function testNoModuleCompilesAStringAsCode(): void
    {
        $findings = ScriptInlineHandlerScanner::ofKind(
            ScriptInlineHandlerScanner::scan(self::scriptRoot()),
            ScriptInlineHandlerScanner::RUNTIME_COMPILE,
        );

        self::assertSame(
            [],
            $findings,
            "These calls compile a string as code, which the policy refuses without\n"
            . "'unsafe-eval', a grant that would also admit an injected script:\n  "
            . ScriptInlineHandlerScanner::describe($findings),
        );
    }
}
