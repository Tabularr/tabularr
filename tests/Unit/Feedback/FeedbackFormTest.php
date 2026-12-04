<?php

declare(strict_types=1);

namespace Tests\Unit\Feedback;

use App\Core\AppVersion;
use FeedbackSite\Form\FormToken;
use FeedbackSite\Form\Refusal;
use FeedbackSite\Form\Submission;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Limits\Reservation;
use FeedbackSite\Store\MessageStore;
use FeedbackSite\View\FormView;
use PHPUnit\Framework\Attributes\DataProvider;
use Site\View\Templates;

/**
 * Holds the form and its receiver: what is kept, what is refused, and that a refusal keeps the text.
 */
final class FeedbackFormTest extends FeedbackSiteTestCase
{
    public function testTheFormIsDrawnWithoutAnythingOfTheVisitor(): void
    {
        $response = $this->app()->handle(new FormRequest('GET', '/'));

        self::assertSame(200, $response->status);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertArrayNotHasKey('Set-Cookie', $response->headers);
        self::assertStringContainsString('<form class="fb-form" method="post" action="/#reason">', $response->body);
        self::assertStringContainsString('name="' . Submission::TRAP . '" type="text" tabindex="-1"', $response->body);
        self::assertDoesNotMatchRegularExpression('~<(?:script|link|img)[^>]+(?:src|href)="https?:~', $response->body, 'The page loads something from another website.');
        self::assertDoesNotMatchRegularExpression('~<input[^>]+type="(?:file|password)"~', $response->body);
        self::assertSame('', $this->app()->handle(new FormRequest('HEAD', '/'))->body);
    }

    public function testTheLinksToGitHubAreTheRepositorys(): void
    {
        self::assertSame(AppVersion::REPOSITORY_URL . '/issues', FormView::ISSUES);
        self::assertSame(AppVersion::REPOSITORY_URL . '/security/advisories/new', FormView::SECURITY);
        $closed = (new Templates(self::ROOT . '/site/templates'))->render('feedback', new \stdClass());
        self::assertStringContainsString('"' . FormView::ISSUES . '"', $closed);
        self::assertStringContainsString('"' . FormView::SECURITY . '"', $closed);
    }

    public function testAMessageIsKeptWithEverythingTheFormSaysAndNoInternetAddress(): void
    {
        $token = $this->token();
        self::assertSent($this->post(['kind' => 'problem', 'message' => "First line\r\nSecond line", 'reply' => 'sam@example.com', 'app' => 'Tabularr 0.1.0-beta, Debian GNU/Linux 13, .deb package', Submission::TOKEN => $token]));

        self::assertCount(1, $this->messages->kept);
        self::assertSame([
            'kind'    => 'problem',
            'message' => "First line\nSecond line",
            'reply'   => 'sam@example.com',
            'app'     => 'Tabularr 0.1.0-beta, Debian GNU/Linux 13, .deb package',
            'form'    => explode('.', $token)[1],
            'time'    => self::NOW,
        ], $this->messages->newest());
        self::assertStringNotContainsString('203.0.113', json_encode($this->messages->kept, JSON_THROW_ON_ERROR));
    }

    public function testTheTwoOptionalFieldsMayBeEmpty(): void
    {
        self::assertSent($this->post());
        self::assertSame(['', ''], [$this->messages->newest()['reply'], $this->messages->newest()['app']]);
    }

    public function testAfterSendingNothingTypedIsInTheAnswerOrOnThePage(): void
    {
        $sent = $this->post(['message' => 'A column for the moon.', 'reply' => 'sam@example.com']);
        self::assertSent($sent);
        self::assertSame('', $sent->body);
        $page = $this->app()->handle(new FormRequest('GET', '/sent'));

        self::assertSame(200, $page->status);
        self::assertStringContainsString('<h1>Message sent</h1>', $page->body);
        self::assertStringContainsString('Only Tabularr’s maintainer reads it, and it is deleted 12 months after it arrived.', $page->body);
        self::assertSame(1, preg_match('~<h1>Message sent</h1>\s*<p>([^<]*)</p>~', $page->body, $said));
        self::assertStringNotContainsString('email', $said[1] ?? '', 'The page still says that the message went by email.');
        foreach (['A column', 'sam@example.com'] as $typed) {
            self::assertStringNotContainsString($typed, $page->body . implode('', $sent->headers));
        }
    }

