<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The Linux window says why the Server is not up, over a data root its account cannot open, and
 * its GTK parts take the pointer and the keyboard as a person expects.
 *
 * The reason crosses from `deploy/run-app.sh` to `desktop/src/endpoint.rs` through the folder the
 * unit's RuntimeDirectory= makes, so the three have to agree. {@see RunAppSupervisorTest} runs
 * what is written there. What GTK does was measured on lab guests, and the calls it came down to
 * are read here.
 */
final class LinuxWindowReasonsTest extends TestCase
{
    public function testTheUnitTheSupervisorAndTheWindowNameOneFile(): void
    {
        $unit = $this->directives();
        self::assertContains('RuntimeDirectory=tabularr', $unit);
        self::assertContains('RuntimeDirectoryMode=0755', $unit, 'The window\'s account cannot open the folder.');
        self::assertContains(
            'RuntimeDirectoryPreserve=yes',
            $unit,
            'systemd removes the folder when the unit fails, which is when its reason is read.',
        );
        self::assertStringContainsString('PUBLIC_ISSUE="$RUNTIME_DIRECTORY/startup-issue.txt"', $this->read('deploy/run-app.sh'));
        self::assertStringContainsString(
            'PUBLIC_ISSUE_FILE: &str = "/run/tabularr/startup-issue.txt";',
            $this->read('desktop/src/endpoint.rs'),
        );
    }

    /** A program's output can carry a path or an address somebody put a password in. */
    public function testOnlyTheSupervisorsOwnSentencesAndThePortReportArePublic(): void
    {
        $script = $this->read('deploy/run-app.sh');
        preg_match_all('/^\s*write_public_issue "(.*?)"$/m', $script, $written);

        self::assertCount(4, $written[1]);
        foreach ($written[1] as $text) {
            if ($text === '$1') {
                continue;
            }
            preg_match_all('/\$\{?(\w+)/', $text, $variables);
            self::assertSame([], array_diff($variables[1], ['failed_starts', 'PUBLIC_LOG_HINT']), $text);
        }
        preg_match_all('/^\s*write_startup_issue "(\S*)/m', $script, $reports);
        self::assertSame(['$PORT_REPORT', '$PORT_REPORT'], $reports[1], 'A startup issue is public too.');
    }

    public function testTheUnitStaysTypeExecWithAStatusLine(): void
    {
        $unit = $this->directives();

        self::assertContains('Type=exec', $unit, 'A start and the boot would wait out a held port.');
        self::assertContains('NotifyAccess=all', $unit, 'The status line is sent by a child of run-app.sh.');
        self::assertStringContainsString('unset NOTIFY_SOCKET', $this->read('deploy/run-app.sh'));
    }

    /** The unit is waiting or trying again by itself while it is active. */
    public function testTheSplashOffersNoStartForAUnitThatRuns(): void
    {
        $reason = $this->function('fn service_reason(');

        self::assertStringContainsString('if active {' . "\n" . '        return (issue.to_string(), false);', $reason);
        self::assertStringContainsString('service_reason(&issue, ', $this->function('fn wait_for_the_service('));

        $start = $this->function('fn start_the_service(');
        $reason = strpos($start, 'endpoint.public_issue_after(std::time::UNIX_EPOCH).filter(|_| service::is_active())');
        $prompt = strpos($start, 'service::request(service::Verb::Start)');
        self::assertIsInt($reason);
        self::assertIsInt($prompt);
        self::assertLessThan($prompt, $reason, 'A start of a running unit asks for a password and changes nothing.');
    }

    /** tao's Wayland title bar takes every press before its own buttons do. */
    public function testTheWaylandTitleBarsButtonsTakeThePointer(): void
    {
        self::assertStringContainsString('gtk_window::let_the_title_bar_take_presses(&target)', $this->function('fn build_window('));
        self::assertStringContainsString('event_box.set_above_child(false);', $this->read('desktop/src/gtk_window.rs'));
    }

    public function testTheStopQuestionHasTheAppsIconAndCancelAsItsDefault(): void
    {
        self::assertStringContainsString('gtk_window::set_default_icon(icon);', $this->read('desktop/src/main.rs'));
        self::assertStringContainsString('dialog.set_default_response(gtk::ResponseType::Cancel);', $this->read('desktop/src/gtk_window.rs'));
        self::assertStringContainsString('if !agreed_to_stop(app) {', $this->function('fn stop_from_the_tray('));
    }

    /** A page with no scripts of its own gets the overlay, and a press that loads nothing says so. */
    public function testEveryPageLearnsThatTheServerHasGone(): void
    {
        $build = $this->function('fn build_window(');

        self::assertStringContainsString('server_overlay::install(&webview, lost);', $build);
        self::assertMatchesRegularExpression('/Navigation::Hold => \{.*?say_the_server_is_gone\(.*?false\s*\}/s', $build);
        self::assertStringContainsString(
            'if held && restart.is_none() {' . "\n" . '                armed = false;' . "\n" . '                lost = true;'
            . "\n" . '                misses = 0;' . "\n" . '                tell_of_a_lost_server(&app, &shell);',
            $this->function('fn watch_the_server('),
            'A window told early is never told that the Server is back, or the other windows hear nothing.',
        );
        self::assertStringContainsString('tell_every_window(app, SERVER_GONE_EVENT);', $this->function('fn tell_of_a_lost_server('));
    }

    /** @return list<string> the unit's directive lines */
    private function directives(): array
    {
        $lines = array_map(trim(...), explode("\n", $this->read('deploy/linux/tabularr.service')));

        return array_values(array_filter($lines, static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#')));
    }

    /** A function's text in main.rs from its signature to the closing brace in column 0. */
    private function function(string $signature): string
    {
        $source = $this->read('desktop/src/main.rs');
        $start = strpos($source, "\n" . $signature);
        self::assertIsInt($start, 'desktop/src/main.rs has no ' . $signature);
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        return substr($source, $start, $end - $start);
    }

    private function read(string $relative): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }
}
