<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The desktop window shows a page and sends the claim code only to the Server, never to
 * another program that listens on the app's port and answers as Tabularr.
 *
 * The window's own Rust tests read the Linux tables. This pins the wiring the gate can see.
 */
final class DesktopWindowTrustsOnlyTheServerTest extends TestCase
{
    /** The health request and the claim exchange each ask who holds their own connection before they send. */
    public function testTheWindowAsksWhoHoldsItsConnectionBeforeItSendsAnything(): void
    {
        $endpoint = $this->read('desktop/src/endpoint.rs');

        // Both are told who may hold their connection, and each of their callers names one.
        foreach ([
            'fn launch_from(' => ['if !trusted(&stream) {', 'stream.write_all('],
            'fn exchange(' => ['if !trusted(&stream) {', '.and_then(|_| stream.write_all(request.as_bytes()))'],
        ] as $function => [$check, $send]) {
            $start = strpos($endpoint, $function);
            self::assertIsInt($start, $function);
            $body = substr($endpoint, $start, 2000);
            $checkAt = strpos($body, $check);
            $sendAt = strpos($body, $send);
            self::assertIsInt($checkAt, $function . ' must ask who holds its connection.');
            self::assertIsInt($sendAt, $function);
            self::assertLessThan($sendAt, $checkAt, $function . ' must ask before it sends.');
        }
        self::assertStringContainsString('self.launch_from(port, timeout, self.trusts())', $endpoint);
        // The installed window trusts the Server's own program, and a developer's window opened
        // with --port=N every program of its account.
        self::assertStringContainsString("if self.port_overridden {\n            crate::listener::serves_this_account\n        } else {\n            crate::listener::serves\n        }", $endpoint);
        // One caller trusts whoever answers, to name the address of another account's Server in a text.
        self::assertSame(1, substr_count($endpoint, '|_| true'));
        self::assertMatchesRegularExpression('/fn other_server\(&self\) -> OtherServer \{\n        if self\.launch_from\(self\.port\(\), OTHER_SERVER_PROBE, \|_\| true\)\.is_some\(\) \{\n            OtherServer::Answers\n/', $endpoint);
        self::assertStringContainsString('let claimed = self.claim(code, timeout, self.trusts());', $endpoint);
        self::assertStringContainsString('self.claim(code, timeout, crate::listener::serves_as_the_package)', $endpoint, 'A code read with an administrator\'s password goes to the package\'s account alone.');
        self::assertStringContainsString('self.exchange(&loopback_request("GET /claim", self.port()), timeout, crate::listener::serves_as_the_package)?;', $endpoint);
    }

    /**
     * Linux trusts a socket of root or of the unit's user, and Windows one whose process descends
     * from the service's or runs the install's own FrankenPHP as this window's user. A developer's
     * window opened with --port=N also trusts its own user's other programs. Both judge the
     * connection's server side and every listener, and a recorded parent created after its child
     * ends the Windows walk.
     */
    public function testEachPlatformTrustsOnlyTheAccountsTheServerRunsAs(): void
    {
        $listener = $this->read('desktop/src/listener.rs');

        self::assertStringContainsString("pub fn serves(stream: &TcpStream) -> bool {\n    held_by(stream, &[Some(0), uid_of(LINUX_SERVER_USER)])", $listener);
        self::assertStringContainsString('held_by(stream, &[Some(0), Some(unsafe { libc::getuid() }), uid_of(LINUX_SERVER_USER)])', $listener, 'A developer\'s window trusts its own user too.');
        self::assertStringContainsString('let trusted = [uid_of(LINUX_SERVER_USER)];', $listener, 'The claim code goes to the unit\'s user alone.');
        self::assertStringContainsString('const LINUX_TABLES: [&str; 2] = ["/proc/net/tcp", "/proc/net/tcp6"];', $listener);
        self::assertStringContainsString('let Some(tables) = linux_tables(&LINUX_TABLES) else { return false };', $listener);
        self::assertStringContainsString('Err(error) if error.kind() == std::io::ErrorKind::NotFound => {}', $listener);
        self::assertStringContainsString('ends.extend(server_end_uids(&text, server.port(), client.port()));', $listener);
        self::assertStringContainsString("!owners.is_empty() && !ends.is_empty() && owners.iter().chain(&ends).all(|uid| trusted.contains(&Some(*uid)))", $listener);
        self::assertStringContainsString('const LINUX_SERVER_USER: &str = "tabularr";', $listener);
        self::assertStringContainsString("User=tabularr\n", $this->read('deploy/linux/tabularr.service'));

        self::assertStringContainsString('for family in [AF_INET, AF_INET6]', $listener);
        self::assertStringContainsString('let Some(ends) = owning_pids(port, Some(client_port)) else { return false };', $listener);
        self::assertMatchesRegularExpression(
            '/listeners\.iter\(\)\.chain\(&ends\)\.all\(\|&pid\| \{\s*service\.is_some_and\(\|service\| descends_from\(pid, service, &processes\)\)\s*\|\| \(own\.as_ref\(\)\.is_some_and\(\|own\| process_runs_as\(pid, own\)\)\s*&& \(any_own_program\s*\|\| installed\.as_deref\(\)\.is_some_and\(\|installed\| \{\s*program_of\(pid\)\.is_some_and\(\|program\| super::same_windows_path\(&program, installed\)\)/',
            $listener,
        );
        self::assertStringContainsString('Some(parent) if parent.created <= child.created => current = child.parent,', $listener);
        self::assertStringContainsString('crate::shape::SERVICE_NAME', $listener);
    }

    /**
     * An open window keeps asking who holds the port, opens the address that check judges, and
     * reloads after a restart only when the shell says the Server is back.
     */
    public function testAnOpenWindowKeepsJudgingTheServer(): void
    {
        $endpoint = $this->read('desktop/src/endpoint.rs');
        self::assertStringContainsString('format!("http://127.0.0.1:{}/", self.port())', $endpoint);
        self::assertStringContainsString('TcpStream::connect_timeout(&address, timeout).is_ok_and(|stream| self.trusts()(&stream))', $endpoint);
        self::assertStringNotContainsString('pub fn is_listening(', $endpoint, 'A bare connect reads any holder of the port as the Server.');

        $main = $this->read('desktop/src/main.rs');
        self::assertStringContainsString('if shell.endpoint.is_held_by_the_server(ANSWER_PROBE) {', $main);
        self::assertStringContainsString('let launch = shell.endpoint.launch(ANSWER_PROBE);' . "\n" . '                match waiting.after(launch.as_deref()) {', $main);
        self::assertStringContainsString('&& url.host_str() == Some("127.0.0.1")' . "\n", $main);
        self::assertStringContainsString(
            '.is_some_and(|shell| shell.endpoint.is_held_by_the_server(endpoint::LOOPBACK_CONNECT))',
            $main,
            'A reload or a redirect to the Server\'s origin asks who holds the port, as the watcher does.',
        );

        $menu = $this->read('web/assets/js/app/system-menu.js');
        self::assertStringContainsString("serverMode = recoveryByShell ? \"restarting\" : \"\";", $menu);
        self::assertMatchesRegularExpression('/if \(recoveryByShell\) \{\s*waitForTheShell\(overlay\);\s*return;\s*\}\s*waitForRecovery\(overlay\);/', $menu);
        self::assertStringContainsString('recoverThroughTheShell();', $this->read('web/assets/js/app/desktop-server.js'));
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents);

        return $contents;
    }
}