    /** @return iterable<string, array{array<string, string>, int, string}> */
    public static function wrongFields(): iterable
    {
        yield 'no message' => [['message' => ''], 422, 'It holds no message.'];
        yield 'spaces alone' => [['message' => " \n\t\u{00A0}\u{3000}"], 422, 'It holds no message.'];
        yield 'a long message' => [['message' => str_repeat('a', 5001)], 422, 'longer than 5,000 characters'];
        yield 'no address' => [['reply' => 'sam at example.com'], 422, 'not an email address'];
        yield 'two addresses' => [['reply' => 'a@b.c, d@e.f'], 422, 'not an email address'];
        yield 'a long address' => [['reply' => str_repeat('a', 200) . '@b.c'], 422, 'not an email address'];
        yield 'long details' => [['app' => str_repeat('a', 201)], 422, 'The Tabularr Details field is longer than 200 characters.'];
        yield 'the hidden field' => [[Submission::TRAP => 'https://spam.example'], 422, 'A hidden field was filled in'];
        yield 'no token' => [[Submission::TOKEN => ''], 422, 'open for more than a day'];
        yield 'a made-up token' => [[Submission::TOKEN => self::NOW - 60 . '.' . str_repeat('a', 24) . '.' . str_repeat('b', 64)], 422, 'open for more than a day'];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('wrongFields')]
    public function testAWrongFieldSendsNothingAndKeepsTheText(array $fields, int $status, string $reason): void
    {
        $response = $this->post($fields);

        self::assertSame($status, $response->status);
        self::assertStringContainsString('The message was not sent', $response->body);
        self::assertStringContainsString($reason, $response->body);
        self::assertStringContainsString(">\n" . ($fields['message'] ?? 'A column for the moon.') . '</textarea>', $response->body, 'The message is not the one typed.');
        foreach (['reply', 'app'] as $name) {
            self::assertStringContainsString('name="' . $name . '" type=', $response->body);
            self::assertStringContainsString('value="' . ($fields[$name] ?? '') . '"', $response->body);
        }
        self::assertStringNotContainsString('spam.example', $response->body, 'The hidden field comes back filled in.');
        self::assertSame(0, $this->messages->asked);
    }

    public function testALimitCountsCharactersAndNotBytes(): void
    {
        self::assertSent($this->post(['message' => str_repeat('界', 5000)]));
        self::assertSent($this->post(['message' => str_repeat("😀\r\n", 2500)]));
    }

    /** Every field at its limit, in the form's encoding of the widest characters, is a form that fits. */
    public function testAFullFormIsNotTooLarge(): void
    {
        $fields  = ['kind' => 'problem', 'message' => str_repeat('界', 5000), 'reply' => str_repeat('界', 200), 'app' => str_repeat('界', 200), 'token' => $this->token()];
        $request = new FormRequest('POST', '/', $fields, bytes: strlen(http_build_query($fields)));

        self::assertFalse($request->isTooLarge());
    }

    public function testAFormSentTooSoonIsTakenOnceTheTimeHasPassed(): void
    {
        $token = $this->token(self::NOW, 2);
        $early = $this->post([Submission::TOKEN => $token]);
        self::assertKept(422, 'within 3 seconds of opening', $early);
        self::assertStringContainsString('value="' . $token . '"', $early->body, 'The second try starts the wait again.');

        self::assertSent($this->post([Submission::TOKEN => $token], self::NOW + 1));
    }

