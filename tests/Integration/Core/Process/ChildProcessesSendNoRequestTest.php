<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Process;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

/**
 * A child process a test starts sends no request, because the test harness keeps
 * `APP_DISABLE_OUTBOUND_REQUESTS` in the environment that every child inherits.
 *
 * A scan's parallel lanes are such children, and each boots its own HTTP client, so a stand-in
 * transport inside the test never reaches them. The child here sends one GET through Tabularr's
 * own client to a listener on this machine, and the listener must see no connection.
 */
final class ChildProcessesSendNoRequestTest extends TestCase
{
    /** @var resource */
    private $listener;

    private int $port = 0;

    protected function setUp(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($listener, $errstr ?? '');
        $this->listener = $listener;
        $name = (string) stream_socket_get_name($listener, false);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    protected function tearDown(): void
    {
        fclose($this->listener);
        parent::tearDown();
    }

    public function testAChildStartedWithTheTestsEnvironmentRefusesItsRequest(): void
    {
        $answer = $this->runChild([]);

        self::assertFalse($answer['ok']);
        self::assertSame('This server sends no requests, because APP_DISABLE_OUTBOUND_REQUESTS is set.', $answer['error']);
        self::assertFalse($this->listenerWasConnectedTo(), 'The child connected to the listener.');
    }

    /** The same child does connect when the switch is taken out of its environment, so the test above can fail. */
    public function testTheSameChildConnectsWithoutTheSwitch(): void
    {
        $environment = getenv();
        unset($environment['APP_DISABLE_OUTBOUND_REQUESTS']);

        $this->runChild($environment);

        self::assertTrue($this->listenerWasConnectedTo());
    }

    /** A test that takes the switch out of the environment and leaves it out, as a careless `tearDown()` would. */
    public function testATestMayTakeTheSwitchOut(): void
    {
        putenv('APP_DISABLE_OUTBOUND_REQUESTS');

        self::assertFalse(getenv('APP_DISABLE_OUTBOUND_REQUESTS'));
    }

    /** The harness puts the switch back before the next test, so its children send nothing either. */
    #[Depends('testATestMayTakeTheSwitchOut')]
    public function testTheNextTestHasTheSwitchAgain(): void
    {
        self::assertSame('1', getenv('APP_DISABLE_OUTBOUND_REQUESTS'));
        self::assertFalse($this->runChild([])['ok']);
        self::assertFalse($this->listenerWasConnectedTo());
    }

    /**
     * Runs the child to its end and returns what it printed.
     *
     * @param array<string, string> $environment the child's whole environment, or none to inherit this process's
     * @return array{ok: bool, error: string|null}
     */
    private function runChild(array $environment): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/Support/Http/send_one_request.php', 'http://127.0.0.1:' . $this->port . '/api/v3/system/status'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment === [] ? null : $environment,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $answer = json_decode(trim($output), true);
        self::assertIsArray($answer, 'The child printed no answer. Its errors: ' . $errors);

        return ['ok' => (bool) ($answer['ok'] ?? true), 'error' => is_string($answer['error'] ?? null) ? $answer['error'] : null];
    }

    private function listenerWasConnectedTo(): bool
    {
        $connection = @stream_socket_accept($this->listener, 0.3);
        if ($connection === false) {
            return false;
        }
        fclose($connection);

        return true;
    }
}
