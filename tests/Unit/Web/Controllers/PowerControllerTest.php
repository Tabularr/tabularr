<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Lifecycle\LifecycleSupervision;
use App\Core\Lifecycle\PowerIntentFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\RunningTaskInspector;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Web\Controllers\PowerController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every refusal path here is asserted twice: the status code the browser sees, and
 * that no intent file was written. The second assertion is the one that matters. A
 * controller that returned 403 while still leaving an intent on disk would hand the
 * supervisor a restart nobody authorised, and a status-code-only test would pass.
 *
 * Real CsrfService and PowerIntentFile objects rather than mocks: a mocked collaborator
 * whose methods default to returning nothing would make every gate here refuse, and the
 * suite would go green while proving only that the mocks were mocks.
 */
final class PowerControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TOKEN = 'test-csrf-token';

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('power-controller');

        // CsrfService reads $_SESSION directly, so the "valid token" state is simply a
        // session with the token in it.
        $_SESSION['_csrf_token'] = self::TOKEN;

        LifecycleSupervision::overrideForTests(true);
    }

    protected function tearDown(): void
    {
        LifecycleSupervision::overrideForTests(null);
        unset($_SESSION['_csrf_token']);

    }

    private function intentPath(): string
    {
        return $this->directory . '/' . PowerIntentFile::FILE_NAME;
    }

    /** @param Result<mixed>|null $running what the jobs table says; null = nothing running */
    private function controller(?Result $running = null, ?LoggerInterface $logger = null): PowerController
    {
        return new PowerController(
            new PowerIntentFile($this->intentPath()),
            $this->inspector($running),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $logger ?? self::createStub(LoggerInterface::class),
        );
    }

    /**
     * A real {@see RunningTaskInspector} over a doubled queue.
     *
     * The inspector is `final`, and the seam worth controlling is the census it reads
     * anyway. Doubling the inspector itself would assert this controller's reading of a
     * shape nothing proves the inspector produces.
     *
     * @param Result<mixed>|null $running what the jobs table says; null = nothing running
     */
    private function inspector(?Result $running = null): RunningTaskInspector
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('summarizeRunningByTaskKey')->willReturn(
            $running ?? Result::successWithArray([], 'nothing running'),
        );

        return new RunningTaskInspector(
            $queue,
            new TaskRegistry(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    /** A POST carrying the CSRF token the session expects. */
    private function validRequest(string $path): Request
    {
        return new Request('POST', $path, [], ['X-CSRF-Token' => self::TOKEN]);
    }

    /**
     * @param string $body
     * @return array<array-key, mixed>
     */
    private function decode(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testRestartRecordsTheIntentAndReportsSuccess(): void
    {
        $response = $this->controller()->restart($this->validRequest('/ui/system/power/restart'));

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->decode($response->getBody());
        self::assertTrue($payload['ok']);
        self::assertSame('restart', $payload['action']);

        self::assertFileExists($this->intentPath());
        self::assertSame('restart', explode("\n", (string) file_get_contents($this->intentPath()))[0]);
    }

    public function testShutdownRecordsTheIntentAndReportsSuccess(): void
    {
        $response = $this->controller()->shutdown($this->validRequest('/ui/system/power/shutdown'));

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->decode($response->getBody());
        self::assertTrue($payload['ok']);
        self::assertSame('shutdown', $payload['action']);

        self::assertSame('shutdown', explode("\n", (string) file_get_contents($this->intentPath()))[0]);
    }

    /**
     * Without a supervisor the intent file would be written and never read: the browser
     * would show "Restarting…" over an app that carries on running. Refusing is the
     * whole point of the check, so the absence of the file is the real assertion.
     */
    public function testAnUnsupervisedDeploymentIsRefusedAndWritesNothing(): void
    {
        LifecycleSupervision::overrideForTests(false);

        $response = $this->controller()->restart($this->validRequest('/ui/system/power/restart'));

        self::assertSame(409, $response->getStatusCode());
        $payload = $this->decode($response->getBody());
        self::assertFalse($payload['ok']);
        self::assertIsString($payload['error']);
        self::assertStringContainsString('supervisor', $payload['error']);
        self::assertFileDoesNotExist($this->intentPath());
    }

    public function testShutdownIsAlsoRefusedWhenUnsupervised(): void
    {
        LifecycleSupervision::overrideForTests(false);

        $response = $this->controller()->shutdown($this->validRequest('/ui/system/power/shutdown'));

        self::assertSame(409, $response->getStatusCode());
        self::assertFileDoesNotExist($this->intentPath());
    }

    /**
     * The dangerous direction: if the intent cannot be persisted, the browser must not
     * be told a restart is coming. The supervisor would stop the server, find no
     * instruction, and stay down. A restart request that silently became a shutdown.
     */
    public function testAFailedWriteIsReportedAsAFailureRatherThanSuccess(): void
    {
        $blocker = $this->directory . '/blocked';
        file_put_contents($blocker, 'not a directory');

        $controller = new PowerController(
            new PowerIntentFile($blocker . '/nested/' . PowerIntentFile::FILE_NAME),
            $this->inspector(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
        );

        $response = $controller->restart($this->validRequest('/ui/system/power/restart'));

        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($this->decode($response->getBody())['ok']);
    }

    /**
     * The token may also arrive as a form field. The sign-out form posts that way, and
     * a future caller without htmx would too.
     */
    public function testTheTokenIsAlsoAcceptedFromTheRequestBody(): void
    {
        $request = new Request('POST', '/ui/system/power/restart', [], [], ['_csrf' => self::TOKEN]);

        $response = $this->controller()->restart($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertFileExists($this->intentPath());
    }

    // Quit: App mode's window close

    // The difference from shutdown is the guard in front of it, so every test below is
    // about the guard. Each refusal asserts the absence of the intent file for the same
    // reason the CSRF tests do: a 409 that still wrote an intent would stop the app while
    // telling the shell it had not.

    public function testQuitWithNothingRunningRecordsAShutdownIntent(): void
    {
        $response = $this->controller()->quit($this->validRequest('/ui/system/power/quit'));

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->decode($response->getBody());
        self::assertTrue($payload['ok']);
        // The response says "quit" because that is what was asked for, while the intent on
        // disk says "shutdown" because that is the only word the supervisor knows.
        self::assertSame('quit', $payload['action']);
        self::assertSame('shutdown', explode("\n", (string) file_get_contents($this->intentPath()))[0]);
    }

    public function testQuitIsRefusedWhileATaskIsRunningAndNamesIt(): void
    {
        $running = Result::successWithArray([TaskKeys::scan('scan') => 1], 'one running');

        $response = $this->controller($running)->quit($this->validRequest('/ui/system/power/quit'));

        self::assertSame(409, $response->getStatusCode());
        $payload = $this->decode($response->getBody());
        self::assertFalse($payload['ok']);
        self::assertTrue($payload['busy']);

        // Named, not counted. The shell puts this straight in front of the user, and
        // "1 task is running" would send them to the dashboard to find out which.
        $label = (new TaskRegistry())->get(TaskKeys::scan('scan'))?->getLabel() ?? TaskKeys::scan('scan');
        self::assertIsString($payload['tasks']);
        self::assertStringContainsString($label, $payload['tasks']);

        self::assertFileDoesNotExist($this->intentPath());
    }

    /**
     * Failing closed. "I could not read the jobs table" is not "nothing is running", and
     * the two answers differ by an interrupted library scan. The user still has Quit anyway
     * in the shell's dialog, so the safe direction costs a click.
     */
    public function testQuitFailsClosedWhenTheJobsTableCannotBeRead(): void
    {
        $running = Result::databaseFailure('could not read the jobs table')->withCategory('TaskQueueRepository');

        $response = $this->controller($running)->quit($this->validRequest('/ui/system/power/quit'));

        self::assertSame(409, $response->getStatusCode());
        $payload = $this->decode($response->getBody());
        self::assertFalse($payload['ok']);
        self::assertTrue($payload['busy']);
        self::assertFileDoesNotExist($this->intentPath());
    }

    /** What the shell's "Quit anyway" sends after the user has read which tasks are running. */
    public function testForceQuitsThroughARunningTask(): void
    {
        $running = Result::successWithArray([TaskKeys::scan('scan') => 1], 'one running');
        $request = new Request(
            'POST',
            '/ui/system/power/quit',
            [],
            ['X-CSRF-Token' => self::TOKEN],
            ['force' => '1'],
        );

        $logger = new SpyLogger();
        $response = $this->controller($running, $logger)->quit($request);

        self::assertSame(['Quit forced; not checking for running tasks.'], $logger->messagesAt(LogLevel::Notice));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->decode($response->getBody())['ok']);
        self::assertSame('shutdown', explode("\n", (string) file_get_contents($this->intentPath()))[0]);
    }

    public function testQuitIsRefusedWhenUnsupervised(): void
    {
        LifecycleSupervision::overrideForTests(false);

        $response = $this->controller()->quit($this->validRequest('/ui/system/power/quit'));

        self::assertSame(409, $response->getStatusCode());
        self::assertFileDoesNotExist($this->intentPath());
    }
}