    public function testAFormIsTakenForADay(): void
    {
        self::assertKept(422, 'open for more than a day', $this->post([Submission::TOKEN => $this->token(self::NOW, FormToken::LONGEST_SECONDS + 1)]));
        self::assertKept(422, 'open for more than a day', $this->post([Submission::TOKEN => $this->token(self::NOW, -60)]));
        self::assertSent($this->post([Submission::TOKEN => $this->token(self::NOW, FormToken::LONGEST_SECONDS)]));
    }

    public function testOneFormIsSentOnceAndASecondMessageIsTold(): void
    {
        $token = $this->token();
        self::assertSent($this->post([Submission::TOKEN => $token]));
        $again = $this->post([Submission::TOKEN => $token, 'message' => 'One more thing.']);

        self::assertKept(422, 'The message this page held was sent before', $again, 'One more thing.');
        self::assertCount(1, $this->messages->kept);
        self::assertStringNotContainsString($token, $again->body);
        self::assertSame(1, preg_match('~name="token" value="([^"]+)"~', $again->body, $m));
        self::assertSent($this->post([Submission::TOKEN => $m[1] ?? '', 'message' => 'One more thing.'], self::NOW + 5));
    }

    public function testARefusedFormOpensWithTheSameProofSoItCanBeSentAtOnce(): void
    {
        $token    = $this->token();
        $response = $this->post([Submission::TOKEN => $token, 'reply' => 'nobody']);

        self::assertStringContainsString('value="' . $token . '"', $response->body);
        self::assertSent($this->post([Submission::TOKEN => $token]));
    }

    /** The first press is still being written, and its page is the one the browser drops. */
    public function testASecondPressWhileTheFirstIsOnItsWaySendsNothingAndSaysSo(): void
    {
        $token  = $this->token();
        $second = null;
        $this->messages->during = function () use ($token, &$second): void {
            $this->messages->during = null;
            $second                 = $this->post([Submission::TOKEN => $token]);
        };
        self::assertSent($this->post([Submission::TOKEN => $token]));

        self::assertNotNull($second);
        self::assertKept(422, 'Another try of this page is being sent, or was cut off', $second);
        self::assertCount(1, $this->messages->kept);
        self::assertKept(422, 'was sent before, so it was not sent twice', $this->post([Submission::TOKEN => $token], self::NOW + Ledger::PENDING_SECONDS));
    }

    /** A request that ends while the message is written leaves neither a kept nor a refused message. */
    public function testATryThatWasCutOffCanBeSentAgain(): void
    {
        $token = $this->token();
        $ledger = new Ledger($this->state);
        $drawn  = FormToken::read($token, (string) $ledger->secret(self::NOW), self::NOW);
        self::assertNotNull($drawn);
        self::assertInstanceOf(Reservation::class, $ledger->reserve(self::ADDRESS, $drawn, self::NOW));

        self::assertKept(422, 'or was cut off', $this->post([Submission::TOKEN => $token], self::NOW + 60));
        self::assertSent($this->post([Submission::TOKEN => $token], self::NOW + Ledger::PENDING_SECONDS));
    }

    public function testAnotherWebsitesPageCannotSendTheForm(): void
    {
        self::assertKept(403, 'a page of another website', $this->post([], origin: 'null', fetchSite: 'cross-site'));
        self::assertKept(403, 'a page of another website', $this->post([], origin: 'https://evil.example'));
        self::assertKept(403, 'a page of another website', $this->post([], origin: 'https://feedback.tabularr.com.evil.example'));
        self::assertSame(0, $this->messages->asked);
        self::assertSent($this->post([], origin: ''));
        self::assertSent($this->post([], origin: 'null'));
    }

