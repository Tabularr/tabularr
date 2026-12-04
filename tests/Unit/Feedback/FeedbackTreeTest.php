<?php

declare(strict_types=1);

namespace Tests\Unit\Feedback;

use FeedbackSite\Form\FormToken;
use FeedbackSite\Form\Submission;
use FeedbackSite\Inbox\Cookies;
use FeedbackSite\Inbox\SessionFile;
use FeedbackSite\Limits\Ledger;
use PHPUnit\Framework\TestCase;

/**
 * Builds a tree and runs its own front controller, as the host does, without a database.
 *
 * The other tests hand the form its request. This one reads it from the server's own variables.
 * `FeedbackOverMariaDbTest` runs the same tree over MariaDB.
 */
final class FeedbackTreeTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        self::$base = sys_get_temp_dir() . '/tabularr-feedback-tree-' . bin2hex(random_bytes(6));
        mkdir(self::$base);
        [$code, $output] = self::command([PHP_BINARY, self::ROOT . '/feedback/bin/build.php', '--preview', '--web-root=public_html', '--out=' . self::$base . '/tree']);
        self::assertSame(0, $code, $output);
        file_put_contents(self::$base . '/request.php', <<<'PHP'
            <?php
            $given   = json_decode(stream_get_contents(STDIN), true);
            $_SERVER = $given['server'] + $_SERVER;
            $_POST   = $given['post'];
            $_COOKIE = $given['cookie'] ?? [];
            $_GET    = $given['get'] ?? [];
            ob_start();
            require $given['index'];
            $body = ob_get_clean();
            print json_encode([http_response_code(), $body]);
            PHP);
    }

    public static function tearDownAfterClass(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir(self::$base);
    }

    protected function setUp(): void
    {
        foreach (['tree/state/ledger.json', 'tree/state/inbox.json', 'tree/private/config.json'] as $file) {
            is_file(self::$base . '/' . $file) && unlink(self::$base . '/' . $file);
        }
    }

    public function testABuiltTreeHoldsItsWebRootAndNoState(): void
    {
        self::assertFileExists(self::$base . '/tree/public_html/index.php');
        self::assertDirectoryDoesNotExist(self::$base . '/tree/public');
        self::assertFileExists(self::$base . '/tree/data/release.json');
        self::assertDirectoryDoesNotExist(self::$base . '/tree/src/Dev');
        self::assertDirectoryDoesNotExist(self::$base . '/tree/private');
        foreach (['bin/check-host.php', 'bin/hourly.php', 'bin/nightly.php', 'database/001-messages.sql'] as $file) {
            self::assertFileExists(self::$base . '/tree/' . $file);
        }
    }

    /** A host without its config keeps no message, and says so before anyone types. */
    public function testWithoutAConfigTheFormSaysItIsNotWorking(): void
    {
        [$status, $body] = $this->request(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/?x=1']);

        self::assertSame(503, $status);
        self::assertStringContainsString('<form class="fb-form"', $body);
        self::assertStringContainsString('The form is not working', $body);
    }

    /** @return iterable<string, array{array<string, string>, int}> */
    public static function badRequests(): iterable
    {
        yield 'a large body' => [['CONTENT_LENGTH' => '200000'], 413];
        yield 'a file' => [['CONTENT_TYPE' => 'multipart/form-data; boundary=x'], 415];
        yield 'another website' => [['HTTP_ORIGIN' => 'https://evil.example'], 403];
        yield 'a hidden website' => [['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'cross-site'], 403];
        yield 'another page' => [['REQUEST_URI' => '/sent'], 405];
        // An address that starts with two slashes was read as a host name, so this one sent the form.
        yield 'another page that starts with two slashes' => [['REQUEST_URI' => '//sent'], 405];
        yield 'another page that starts with three slashes' => [['REQUEST_URI' => '///sent?x=1'], 405];
    }

    /** @param array<string, string> $server */
    #[\PHPUnit\Framework\Attributes\DataProvider('badRequests')]
    public function testARequestNoFormSendsIsRefused(array $server, int $status): void
    {
        $this->configure(1);
        self::assertSame($status, $this->request($server + $this->posting(), $this->fields())[0]);
    }

    public function testADatabaseThatDoesNotAnswerKeepsTheTextAndShowsNoError(): void
    {
        $this->configure(1);
        [$status, $body, $errors] = $this->request($this->posting(), $this->fields());

        self::assertSame(503, $status);
        self::assertStringContainsString('The message could not be saved', $body);
        self::assertStringContainsString(">\nA column for the moon.</textarea>", $body);
        self::assertStringNotContainsString('moon', $errors);
        self::assertStringNotContainsString('feedback_user', $body . $errors);
        self::assertStringNotContainsString('PDO', $body);
    }

    /** The Inbox is the operator's alone, and its pages reach the database the config names. */
    public function testTheTreeOpensTheInboxToTheOperatorAlone(): void
    {
        $this->configure(1);
        self::assertSame(404, $this->request(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/inbox'])[0], 'The Inbox opened without a GitHub App.');

        $this->configure(1, ['operator_github_id' => 1001, 'github' => ['client_id' => 'Iv23liExample', 'client_secret' => str_repeat('s', 40)]]);
        [$status, $body] = $this->request(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/inbox']);
        self::assertSame(200, $status);
        self::assertStringContainsString('Sign In with GitHub', $body);
        self::assertSame(404, $this->request(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/inbox/download'])[0]);

        $token  = (string) (new SessionFile(self::$base . '/tree/state', time()))->startSession(1001, '');
        $cookie = [Cookies::SESSION => $token];
        foreach (['/inbox', '/inbox/download?days=3', '/inbox/12'] as $uri) {
            [$status, $body, $errors] = $this->request(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri], cookie: $cookie, get: ['days' => '3']);
            self::assertSame(503, $status, $uri . $errors);
            self::assertStringContainsString('The database does not answer.', $body);
            self::assertStringNotContainsString('feedback_user', $body . $errors);
        }
        self::assertSame(404, $this->request(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/inbox/12'], cookie: [Cookies::SESSION => str_repeat('0', 64)])[0]);
    }

    /**
     * Writes the config of a database on this machine's port, where nothing listens for port 1.
     *
     * @param array<string, mixed> $more Settings beside the address and the database.
     */
    private function configure(int $port, array $more = []): void
    {
        is_dir(self::$base . '/tree/private') || mkdir(self::$base . '/tree/private');
        file_put_contents(self::$base . '/tree/private/config.json', json_encode([
            'url'      => 'https://feedback.tabularr.com',
            'database' => ['host' => '127.0.0.1', 'port' => $port, 'name' => 'feedback', 'user' => 'feedback_user', 'password' => str_repeat('p', 24)],
        ] + $more, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function posting(): array
    {
        return [
            'REQUEST_METHOD'      => 'POST',
            'REQUEST_URI'         => '/',
            'REMOTE_ADDR'         => '203.0.113.7',
            'CONTENT_TYPE'        => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH'      => '300',
            'HTTP_HOST'           => 'feedback.tabularr.com',
            'HTTP_ORIGIN'         => 'https://feedback.tabularr.com',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];
    }

    /** @return array<string, string> */
    private function fields(): array
    {
        $now = time();

        return [
            'kind'            => 'idea',
            'message'         => 'A column for the moon.',
            'reply'           => 'sam@example.com',
            'app'             => '',
            Submission::TRAP  => '',
            Submission::TOKEN => FormToken::issue((string) (new Ledger(self::$base . '/tree/state'))->secret($now), $now - 60)->text,
        ];
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $post
     * @param list<string>          $options PHP's own options.
     * @param array<string, string> $cookie
     * @param array<string, string> $get
     * @return array{int, string, string} The status, the page, and what went to the error log.
     */
    private function request(array $server, array $post = [], array $options = [], array $cookie = [], array $get = []): array
    {
        [$code, $output, $errors] = self::command(
            [PHP_BINARY, ...$options, self::$base . '/request.php'],
            json_encode(['server' => $server, 'post' => (object) $post, 'cookie' => (object) $cookie, 'get' => (object) $get, 'index' => self::$base . '/tree/public_html/index.php'], JSON_THROW_ON_ERROR),
        );
        self::assertSame(0, $code, $output . $errors);
        $answer = json_decode($output, true);
        self::assertIsArray($answer, $output . $errors);
        self::assertIsString($answer[1] ?? null);

        return [is_int($answer[0] ?? null) ? $answer[0] : 200, $answer[1], $errors];
    }

    /**
     * @param list<string> $command
     * @return array{int, string, string}
     */
    private static function command(array $command, string $input = ''): array
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    }
}
