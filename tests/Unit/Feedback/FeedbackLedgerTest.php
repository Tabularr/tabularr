<?php

declare(strict_types=1);

namespace Tests\Unit\Feedback;

use FeedbackSite\Form\FormToken;
use FeedbackSite\Form\Submission;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Limits\Reservation;

/**
 * Holds the limits of the feedback form and what its one file keeps.
 */
final class FeedbackLedgerTest extends FeedbackSiteTestCase
{
    private const int DAY = 86_400;

    /** The first moment of the next UTC day. */
    private const int MIDNIGHT = self::NOW + 5 * 3600;

    public function testASenderIsRefusedPastTheLimitAndAnotherIsNot(): void
    {
        $this->sendFromOne(Ledger::MESSAGES_A_SENDER);
        $refused = $this->post([], self::NOW + 900);

        self::assertKept(429, 'from your internet address, or from the network it is in, are used up', $refused);
        self::assertStringContainsString('after midnight UTC, in about 5 hours, or', $refused->body);
        self::assertSent($this->post([], self::NOW + 900, '198.51.100.4'));
        self::assertSent($this->post([], self::MIDNIGHT));
    }

    public function testASenderOnIpv6IsItsNetworkAndOnIpv4ItsAddress(): void
    {
        $this->sendFromOne(Ledger::MESSAGES_A_SENDER, '2001:db8:1:2::1');
        self::assertSame(429, $this->post([], self::NOW + 900, '2001:db8:1:2:ffff::9')->status);
        self::assertSent($this->post([], self::NOW + 900, '2001:db8:1:3::1'));
        self::assertSent($this->post([], self::NOW + 960, '2001:db8:2:2::1'));

        $this->sendFromOne(Ledger::MESSAGES_A_SENDER, '192.0.2.1', 1200);
        self::assertSame(429, $this->post([], self::NOW + 2400, '::ffff:192.0.2.1')->status);
        self::assertSent($this->post([], self::NOW + 2400, '192.0.2.2'));
    }

    public function testVisitorsWithNoReadableAddressAreOneSender(): void
    {
        $this->sendFromOne(Ledger::MESSAGES_A_SENDER, '');
        self::assertSame(429, $this->post([], self::NOW + 900, 'not an address')->status);
    }

    /** One home may hold many networks, which are one block. */
    public function testOneIpv6BlockCannotUseUpTheDay(): void
    {
        $taken = 0;
        for ($i = 0; $i < 40; $i++) {
            $taken += $this->post([], self::NOW + $i * 60, sprintf('2001:db8:1:%x::1', $i % 20))->status === 303 ? 1 : 0;
        }

        self::assertSame(Ledger::MESSAGES_A_BLOCK, $taken);
        self::assertSent($this->post([], self::NOW + 3000, '2001:db8:2:1::1'));
    }

    /** A day has no total, so a busy release day takes everyone's message. */
    public function testADayTakesEveryoneAndHasNoTotal(): void
    {
        $sent = 0;
        for ($i = 0; $i < 200; $i++) {
            $sent += $this->post([], self::NOW - 3600 + $i * 100, sprintf('198.51.%d.%d', intdiv($i, 200), $i % 200))->status === 303 ? 1 : 0;
        }

        self::assertSame(200, $sent);
        self::assertCount(200, $this->messages->kept);
    }

    /** A program without the form's proof can use up no place. */
    public function testAProgramWithoutTheFormUsesUpNothing(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->post([Submission::TOKEN => bin2hex(random_bytes(20))], self::NOW + $i, '198.51.100.' . $i);
            $this->post([Submission::TRAP => 'x'], self::NOW + $i, '198.51.100.' . $i);
        }