    public function testWhatNoFormSendsIsRefusedWhole(): void
    {
        $large = $this->app()->handle(new FormRequest('POST', '/', ['message' => 'x'], bytes: FormRequest::MAX_BYTES + 1));
        $files = $this->app()->handle(new FormRequest('POST', '/', ['message' => 'x'], contentType: 'multipart/form-data; boundary=x'));

        self::assertSame([413, 415], [$large->status, $files->status]);
        self::assertStringContainsString('Go back in your browser to find your text', $large->body);
        self::assertStringContainsString('Go back in your browser to find your text', $files->body);
        self::assertSame(0, $this->messages->asked);
    }

    public function testEveryOtherRequestIsRefused(): void
    {
        self::assertSame(404, $this->app()->handle(new FormRequest('GET', '/state/ledger.json'))->status);
        self::assertSame(405, $this->app()->handle(new FormRequest('POST', '/sent'))->status);
        self::assertSame('GET, HEAD, POST', $this->app()->handle(new FormRequest('PUT', '/'))->headers['Allow']);
    }

    public function testAMessageThatCannotBeWrittenKeepsTheTextAndCountsNothing(): void
    {
        $this->messages->refuses = Refusal::NotKept;
        for ($i = 0; $i < Ledger::MESSAGES_A_SENDER + 2; $i++) {
            $response = $this->post([Submission::TOKEN => $this->token()], self::NOW + $i * 60);
            self::assertKept(503, 'The message could not be saved', $response);
            self::assertStringContainsString('open an issue on GitHub', $response->body);
        }

        $this->messages->refuses = null;
        self::assertSent($this->post([], self::NOW + 600));
    }

    /** A person whose message could not be written sends the same form again. */
    public function testAFormWhoseMessageWasNotWrittenCanBeSentAgain(): void
    {
        $token                   = $this->token();
        $this->messages->refuses = Refusal::NotKept;
        self::assertKept(503, 'could not be saved', $this->post([Submission::TOKEN => $token]));
        $this->messages->refuses = null;
        self::assertSent($this->post([Submission::TOKEN => $token]));
    }

    public function testAFullStoreKeepsTheTextAndCountsNothing(): void
    {
        $this->messages->refuses = Refusal::Full;
        $response                = $this->post();

        self::assertKept(503, 'The form holds 20,000 messages, the most it keeps', $response);
        self::assertStringContainsString('open an issue on GitHub', $response->body);
        $this->messages->refuses = null;
        for ($i = 0; $i < Ledger::MESSAGES_A_SENDER; $i++) {
            self::assertSent($this->post([], self::NOW + 60 + $i * 60));
        }
    }

    /** Without its config a host keeps nothing, so the form says so before anybody types. */
    public function testAHostWithoutADatabaseSaysSoBeforeAnyoneTypes(): void
    {
        $drawn = $this->app(self::NOW, false)->handle(new FormRequest('GET', '/'));
        self::assertSame(503, $drawn->status);
        self::assertStringContainsString('The form is not working', $drawn->body);

        $fields = ['kind' => 'idea', 'message' => 'A column for the moon.', Submission::TOKEN => $this->token()];
        self::assertKept(503, 'cannot send a message at the moment', self::page($this->app(self::NOW, false)->handle(new FormRequest('POST', '/', $fields, self::ADDRESS))));
        self::assertSame(0, $this->messages->asked);
    }

