<?php

declare(strict_types=1);

namespace Tests\Integration\Feedback;

use FeedbackSite\Form\Kind;
use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Inbox\Cookies;
use FeedbackSite\Inbox\Csv;
use FeedbackSite\Inbox\MariaDbMessages;
use FeedbackSite\Inbox\Message;
use FeedbackSite\Inbox\Messages;
use FeedbackSite\Inbox\SessionFile;
use FeedbackSite\Store\Database;
use Tests\Support\Feedback\FeedbackMariaDbTestCase;

/**
 * Holds the Inbox's reading of `messages` over MariaDB: newest first, in pages, whole, and in the parts a
 * download reads, with the widest characters and the longest messages.
 */
final class InboxOverMariaDbTest extends FeedbackMariaDbTestCase
{
    public function testTenThousandMessagesReadNewestFirstInPagesAndEachOnceInParts(): void
    {
        $this->add(10_000);
        $inbox = new MariaDbMessages(new Database($this->config));

        self::assertSame(10_000, $inbox->count());
        self::assertSame(range(10_000, 9_951), array_map(static fn(Message $message): int => $message->id, $inbox->page(0, 50)));
        self::assertSame(range(50, 1), array_map(static fn(Message $message): int => $message->id, $inbox->page(9_950, 50)));
        self::assertSame([], $inbox->page(10_000, 50));
        self::assertSame('Message 1', $inbox->find(1)?->message);
        self::assertNull($inbox->find(10_001));

        $seen = [];
        for ($part = $inbox->before(PHP_INT_MAX, null, 500); $part !== []; $part = $inbox->before($part[count($part) - 1]->id, null, 500)) {
            array_push($seen, ...array_map(static fn(Message $message): int => $message->id, $part));
        }
        self::assertSame(range(10_000, 1), $seen);
    }

    public function testALongMessageIsCutInTheListAndWholeOnItsPage(): void
    {
        $text = str_repeat('😀', 4_999) . '界';
        $this->admin->prepare("INSERT INTO messages (form, kind, message, reply, app, received_at) VALUES ('a', 'problem', ?, ?, ?, '2026-12-01 18:00:00')")
            ->execute([$text, str_repeat('界', 190) . '@b.c', "=cmd|' /C calc'!A0"]);
        $inbox = new MariaDbMessages(new Database($this->config));

        $listed = $inbox->page(0, 50)[0];
        self::assertSame(Messages::START, mb_strlen($listed->message, 'UTF-8'));
        self::assertSame(Kind::Problem, $listed->kind);
        $whole = $inbox->find($listed->id);
        self::assertSame($text, $whole?->message);
        self::assertSame('2026-12-01 18:00:00', $whole->receivedAt);
        self::assertStringContainsString(Csv::cell("'=cmd|' /C calc'!A0"), Csv::message($whole));
    }

    public function testTheLastDaysAreTheMessagesThatArrivedSinceThen(): void
    {
        $this->add(3, '2026-11-01 00:00:00');
        $this->add(2, '2026-11-30 12:00:00', 4);
        $this->add(1, '2026-12-01 18:59:59', 6);
        $inbox = new MariaDbMessages(new Database($this->config));

        // A bulk insert can leave a gap in the ids, so the messages are told apart by their text.
        $since = $inbox->before(PHP_INT_MAX, '2026-11-30 12:00:00', 500);
        self::assertSame(['Message 6', 'Message 5', 'Message 4'], self::texts($since));
        self::assertSame(['Message 6'], self::texts($inbox->before(PHP_INT_MAX, '2026-11-30 12:00:01', 500)));
        self::assertSame(['Message 5', 'Message 4'], self::texts($inbox->before($since[0]->id, '2026-11-30 12:00:00', 500)));
    }

    /** A built tree's own front controller opens the Inbox over MariaDB to the operator's session alone. */
    public function testABuiltTreeShowsTheOperatorTheTableAndTheDownload(): void
    {
        $this->add(120);
        $this->admin->prepare("INSERT INTO messages (form, kind, message, reply, app, received_at) VALUES ('odd', 'other', ?, 'zoë@example.com', '', '2026-12-01 19:00:00')")->execute(['<b>déjà</b> "x"']);
        $tree = $this->root . '/built';
        [$code, $output] = self::command([PHP_BINARY, self::ROOT . '/feedback/bin/build.php', '--preview', '--web-root=public_html', '--out=' . $tree]);
        self::assertSame(0, $code, $output);
        mkdir($tree . '/private');
        $config = (array) json_decode((string) file_get_contents($this->root . '/' . FeedbackConfig::FILE), true);
        file_put_contents($tree . '/' . FeedbackConfig::FILE, json_encode($config + ['operator_github_id' => 1001, 'github' => ['client_id' => 'Iv23liExample', 'client_secret' => str_repeat('s', 40)]], JSON_THROW_ON_ERROR));
        $token = (string) (new SessionFile($tree . '/state', time()))->startSession(1001, '');

        [$status, $body] = $this->request($tree, '/inbox', [Cookies::SESSION => $token]);
        self::assertSame(200, $status, $body);
        self::assertStringContainsString('121 messages, newest first.', $body);
        self::assertStringContainsString('<bdi>&lt;b&gt;déjà&lt;/b&gt; &quot;x&quot;</bdi>', $body);
        self::assertStringContainsString('href="/inbox?page=3">Older</a>', $this->request($tree, '/inbox?page=2', [Cookies::SESSION => $token], ['page' => '2'])[1]);

        [$status, $csv] = $this->request($tree, '/inbox/download', [Cookies::SESSION => $token]);
        self::assertSame(200, $status);
        self::assertStringStartsWith(Csv::BOM . Csv::row(Csv::HEADINGS) . Csv::row(['2026-12-01 19:00:00', 'Other', 'zoë@example.com', '', '<b>déjà</b> "x"']), $csv);
        self::assertSame(122, substr_count($csv, "\r\n"));

        self::assertSame(404, $this->request($tree, '/inbox/download', [])[0]);
    }

    /**
     * The text of each message.
     *
     * @param list<Message> $messages
     * @return list<string>
     */
    private static function texts(array $messages): array
    {
        return array_map(static fn(Message $message): string => $message->message, $messages);
    }

    /**
     * Runs a GET of the tree's own front controller.
     *
     * @param array<string, string> $cookie
     * @param array<string, string> $get
     * @return array{int, string}
     */
    private function request(string $tree, string $uri, array $cookie, array $get = []): array
    {
        $script = $this->root . '/request.php';
        file_put_contents($script, '<?php $given = json_decode(stream_get_contents(STDIN), true); $_SERVER = $given["server"] + $_SERVER; $_COOKIE = $given["cookie"]; $_GET = $given["get"];'
            . ' $body = ""; ob_start(static function (string $part) use (&$body): string { $body .= $part; return ""; });'
            . ' require $given["index"]; ob_end_flush(); print json_encode([http_response_code(), $body]);');
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '203.0.113.7', 'HTTP_HOST' => 'feedback.tabularr.com'];
        $process = proc_open([...self::php(), $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode(['server' => $server, 'cookie' => (object) $cookie, 'get' => (object) $get, 'index' => $tree . '/public_html/index.php'], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $output . $errors);
        $answer = json_decode($output, true);
        self::assertIsArray($answer, $output . $errors);

        return [is_int($answer[0] ?? null) ? $answer[0] : 200, is_string($answer[1] ?? null) ? $answer[1] : ''];
    }

    /**
     * @param list<string> $command
     * @return array{int, string}
     */
    private static function command(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    }
}
