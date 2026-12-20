<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * After a start that failed, the Windows and macOS window offers Start Server and keeps
 * checking, so it shows the app once the Server answers, as the Linux window does.
 *
 * It reads `desktop/src/main.rs`, whose start runs only inside a window. The lab run in the
 * private R30 record shows the window doing it.
 */
final class DesktopWindowFailedStartTest extends TestCase
{
    public function testAFailedStartWaitsForTheServerInsteadOfEndingTheWatch(): void
    {
        $watch = $this->function('fn watch_for_the_app(');
        $start = (int) strpos($watch, 'match start_the_server(&window, endpoint) {');
        self::assertGreaterThan(0, $start);
        $arms = substr($watch, $start, (int) strpos($watch, "\n        }\n", $start) - $start);

        self::assertStringNotContainsString('Err(()) => return,', $arms, 'A failed start ends the watch, so the window never shows the app.');
        self::assertStringContainsString('if !wait_after_a_failed_start(&window, &shell, &failure) {', $arms);

        $wait = $this->function('fn wait_after_a_failed_start(');
        self::assertStringContainsString('if shell.endpoint.is_answering(ANSWER_PROBE) {' . "\n" . '            return true;', $wait);
        self::assertStringContainsString('get_webview_window(window.label()).is_none()', $wait, 'The wait ends with the window.');
        self::assertMatchesRegularExpression(
            '/if failed_at\.elapsed\(\) < SPLASH_LISTENS_WITHIN && !shell\.start_was_clicked\([^\n]+\n\s*failure\.tell\(window\);\n/',
            $wait,
            'A start that fails before the splash listens is told again, or the window stays blank.',
        );
    }

    /**
     * A start screen that names the program holding the port names the one that holds it now,
     * because the supervisor writes its report again while it waits and names each new holder.
     * The wait reads the report this start's supervisor wrote and tells the splash each change,
     * after the first two minutes too, until Start Server is clicked.
     */
    public function testAFailedStartReadsTheStartupIssueAgainWhileItWaits(): void
    {
        $wait = $this->function('fn wait_after_a_failed_start(');
        self::assertMatchesRegularExpression(
            '/if !shell\.start_was_clicked\(window\.label\(\)\) \{\n\s*if let Some\(now\) = failure\.as_it_stands\(shell\.endpoint\.startup_issue_after\(failure\.asked_at\)\) \{\n\s*failure = now;\n\s*failure\.tell\(window\);/',
            $wait,
            'The splash keeps naming a program that no longer holds the port.',
        );
        self::assertStringContainsString(
            'let failure = StartFailure { reason, startable, asked_at: launch_requested_at };',
            $this->function('fn start_the_server('),
            'A failure must carry the time its start was asked, so only this start\'s report is read.',
        );
    }

    public function testEveryFailedStartTellsTheSplashWhetherItCanStart(): void
    {
        $start = $this->function('fn start_the_server(');

        self::assertSame(0, substr_count($start, '"shell://failed"'), 'A failure reaches the splash without saying whether Start Server shows.');
        self::assertStringContainsString('failure.tell(window);', $start);
        self::assertStringContainsString(
            '"shell://failed", &self.reason);' . "\n" . '        let _ = window.emit_to(window.label(), CAN_START_EVENT, self.startable);',
            $this->source(),
        );
        self::assertSame(7, substr_count($start, 'return fail('));
        self::assertStringContainsString('return fail(complaint.unwrap_or_default(), false);', $start, 'Nothing registered is nothing to start.');
        self::assertStringContainsString(
            "if complaint.as_deref().is_some_and(launch_agent::is_final) {
        let reason = complaint.unwrap_or_default();
        let startable = reason == launch_agent::NO_ROOM;

        return fail(reason, startable);",
            $start,
            'A Mac app that must be moved first says so at once, with no Start Server, and a full disk says so with it.',
        );

        $source = $this->source();
        $event = (int) strpos($source, 'const CAN_START_EVENT: &str = "shell://can-start";');
        self::assertGreaterThan(0, $event);
        self::assertStringNotContainsString('#[cfg(target_os = "linux")]', substr($source, $event - 40, 40), 'The event is Linux only.');

        $splash = (string) file_get_contents(dirname(__DIR__, 3) . '/desktop/assets/index.html');
        self::assertStringContainsString("listen('shell://can-start', (event) => {", $splash);
        self::assertStringContainsString("const say = (text) => {\n        render(message, text);", $splash);
        self::assertStringContainsString(
            'if (box.dataset.text === whole && box.childNodes.length > 0) {',
            (string) file_get_contents(dirname(__DIR__, 3) . '/desktop/assets/splash-message.js'),
            'A failure told again is read out again.',
        );
        self::assertSame(2, substr_count($splash, "say(String(event.payload ?? ''));"));
    }

    /**
     * A long reason scrolls in a window too small for it. A shrunk text box ended above its last
     * lines, and the button lay over them.
     */
    public function testALongReasonIsNeverUnderTheStartButton(): void
    {
        $splash = (string) file_get_contents(dirname(__DIR__, 3) . '/desktop/assets/index.html');

        self::assertMatchesRegularExpression('/body > \* \{\s+flex-shrink: 0;/', $splash);
        self::assertMatchesRegularExpression('/body \{[^}]*justify-content: safe center;[^}]*overflow-y: auto;/s', $splash);
    }

    /** A function's text from its signature to the closing brace in column 0. */
    private function function(string $signature): string
    {
        $source = $this->source();
        $start = strpos($source, "\n" . $signature);
        if ($start === false) {
            $start = strpos($source, ' ' . $signature);
        }
        self::assertIsInt($start, 'desktop/src/main.rs has no ' . $signature);
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        return substr($source, $start, $end - $start);
    }

    private function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/desktop/src/main.rs');
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }
}