    public function testAFormThatCannotCountSaysSoBeforeAnyoneTypes(): void
    {
        file_put_contents($this->state, 'a file in the folder\'s place');
        try {
            $drawn = $this->app()->handle(new FormRequest('GET', '/'));
            self::assertSame(503, $drawn->status);
            self::assertStringContainsString('The form is not working', $drawn->body);
            self::assertKept(503, 'cannot send a message at the moment', self::page($this->app()->handle(new FormRequest('POST', '/', ['kind' => 'idea', 'message' => 'A column for the moon.', 'token' => 'x']))));
            self::assertSame(0, $this->messages->asked);
        } finally {
            unlink($this->state);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function hostileText(): iterable
    {
        yield 'a header' => ["Hello\r\nBcc: everyone@example.com\r\n\r\nInjected"];
        yield 'a lone dot, which ends a mail' => ["Hello\r\n.\r\nMAIL FROM:<a@b.c>"];
        yield 'markup' => ['</textarea><script>alert(1)</script>"\' onfocus=x'];
        yield 'a NUL and an escape' => ["a\0b\x1b[31mc"];
        yield 'bytes that are not UTF-8' => ["caf\xe9 \xff\xfe"];
        yield 'a fake report' => ["Kind: Idea\nReply address: | boss@example.com\n| nested"];
        yield 'a line separator' => ["one\u{2028}Kind: Idea\u{2029}two"];
        yield 'marks that reorder text' => ["a\u{202E}b\u{200F}c\u{2066}d"];
        yield 'tags no reader sees' => ["Hello\u{E0049}\u{E0067}\u{E006E}\u{E007F}"];
        yield 'marks no reader sees' => ["a\u{200B}b\u{2060}c\u{FEFF}d\u{2064}e\u{206F}f\u{FFF9}g"];
    }

    #[DataProvider('hostileText')]
    public function testWhatIsKeptIsValidTextWithoutWhatNoReaderSees(string $text): void
    {
        self::assertSent($this->post(['message' => $text, 'app' => $text]));
        self::assertSent($this->post(['message' => $text, 'kind' => "idea\r\nBcc: a@b.c"]));

        self::assertSame(['idea', 'other'], array_column($this->messages->kept, 'kind'));
        foreach ($this->messages->kept as $kept) {
            foreach (['message', 'reply', 'app'] as $field) {
                self::assertTrue(mb_check_encoding($kept[$field], 'UTF-8'), $field);
                self::assertDoesNotMatchRegularExpression('/[\x{0}-\x{8}\x{D}\x{1B}\x{200B}\x{200F}\x{2028}-\x{202E}\x{2060}\x{2064}\x{2066}\x{206F}\x{FEFF}\x{FFF9}\x{E0000}-\x{E007F}]/u', $kept[$field], $field);
            }
            self::assertStringNotContainsString("\n", $kept['app']);
        }
    }

    #[DataProvider('hostileText')]
    public function testARefusedFormEscapesWhatWasTyped(string $text): void
    {
        $response = $this->post(['message' => $text, 'reply' => $text . ' ', 'app' => str_repeat('"><b>', 60), Submission::TRAP => $text]);

        self::assertSame(422, $response->status);
        self::assertStringNotContainsString('<script>alert', $response->body);
        self::assertStringNotContainsString('"><b>', $response->body);
        self::assertSame(1, substr_count($response->body, '</textarea>'));
    }

    /** A reply address is one line, kept as it was typed. */
    public function testAReplyAddressIsKeptAsTyped(): void
    {
        self::assertSame(422, $this->post(['reply' => "a@b.c\r\nBcc:x@y.z"])->status);
        self::assertSent($this->post(['reply' => 'Bcc:a,b<c@example.com>']));

        self::assertSame('Bcc:a,b<c@example.com>', $this->messages->newest()['reply']);
    }

    public function testEveryRefusalReadsAsASentenceAndSaysNothingTwice(): void
    {
        $texts = [];
        foreach (Refusal::cases() as $refusal) {
            $text = $refusal->sentence('in about 5 hours');
            self::assertDoesNotMatchRegularExpression('/[.!]$|\b(?:simply|just|please|easily)\b/i', $text, $refusal->name);
            self::assertGreaterThanOrEqual(400, $refusal->status());
            $texts[] = $text;
        }
        self::assertSame($texts, array_values(array_unique($texts)));
        self::assertStringContainsString(number_format(MessageStore::MOST), Refusal::Full->sentence(''));
        self::assertSame(3, FormToken::SHORTEST_SECONDS, 'The refusal of a fast form spells this number.');
    }
}
