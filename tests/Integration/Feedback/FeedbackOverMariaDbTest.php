<?php

declare(strict_types=1);

namespace Tests\Integration\Feedback;

use FeedbackSite\Form\FormToken;
use FeedbackSite\Form\Submission;
use FeedbackSite\Host\HostCheck;
use FeedbackSite\Host\Hourly;
use FeedbackSite\Host\Nightly;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Store\Database;
use FeedbackSite\Store\MessageStore;
use FeedbackSite\Store\Schema;
use Tests\Support\Feedback\FeedbackMariaDbTestCase;
use Tests\Support\Feedback\KeptNotices;

/**
 * Holds the feedback website over MariaDB: what a message keeps, the ceiling, the hourly notice, the nightly
 * deletion, the host check, and a built tree.
 */
final class FeedbackOverMariaDbTest extends FeedbackMariaDbTestCase
{
    public function testAMessageIsWrittenWithWhatTheFormSaysAndNoInternetAddress(): void
    {
        $token = $this->token();
        self::assertSent($this->post(['kind' => 'problem', 'message' => "Line one\r\nLine two", 'reply' => 'sam@example.com', 'app' => 'Tabularr 0.1.0', Submission::TOKEN => $token]));

        $statement = $this->admin->query('SELECT form, kind, message, reply, app, received_at FROM messages');
        self::assertNotFalse($statement);
        self::assertSame([[
            'form'        => explode('.', $token)[1],
            'kind'        => 'problem',
            'message'     => "Line one\nLine two",
            'reply'       => 'sam@example.com',
            'app'         => 'Tabularr 0.1.0',
            'received_at' => '2026-12-01 19:00:00',
        ]], $statement->fetchAll(\PDO::FETCH_ASSOC));
        foreach ([self::ADDRESS, bin2hex((string) inet_pton(self::ADDRESS))] as $address) {
            self::assertStringNotContainsString($address, $this->everything());
        }
    }

    /** The widest characters at the limit fit, and a value too long for its column is refused whole. */
    public function testTheLongestMessageFitsAndNothingIsCut(): void
    {
        self::assertSent($this->post(['message' => str_repeat('😀', 5000), 'reply' => str_repeat('界', 190) . '@b.c', 'app' => str_repeat('界', 200)]));
        self::assertSame(['5000'], $this->column('SELECT CHAR_LENGTH(message) FROM messages'));

        $this->expectException(\PDOException::class);
        $this->admin->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $this->admin->exec("INSERT INTO messages (form, kind, message, reply, app, received_at) VALUES ('a', 'idea', 'x', REPEAT('a', 201), '', '2026-12-01 00:00:00')");
    }

    /** The ledger keeps a sent form for a day. Should it lose that, the table still holds the form once. */
    public function testTheSameFormIsWrittenOnceWhenTheLedgerForgetsIt(): void
    {
        $token = $this->token();
        self::assertSent($this->post([Submission::TOKEN => $token]));
        $ledger = (array) json_decode((string) file_get_contents($this->state . '/ledger.json'), true);
        file_put_contents($this->state . '/ledger.json', json_encode(['forms' => []] + $ledger, JSON_THROW_ON_ERROR));

        self::assertKept(422, 'The message this page held was sent before', $this->post([Submission::TOKEN => $token, 'message' => 'Again.'], self::NOW + 10), 'Again.');
        self::assertSame(1, $this->messageCount());
    }

    public function testAFullTableKeepsTheTextAndAddsNothing(): void
    {
        $this->add(MessageStore::MOST);
        self::assertKept(503, 'The form holds 20,000 messages, the most it keeps', $this->post());
        self::assertSame(MessageStore::MOST, $this->messageCount());

        $this->admin->exec('DELETE FROM messages ORDER BY id LIMIT 1');
        self::assertSent($this->post([], self::NOW + 60));
        self::assertKept(503, 'the most it keeps', $this->post([], self::NOW + 120));
    }