        self::assertSame(0, $this->messages->asked);
        self::assertSent($this->post());
    }

    public function testAMinuteTakesAFewMessagesAndTheNextOneMore(): void
    {
        for ($i = 0; $i < Ledger::MESSAGES_A_MINUTE; $i++) {
            self::assertSent($this->post([], self::NOW + $i, '198.51.100.' . $i));
        }
        self::assertKept(429, 'Many messages arrived in the last minute', $this->post([], self::NOW + 59, '198.51.100.99'));
        self::assertSent($this->post([], self::NOW + 60, '198.51.100.99'));
    }

    public function testTheFileHoldsNoMessageAndNoPlainAddress(): void
    {
        self::assertSent($this->post(['message' => 'A secret wish', 'reply' => 'sam@example.com', 'app' => 'Tabularr 9.9.9']));
        $this->post(['message' => 'A refused wish', 'reply' => 'nobody']);
        $kept = (string) file_get_contents($this->state . '/ledger.json');

        self::assertSame(['ledger.json', 'ledger.lock'], array_map(basename(...), glob($this->state . '/*') ?: []));
        foreach (['wish', 'sam', 'nobody', '9.9.9', self::ADDRESS, hash('sha256', self::ADDRESS), bin2hex((string) inet_pton(self::ADDRESS))] as $word) {
            self::assertStringNotContainsString($word, $kept);
        }
    }

    public function testANewDayDeletesTheKeyAndTheSendersAndKeepsTheFormsOpen(): void
    {
        $open = $this->token();
        self::assertSent($this->post());
        $before = $this->ledger();
        $this->app(self::MIDNIGHT)->handle(new FormRequest('GET', '/nothing-here'));
        $after = $this->ledger();

        self::assertSame('2026-12-01', $before['day']);
        self::assertSame('2026-12-02', $after['day']);
        self::assertCount(1, (array) $before['senders']);
        self::assertSame([], $after['senders']);
        self::assertNotSame($before['key'], $after['key']);
        self::assertSame($before['secret'], $after['secret']);
        self::assertSent($this->post([Submission::TOKEN => $open], self::MIDNIGHT));
    }

    public function testASentFormIsRememberedPastMidnightAndThenForgotten(): void
    {
        $token = $this->token();
        self::assertSent($this->post([Submission::TOKEN => $token]));
        self::assertKept(422, 'was sent before, so it was not sent twice', $this->post([Submission::TOKEN => $token], self::MIDNIGHT));

        self::assertCount(1, (array) $this->ledger()['forms']);
        (new Ledger($this->state))->secret(self::NOW + FormToken::LONGEST_SECONDS + 1);
        self::assertSame([], $this->ledger()['forms']);
    }

    /** A request that began before midnight and ended after it changes nothing of the new day. */
    public function testARequestThatWaitedPastMidnightKeepsTheNewDay(): void
    {
        $ledger = new Ledger($this->state);
        $late   = $ledger->reserve(self::ADDRESS, $this->read($this->token(self::MIDNIGHT - 5)), self::MIDNIGHT - 5);
        self::assertInstanceOf(Reservation::class, $late);
        self::assertSent($this->post([], self::MIDNIGHT + 5));
        $before = $this->ledger();

        $ledger->giveBack($late, self::MIDNIGHT - 5);
        $after = $this->ledger();
        self::assertSame([$before['day'], $before['key'], $before['senders']], [$after['day'], $after['key'], $after['senders']]);
        self::assertCount(1, (array) $after['forms']);
        self::assertSame([], $after['pending']);
    }

    /** A clock that was far ahead for a while does not close the form. */
    public function testATimeFarAheadIsForgotten(): void
    {
        $this->sendFromOne(Ledger::MESSAGES_A_SENDER, self::ADDRESS, 400 * self::DAY);
        self::assertSent($this->post());
        self::assertSame('2026-12-01', $this->ledger()['day']);
    }

    public function testACutOffWriteChangesNothing(): void
    {
        self::assertSent($this->post());
        file_put_contents($this->state . '/ledger.json.new', '{"sec');
        $before = $this->ledger();
        self::assertSame($before['secret'], (new Ledger($this->state))->secret(self::NOW));
    }

    public function testADamagedFileStartsAgain(): void
    {
        foreach (['', '{', '[]', '{"senders":"x","sent":"y","forms":[1]}', 'null'] as $i => $text) {
            self::assertSent($this->post([], self::NOW + $i * 60));
            file_put_contents($this->state . '/ledger.json', $text);
            self::assertSent($this->post([], self::NOW + $i * 60 + 30, '198.51.100.' . $i));
        }
    }

    /** Two requests that read the same counts would pass the limit together. */
    public function testManyAtOnceAreCountedOneByOne(): void
    {
        $script = $this->state . '-many.php';
        file_put_contents($script, '<?php require ' . var_export(self::ROOT . '/vendor/autoload.php', true) . ';'
            . '$l = new \FeedbackSite\Limits\Ledger($argv[1]); $n = 0;'
            . 'for ($i = 0; $i < 20; $i++) { $t = \FeedbackSite\Form\FormToken::issue((string) $l->secret(' . self::NOW . '), ' . (self::NOW - 60) . ');'
            . ' $n += $l->reserve($argv[2] . "." . $i, $t, ' . self::NOW . ') instanceof \FeedbackSite\Limits\Reservation ? 1 : 0; } print $n;');
        (new Ledger($this->state))->secret(self::NOW);
        try {
            $running = [];
            foreach (range(1, 4) as $number) {
                $process = proc_open([PHP_BINARY, $script, $this->state, '198.51.' . $number], [1 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $running[] = [$process, $pipes[1]];
            }
            $taken = 0;
            foreach ($running as [$process, $output]) {
                $taken += (int) stream_get_contents($output);
                proc_close($process);
            }
        } finally {
            unlink($script);
        }

        self::assertSame(Ledger::MESSAGES_A_MINUTE, $taken);
        self::assertCount($taken, (array) $this->ledger()['tries']);
    }

    /** @return array<mixed> */
    private function ledger(): array
    {
        $data = json_decode((string) file_get_contents($this->state . '/ledger.json'), true);

        return is_array($data) ? $data : [];
    }

    private function sendFromOne(int $times, string $address = self::ADDRESS, int $start = 0): void
    {
        for ($i = 0; $i < $times; $i++) {
            self::assertSent($this->post([], self::NOW + $start + $i * 60, $address));
        }
    }

    private function read(string $token): FormToken
    {
        $read = FormToken::read($token, is_string($this->ledger()['secret']) ? $this->ledger()['secret'] : '', self::MIDNIGHT);
        self::assertNotNull($read);

        return $read;
    }
}