    /** Several requests for the last place: one takes it, and the table never holds more. */
    public function testManyAtTheLastPlaceTakeItOnce(): void
    {
        $this->add(MessageStore::MOST - 1);
        $script = $this->root . '/many.php';
        file_put_contents($script, '<?php require ' . var_export(self::ROOT . '/vendor/autoload.php', true) . ';'
            . '$config = \FeedbackSite\Host\FeedbackConfig::load($argv[1]);'
            . '$store = new \FeedbackSite\Store\MariaDbMessageStore(new \FeedbackSite\Store\Database($config));'
            . '$answer = $store->keep(new \FeedbackSite\Form\Submission(message: "Last place"), $argv[2], ' . self::NOW . ');'
            . 'print $answer === null ? "kept" : $answer->name;');
        $running = [];
        foreach (range(1, 6) as $number) {
            $process = proc_open([...self::php(), $script, $this->root, str_pad((string) $number, 24, 'f', STR_PAD_LEFT)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $running[] = [$process, $pipes[1], $pipes[2]];
        }
        $answers = [];
        foreach ($running as [$process, $output, $errors]) {
            $answers[] = stream_get_contents($output);
            stream_get_contents($errors);
            proc_close($process);
        }
        sort($answers);

        self::assertSame(['Full', 'Full', 'Full', 'Full', 'Full', 'kept'], $answers);
        self::assertSame(MessageStore::MOST, $this->messageCount());
    }

    /** A server can start each connection without autocommit. A message the form calls sent still stays. */
    public function testASentMessageStaysWhereTheServerCommitsNothingOfItself(): void
    {
        $grants = implode("\n", $this->column('SHOW GRANTS'));
        if (preg_match('/\bSUPER\b|ALL PRIVILEGES ON \*\.\*/', $grants) !== 1) {
            self::markTestSkipped('The user that may change tables cannot set autocommit for the server, which needs SUPER.');
        }
        $this->admin->exec('SET GLOBAL autocommit = 0');
        try {
            self::assertSent($this->post());
            $this->add(1, '2024-01-01 00:00:00', 50);
            Nightly::work(new Database($this->config), self::NOW);
        } finally {
            $this->admin->exec('SET GLOBAL autocommit = 1');
        }

        self::assertSame(['A column for the moon.'], $this->column('SELECT message FROM messages'), 'The sent message stays, and the night deleted the old one.');
    }

    /**
     * An import or a table change holds the table. A send waits seconds for it, never minutes, and says
     * that it was not sent; the waits behind it say so too.
     */
    public function testASendBehindAHeldTableIsRefusedWithinSeconds(): void
    {
        $script = $this->root . '/held.php';
        file_put_contents($script, '<?php require ' . var_export(self::ROOT . '/vendor/autoload.php', true) . ';'
            . '$config = \FeedbackSite\Host\FeedbackConfig::load($argv[1]);'
            . '$answer = (new \FeedbackSite\Store\MariaDbMessageStore(new \FeedbackSite\Store\Database($config)))->keep(new \FeedbackSite\Form\Submission(message: "Behind a held table"), $argv[2], ' . self::NOW . ');'
            . 'print $answer === null ? "kept" : $answer->name;');
        $this->admin->exec('LOCK TABLES messages READ');
        $running = [];
        foreach (['a', 'b'] as $form) {
            $process = proc_open([...self::php(), $script, $this->root, str_repeat($form, 24)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $running[] = [$process, $pipes[1], $pipes[2]];
            usleep(300_000);
        }
        $start = microtime(true);
        while (array_any($running, static fn(array $one): bool => proc_get_status($one[0])['running']) && microtime(true) - $start < 40) {
            usleep(100_000);
        }
        $answers = [];
        foreach ($running as [$process, $output, $errors]) {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
                $answers[] = 'still waiting after 40 seconds';
            } else {
                $answers[] = (string) stream_get_contents($output) . (string) stream_get_contents($errors);
            }
            proc_close($process);
        }
        $this->admin->exec('UNLOCK TABLES');

        self::assertSame(['NotKept', 'NotKept'], $answers);
        usleep(500_000);
        self::assertSame(0, $this->messageCount(), 'A send the form refused is written later all the same.');
    }

    /** A server that stops answering frees the request, so the form says that the message was not sent. */
    public function testAServerThatStopsAnsweringFreesTheRequest(): void
    {
        $start = microtime(true);
        $this->expectException(\FeedbackSite\Store\DatabaseFailure::class);
        try {
            (new Database($this->config))->number('SELECT SLEEP(?)', [Database::READ_SECONDS + 5]);
        } finally {
            self::assertLessThan(Database::READ_SECONDS + 3, microtime(true) - $start, 'The answer that never came was waited for to its end.');
        }
    }

    public function testADatabaseThatRefusesTheUserKeepsTheTextAndCountsNothing(): void
    {
        $this->configure(['password' => 'not-the-password-of-24-letters']);
        for ($i = 0; $i < Ledger::MESSAGES_A_SENDER + 1; $i++) {
            self::assertKept(503, 'The message could not be saved', $this->post([], self::NOW + $i * 60));
        }

        $this->configure();
        self::assertSent($this->post([], self::NOW + 600));
        self::assertSame(1, $this->messageCount());
    }

    public function testTheHourMailsHowManyArrivedOnceAnHourAndNothingOfThem(): void
    {
        $mail = new KeptNotices();
        self::assertSame("No message arrived since the last notice.\n", $this->hour($mail, self::NOW));

        foreach (['First wish', 'Second wish', 'Third wish'] as $i => $text) {
            self::assertSent($this->post(['message' => $text, 'reply' => 'sam@example.com'], self::NOW + $i * 60));
        }
        self::assertSame("A notice of 3 new messages was sent.\n", $this->hour($mail, self::NOW + 1800));
        self::assertCount(1, $mail->sent);
        self::assertSame('Tabularr feedback: 3 new messages', $mail->sent[0]['subject']);
        self::assertStringContainsString('https://feedback.tabularr.com/inbox', $mail->sent[0]['text']);
        foreach (['wish', 'sam@', self::ADDRESS] as $kept) {
            self::assertStringNotContainsString($kept, $mail->sent[0]['subject'] . $mail->sent[0]['text']);
        }

        self::assertSent($this->post(['message' => 'Fourth wish'], self::NOW + 1900));
        self::assertSame("A notice was sent in this hour already.\n", $this->hour($mail, self::NOW + 3599), 'Two notices came in one hour.');
        self::assertSame("A notice of 1 new message was sent.\n", $this->hour($mail, self::NOW + 3600));
        self::assertSame("No message arrived since the last notice.\n", $this->hour($mail, self::NOW + 7200));
        self::assertCount(2, $mail->sent);
    }

    public function testANoticeTheMailRefusedIsTriedTheNextHourWithEveryMessage(): void
    {
        $mail = new KeptNotices();
        self::assertSent($this->post());
        $mail->refuse = true;
        self::assertSame("The mail server did not take the notice of 1 new message. The next hour tries again.\n", $this->hour($mail, self::NOW + 60));

        $mail->refuse = false;
        self::assertSent($this->post([], self::NOW + 120));
        self::assertSame("A notice of 2 new messages was sent.\n", $this->hour($mail, self::NOW + 3600));
    }

    /** The host's clock steps back past the hour. The hour it now reads mails no second notice. */
    public function testAClockThatGoesBackSendsNoSecondNoticeInTheHour(): void
    {
        $mail = new KeptNotices();
        self::assertSent($this->post());
        self::assertSame("A notice of 1 new message was sent.\n", $this->hour($mail, self::NOW + 300));
        self::assertSent($this->post(['message' => 'After the notice'], self::NOW + 400));

        self::assertSame("A notice was sent in this hour already.\n", $this->hour($mail, self::NOW - 600), 'Two notices came within an hour.');
        self::assertSame("A notice of 1 new message was sent.\n", $this->hour($mail, self::NOW + 3600));
        self::assertCount(2, $mail->sent);
    }

    /** A clock that once ran far ahead stops no notice for longer than an hour. */
    public function testAClockThatRanAheadStopsNoNoticeForLong(): void
    {
        $mail = new KeptNotices();
        self::assertSent($this->post());
        self::assertSame("A notice of 1 new message was sent.\n", $this->hour($mail, self::NOW + 86_400));
        self::assertSent($this->post(['message' => 'After the clock was put right'], self::NOW + 60));

        self::assertSame("A notice of 1 new message was sent.\n", $this->hour($mail, self::NOW + 120));
    }

    public function testTheNoticeSaysWhenTheFormIsFull(): void
    {
        $mail = new KeptNotices();
        $this->add(MessageStore::MOST);
        self::assertSame("A notice of 20,000 new messages was sent.\n", $this->hour($mail, self::NOW));
        self::assertStringContainsString('The Inbox holds 20,000 messages, the most it keeps', $mail->sent[0]['text']);
    }

    public function testTwoHoursAtOnceSendOneNotice(): void
    {
        $mail = new KeptNotices();
        self::assertSent($this->post());
        $held = new Database($this->config);
        self::assertTrue($held->takeLock('hourly', 0));

        ob_start();
        self::assertSame(0, Hourly::run($this->root, self::NOW + 60, $mail));
        self::assertSame("The hour before is still at work.\n", ob_get_clean());
        self::assertSame([], $mail->sent);
        $held->freeLock('hourly');
        ob_start();
        self::assertSame(0, Hourly::run($this->root, self::NOW + 60, $mail));
        self::assertSame("A notice of 1 new message was sent.\n", ob_get_clean());
        self::assertCount(1, $mail->sent);
    }

    public function testTheNightDeletesAMessageTwelveMonthsAfterItArrived(): void
    {
        $this->add(3, '2025-12-01 18:59:59', 1);
        $this->add(2, '2025-12-01 19:00:00', 10);
        $this->add(1, '2026-06-01 00:00:00', 20);

        self::assertSame("Deleted 3 messages that arrived before 2025-12-01 19:00:00 UTC.\n", Nightly::work(new Database($this->config), self::NOW));
        self::assertSame(['2025-12-01 19:00:00', '2025-12-01 19:00:00', '2026-06-01 00:00:00'], $this->column('SELECT received_at FROM messages ORDER BY id'));
        self::assertSame("Deleted 0 messages that arrived before 2025-12-01 19:00:00 UTC.\n", Nightly::work(new Database($this->config), self::NOW));
    }

    public function testTheNightDeletesALargeBacklogInParts(): void
    {
        $this->add(MessageStore::MOST, '2024-01-01 00:00:00');
        self::assertSame("Deleted 20,000 messages that arrived before 2025-12-01 19:00:00 UTC.\n", Nightly::work(new Database($this->config), self::NOW));
        self::assertSame(0, $this->messageCount());
    }

    public function testTheHostCheckReadsTheServerTheTablesAndTheRights(): void
    {
        $said = $this->check();
        self::assertStringContainsString('ok    The database is MariaDB 11.8.9.', $said);
        self::assertStringContainsString('ok    The tables are version ' . Schema::VERSION . '.', $said);
        self::assertStringContainsString('ok    The database user can change no table.', $said);
        self::assertStringContainsString('ok    The database user may read, add, change, and delete messages.', $said);
        self::assertStringNotContainsString($this->named['password'], $said);

        $this->configure(['user' => $this->named['admin_user'], 'password' => $this->named['admin_password']]);
        $said = $this->check();
        self::assertMatchesRegularExpression('/^FAIL  Take these away from the database user: .*ALL PRIVILEGES/m', $said);
        self::assertStringNotContainsString($this->named['admin_password'], $said);

        $this->admin->exec('DELETE FROM schema_versions');
        self::assertStringContainsString('FAIL  The tables are version 0 and this upload needs ' . Schema::VERSION . '.', $this->check());
    }

    /** The built tree, as the host runs it: its front controller reads the config and writes the row. */
    public function testABuiltTreeWritesAMessageAndCountsTheConnectionAlone(): void
    {
        $tree = $this->root . '/built';
        [$code, $output] = self::command([PHP_BINARY, self::ROOT . '/feedback/bin/build.php', '--preview', '--web-root=public_html', '--out=' . $tree]);
        self::assertSame(0, $code, $output);
        mkdir($tree . '/private');
        copy($this->root . '/' . \FeedbackSite\Host\FeedbackConfig::FILE, $tree . '/' . \FeedbackSite\Host\FeedbackConfig::FILE);
        try {
            for ($i = 0; $i < Ledger::MESSAGES_A_SENDER; $i++) {
                self::assertSame(303, $this->request($tree, [])[0]);
            }
            [$status, $body] = $this->request($tree, ['HTTP_X_FORWARDED_FOR' => '198.51.100.9', 'HTTP_CLIENT_IP' => '198.51.100.9']);
            self::assertSame(429, $status, $body);
            self::assertStringContainsString('from your internet address', $body);
            self::assertSame(Ledger::MESSAGES_A_SENDER, $this->messageCount());
        } finally {
            self::remove($tree);
        }
    }

    private function hour(KeptNotices $mail, int $now): string
    {
        return Hourly::work(new Database($this->config), $this->config, $mail, $now);
    }

    private function check(): string
    {
        ob_start();
        (new HostCheck($this->root))->run();

        return (string) ob_get_clean();
    }

    /**
     * Runs the tree's own front controller on a sent form, from the server's own variables.
     *
     * @param array<string, string> $server
     * @return array{int, string}
     */
    private function request(string $tree, array $server): array
    {
        $now  = time();
        $post = [
            'kind'            => 'idea',
            'message'         => 'A column for the moon.',
            'reply'           => '',
            'app'             => '',
            Submission::TRAP  => '',
            Submission::TOKEN => FormToken::issue((string) (new Ledger($tree . '/state'))->secret($now), $now - 60)->text,
        ];
        $server += [
            'REQUEST_METHOD'      => 'POST',
            'REQUEST_URI'         => '/',
            'REMOTE_ADDR'         => '203.0.113.7',
            'CONTENT_TYPE'        => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH'      => '300',
            'HTTP_HOST'           => 'feedback.tabularr.com',
            'HTTP_ORIGIN'         => 'https://feedback.tabularr.com',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];
        $script = $this->root . '/request.php';
        file_put_contents($script, '<?php $given = json_decode(stream_get_contents(STDIN), true); $_SERVER = $given["server"] + $_SERVER; $_POST = $given["post"];'
            . ' ob_start(); require $given["index"]; $body = ob_get_clean(); print json_encode([http_response_code(), $body]);');
        [$code, $output, $errors] = self::command([...self::php(), $script], json_encode(['server' => $server, 'post' => $post, 'index' => $tree . '/public_html/index.php'], JSON_THROW_ON_ERROR));
        self::assertSame(0, $code, $output . $errors);
        $answer = json_decode($output, true);
        self::assertIsArray($answer, $output . $errors);

        return [is_int($answer[0] ?? null) ? $answer[0] : 200, is_string($answer[1] ?? null) ? $answer[1] : ''];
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

    private static function remove(string $folder): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($folder);
    }
}
