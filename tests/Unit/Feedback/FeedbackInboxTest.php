<?php

declare(strict_types=1);

namespace Tests\Unit\Feedback;

use FeedbackSite\FeedbackApp;
use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Inbox\Cookies;
use FeedbackSite\Inbox\Csv;
use FeedbackSite\Inbox\Download;
use FeedbackSite\Inbox\GitHub;
use FeedbackSite\Inbox\InboxPages;
use FeedbackSite\Inbox\SessionFile;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Shell;
use FeedbackSite\View\SessionBar;
use PHPUnit\Framework\Attributes\DataProvider;
use Site\Http\Response;
use Site\View\SiteUrls;
use Tests\Support\Feedback\GitHubStubTransport;
use Tests\Support\Presets\GitHubStub;

/**
 * Holds the Inbox: the operator alone signs in, everyone else finds nothing, the list and a message are
 * drawn as text, and the download opens in a spreadsheet as text.
 */
final class FeedbackInboxTest extends FeedbackSiteTestCase
{
    private const int OPERATOR = 1001;

    private const string HOST = 'feedback.tabularr.com';

    /** What the form takes out of a message, written out here so the test does not read the class it holds. */
    private const string UNSEEN = '/[\x{0}-\x{8}\x{B}-\x{1F}\x{7F}-\x{9F}\x{61C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]/u';

    private GitHubStub $github;

    private GitHubStubTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->github    = new GitHubStub('https://' . self::HOST . '/inbox');
        $this->transport = new GitHubStubTransport($this->github, self::NOW);
    }

    public function testAVisitorFindsNoLinkNoCookieAndNothingButTheSignIn(): void
    {
        $form = $this->inbox()->handle(new FormRequest('GET', '/'));
        self::assertStringNotContainsString('/inbox', $form->body);
        self::assertStringNotContainsString('Sign In', $form->body);

        $door = $this->ask('GET', '/inbox');
        self::assertSame(200, $door->status);
        self::assertSame([], $door->cookies);
        self::assertStringContainsString('<form class="head-actions" method="post" action="/inbox">', $door->body);
        self::assertStringContainsString('noindex', $door->headers['X-Robots-Tag'] ?? '');
        self::assertStringContainsString('form-action \'self\' https://github.com', $door->headers['Content-Security-Policy']);

        $missing = $this->inbox()->handle(new FormRequest('GET', '/nothing-here'))->body;
        foreach (['/inbox/1', '/inbox/download', '/inbox/download?days=3', '/inbox/', '/inbox/x', '/inbox/sign-out', '/inboxes', '/inbox/1/2'] as $path) {
            $answer = $this->ask('GET', $path);
            if ($path === '/inboxes') {
                self::assertSame(404, $answer->status);
                continue;
            }
            self::assertSame(404, $answer->status, $path);
            self::assertSame($missing, $answer->body, "{$path} differs from a page that is not there.");
            self::assertSame([], $answer->cookies);
        }
        self::assertSame(404, $this->ask('POST', '/inbox/sign-out', fields: [SessionBar::FORM => 'x'])->status);
        self::assertSame(404, $this->ask('DELETE', '/inbox')->status);
    }

    public function testWithoutTheGitHubAppEveryAddressOfTheInboxIsNotFound(): void
    {
        $app = $this->app();
        foreach (['GET' => '/inbox', 'POST' => '/inbox', 'HEAD' => '/inbox/1'] as $method => $path) {
            $answer = $app->handle(new FormRequest($method, $path, [], self::ADDRESS, origin: 'https://' . self::HOST, host: self::HOST));
            self::assertSame(404, $answer->status, "{$method} {$path}");
            self::assertSame([], $answer->cookies);
        }
    }

    public function testTheOperatorSignsInWithPkceAndTheTokenIsRevokedAtOnce(): void
    {
        $start = $this->ask('POST', '/inbox');
        self::assertSame(303, $start->status);
        $browser = self::cookie($start, Cookies::SIGN_IN);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $browser);
        self::assertStringContainsString('; Path=/; Max-Age=600; Secure; HttpOnly; SameSite=Lax', $start->cookies[0]);
        parse_str((string) parse_url($start->headers['Location'], PHP_URL_QUERY), $query);
        self::assertStringStartsWith('https://github.com/login/oauth/authorize?', $start->headers['Location']);
        self::assertSame(['client_id' => GitHubStub::CLIENT_ID, 'redirect_uri' => 'https://' . self::HOST . '/inbox', 'code_challenge_method' => 'S256'], array_intersect_key($query, ['client_id' => 1, 'redirect_uri' => 1, 'code_challenge_method' => 1]));
        self::assertIsString($query['code_challenge'] ?? null);
        self::assertSame(43, strlen($query['code_challenge']));

        $back = $this->github->authorize($query, 'operator-example', self::NOW);
        parse_str((string) parse_url($back, PHP_URL_QUERY), $answer);
        $end = $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser]);

        self::assertSame(303, $end->status, strip_tags($end->body));
        self::assertSame('/inbox', $end->headers['Location']);
        $token = self::cookie($end, Cookies::SESSION);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertContains(Cookies::SIGN_IN . '=; Path=/; Max-Age=0; Secure; HttpOnly; SameSite=Lax', $end->cookies);
        self::assertContains(Cookies::SESSION . '=' . $token . '; Path=/; Max-Age=43200; Secure; HttpOnly; SameSite=Lax', $end->cookies);
        self::assertSame([], $this->github->tokens, 'The token still counts at GitHub.');
        self::assertSame([], $this->github->refreshTokens, 'The refresh token GitHub gave with it still counts.');
        self::assertCount(1, $this->github->given);
        self::assertSame(['POST /login/oauth/access_token', 'GET /user', 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/grant'], $this->github->calls);

        $kept = (string) file_get_contents($this->state . '/inbox.json');
        self::assertIsString($answer['state'] ?? null);
        self::assertIsString($answer['code'] ?? null);
        foreach ([$token, $browser, $answer['state'], $answer['code'], $this->github->given[0]] as $secret) {
            self::assertStringNotContainsString($secret, $kept);
        }
        self::assertStringContainsString(hash('sha256', $token), $kept);

        $list = $this->ask('GET', '/inbox', cookies: [Cookies::SESSION => $token]);
        self::assertSame(200, $list->status);
        self::assertStringContainsString('<h1>Inbox</h1>', $list->body);
        self::assertStringContainsString('Signed in until 2026-12-02 07:00 UTC', $list->body);
    }

    /**
     * An App whose tokens do not expire gives no refresh token, so the sign-in revokes the one
     * token and leaves the grant, and GitHub does not ask the operator to allow the App again.
     */
    public function testAnAppWhoseTokensDoNotExpireKeepsItsGrantAndLosesTheToken(): void
    {
        $this->github->expiresTokens = false;

        $this->signIn();

        self::assertSame([], $this->github->tokens);
        self::assertSame([], $this->github->refreshTokens);
        self::assertSame(['POST /login/oauth/access_token', 'GET /user', 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/token'], $this->github->calls);
    }

    /** A grant GitHub does not delete still loses its access token. */
    public function testAGrantThatCannotBeDeletedStillLosesItsAccessToken(): void
    {
        $this->github->refusesToDeleteGrant = true;

        $this->signIn();

        self::assertSame([], $this->github->tokens);
        $grant = 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/grant';
        self::assertSame(['POST /login/oauth/access_token', 'GET /user', $grant, $grant, 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/token'], $this->github->calls, 'The grant is asked twice, as a revoke is, and then the token is revoked.');
    }

    public function testAStateCountsOnceAndOnlyInTheBrowserThatStartedIt(): void
    {
        [$browser, $answer] = $this->allowed('operator-example');

        $elsewhere = $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => str_repeat('ab', 32)]);
        self::assertSame(400, $elsewhere->status);
        self::assertStringContainsString('started in another browser', $elsewhere->body);
        self::assertSame([], $this->github->calls, 'GitHub was asked about a state of another browser.');

        // Another browser's try leaves the state to the browser that started it, which uses it up.
        self::assertSame(303, $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser])->status);
        $again = $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser]);
        self::assertSame(400, $again->status);
        self::assertNotContains(Cookies::SESSION, array_map(static fn(string $line): string => explode('=', $line)[0], $again->cookies));
        self::assertSame(400, $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => str_repeat('ab', 32)])->status);

        [$browser, $answer] = $this->allowed('operator-example');
        self::assertSame(400, $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser], now: self::NOW + SessionFile::SIGN_IN_SECONDS)->status, 'A state counted after ten minutes.');
    }

    /** Sign-ins that others start, as many as they like and without a browser, leave the operator's own standing. */
    public function testSignInsStartedByOthersLeaveTheOperatorsOwnStanding(): void
    {
        [$browser, $answer] = $this->allowed('operator-example');
        for ($i = 1; $i <= 60; $i++) {
            self::assertSame(303, $this->ask('POST', '/inbox', now: self::NOW + $i, origin: '', fetchSite: '')->status);
        }

        self::assertSame(303, $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser], now: self::NOW + 61)->status);
    }

    /** A state made by anyone but this website for a browser, or with its time changed, counts nowhere. */
    public function testAStateThatThisWebsiteDidNotMakeCountsNowhere(): void
    {
        [$browser, $answer] = $this->allowed('operator-example');
        $state = $answer['state'] ?? null;
        self::assertIsString($state);
        $later = sprintf('%08x', hexdec(substr($state, 0, 8)) + 3_600) . substr($state, 8);
        foreach ([$later, substr($state, 0, 63) . ($state[63] === '0' ? '1' : '0'), str_repeat('f', 64), bin2hex(random_bytes(32))] as $made) {
            self::assertSame(400, $this->ask('GET', '/inbox', query: ['state' => $made] + $answer, cookies: [Cookies::SIGN_IN => $browser])->status, $made);
        }
        self::assertSame([], $this->github->calls, 'GitHub was asked about a state this website did not make.');
        self::assertSame(303, $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser])->status);
    }

    public function testAnotherGitHubAccountKeepsNoSessionAndItsTokenIsRevoked(): void
    {
        [$browser, $answer] = $this->allowed('stranger');
        $end = $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser]);

        self::assertSame(403, $end->status);
        self::assertStringContainsString('That GitHub account does not open the Inbox.', $end->body);
        self::assertSame([Cookies::clear(Cookies::SIGN_IN)], $end->cookies);
        self::assertSame([], $this->github->tokens);
        self::assertSame([], $this->github->refreshTokens);
        self::assertStringNotContainsString('"sessions":{"', (string) file_get_contents($this->state . '/inbox.json'));

        [$browser, $answer] = $this->allowed('a-bot');
        self::assertSame(403, $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser])->status);
    }

    /** @return iterable<string, array{\Closure(GitHubStub, GitHubStubTransport): void, array<string, string>, int, string}> */
    public static function troubles(): iterable
    {
        yield 'GitHub is down' => [static function (GitHubStub $github): void {
            $github->isDown = true;
        }, [], 502, 'GitHub did not answer.'];
        yield 'GitHub is silent' => [static function (GitHubStub $github, GitHubStubTransport $transport): void {
            $transport->isSilent = true;
        }, [], 502, 'GitHub did not answer.'];
        yield 'the operator said no' => [static function (): void {}, ['error' => 'access_denied', 'code' => ''], 403, 'you did not allow it'];
        yield 'GitHub refused the App' => [static function (): void {}, ['error' => 'redirect_uri_mismatch', 'code' => ''], 502, 'GitHub refused the sign-in.'];
        yield 'a code that is no code' => [static function (): void {}, ['code' => '<script>'], 400, 'Start again.'];
    }

    /**
     * @param \Closure(GitHubStub, GitHubStubTransport): void $trouble
     * @param array<string, string> $differs
     */
    #[DataProvider('troubles')]
    public function testASignInThatEndsBadlySaysWhyAndKeepsNothing(\Closure $trouble, array $differs, int $status, string $said): void
    {
        [$browser, $answer] = $this->allowed('operator-example');
        $trouble($this->github, $this->transport);
        $end = $this->ask('GET', '/inbox', query: $differs + $answer, cookies: [Cookies::SIGN_IN => $browser]);

        self::assertSame($status, $end->status);
        self::assertStringContainsString($said, $end->body);
        self::assertStringContainsString('Sign In with GitHub', $end->body);
        self::assertSame([Cookies::clear(Cookies::SIGN_IN)], $end->cookies);
    }

    public function testASignInFromAnotherWebsiteStartsNothing(): void
    {
        foreach ([['https://evil.example', 'cross-site'], ['', 'cross-site']] as [$origin, $site]) {
            $start = $this->ask('POST', '/inbox', origin: $origin, fetchSite: $site);
            self::assertSame(403, $start->status);
            self::assertSame([], $start->cookies);
        }
        self::assertFileDoesNotExist($this->state . '/inbox.json');
    }

    public function testASessionLastsTwelveHoursAndEndsWhenTheConfigNamesAnotherOperator(): void
    {
        $token = $this->signIn();
        $at    = static fn(int $seconds): int => self::NOW + $seconds;

        self::assertStringContainsString('<h1>Inbox</h1>', $this->ask('GET', '/inbox', cookies: [Cookies::SESSION => $token], now: $at(SessionFile::SESSION_SECONDS - 1))->body);
        self::assertStringContainsString('Sign In with GitHub', $this->ask('GET', '/inbox', cookies: [Cookies::SESSION => $token], now: $at(SessionFile::SESSION_SECONDS))->body);
        self::assertSame(404, $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token], now: $at(SessionFile::SESSION_SECONDS))->status);

        self::assertSame(404, $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token], operator: 2002)->status);
        self::assertSame(200, $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token])->status);
        self::assertSame(404, $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => strtoupper($token)])->status);
    }

    public function testSignOutTakesTheSessionsOwnFormAndEndsIt(): void
    {
        $token = $this->signIn();
        $page  = $this->ask('GET', '/inbox', cookies: [Cookies::SESSION => $token])->body;
        self::assertSame(1, preg_match('~name="form" value="([0-9a-f]{64})"~', $page, $found));
        $form = [1 => $found[1] ?? ''];

        self::assertSame(404, $this->ask('POST', '/inbox/sign-out', fields: [SessionBar::FORM => str_repeat('0', 64)], cookies: [Cookies::SESSION => $token])->status);
        self::assertSame(404, $this->ask('POST', '/inbox/sign-out', fields: [SessionBar::FORM => $form[1]], cookies: [Cookies::SESSION => $token], origin: 'https://evil.example')->status);
        self::assertSame(200, $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token])->status);

        $out = $this->ask('POST', '/inbox/sign-out', fields: [SessionBar::FORM => $form[1]], cookies: [Cookies::SESSION => $token]);
        self::assertSame(303, $out->status);
        self::assertSame([Cookies::clear(Cookies::SESSION)], $out->cookies);
        self::assertSame(404, $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token])->status);
    }

    public function testTheListIsNewestFirstInPagesAndARowOpensTheWholeMessage(): void
    {
        for ($i = 1; $i <= 120; $i++) {
            $this->messages->add("Message {$i}\nits second line", self::NOW - (120 - $i) * 60, $i % 2 === 0 ? 'problem' : 'idea', $i === 120 ? 'sam@example.com' : '');
        }
        $token = $this->signIn();
        $page  = fn(string $page): Response|Download => $this->ask('GET', '/inbox', query: $page === '' ? [] : ['page' => $page], cookies: [Cookies::SESSION => $token]);

        $first = $page('')->body;
        self::assertStringContainsString('120 messages, newest first.', $first);
        self::assertSame(InboxPages::PAGE_SIZE, substr_count($first, '<tr>') - 1);
        self::assertSame(1, preg_match_all('~<a href="/inbox/(\d+)"><bdi>([^<]*)</bdi></a>~', $first, $rows) > 0 ? 1 : 0);
        self::assertSame(range(120, 71), array_map(intval(...), $rows[1]));
        self::assertSame('Message 120 its second line', $rows[2][0]);
        self::assertStringContainsString('<td class="fb-inbox-when">2026-12-01 19:00 UTC</td>', $first);
        self::assertStringContainsString('<bdi>sam@example.com</bdi>', $first);
        self::assertStringContainsString('<a class="btn small" href="/inbox?page=2">Older</a>', $first);
        self::assertStringNotContainsString('Newer', $first);

        $last = $page('3')->body;
        self::assertSame(20, substr_count($last, '<tr>') - 1);
        self::assertStringContainsString('Page 3 of 3', $last);
        self::assertStringContainsString('href="/inbox?page=2">Newer</a>', $last);
        self::assertSame($last, $page('999')->body, 'A page past the end is not the last one.');
        foreach (['0', 'abc', '-1', '1e3', ' 2'] as $wrong) {
            self::assertSame(404, $page($wrong)->status, $wrong);
        }

        $whole = $this->ask('GET', '/inbox/7', cookies: [Cookies::SESSION => $token]);
        self::assertSame(200, $whole->status);
        self::assertStringContainsString(">Message 7\nits second line</div>", $whole->body);
        self::assertStringContainsString('<h1>Idea</h1>', $whole->body);
        self::assertSame(404, $this->ask('GET', '/inbox/121', cookies: [Cookies::SESSION => $token])->status);
        self::assertSame(404, $this->ask('GET', '/inbox/007', cookies: [Cookies::SESSION => $token])->status);
        self::assertSame(404, $this->ask('GET', '/inbox/99999999999999999999999', cookies: [Cookies::SESSION => $token])->status);
    }

    public function testAnInboxWithNoMessagesSaysSo(): void
    {
        $body = $this->ask('GET', '/inbox', cookies: [Cookies::SESSION => $this->signIn()])->body;

        self::assertStringContainsString('No messages yet.', $body);
        self::assertStringNotContainsString('<table', $body);
        self::assertStringNotContainsString('Page 1', $body);
        self::assertStringContainsString('action="/inbox/download"', $body);
    }

    /** @return iterable<string, array{string}> */
    public static function oddTexts(): iterable
    {
        yield 'markup' => ['<script>alert(1)</script><img src=x onerror=alert(2)>"\'&amp;'];
        yield 'a line that never breaks' => [str_repeat('W', 5000)];
        yield 'text that reorders' => ["\u{202E}gnp.exe\u{2066}x\u{2069} and \u{200F}"];
        yield 'marks no reader sees' => ["sam\u{200B}x\u{2060}y\u{FEFF}z\u{2064}w\u{206F}v\u{FFF9}u"];
        yield 'controls and tags' => ["bell\u{7} null\u{0} tag\u{E0041} C1\u{85} end"];
        yield 'emoji and joiners' => ["👩🏽‍💻 😀\u{FE0F} e\u{0301} 界\u{200D}"];
        yield 'a quote at the end' => ["ends with \\ and \""];
        yield 'many lines' => [str_repeat("line\n", 400)];
    }

    #[DataProvider('oddTexts')]
    public function testEveryOddCharacterIsDrawnAsText(string $text): void
    {
        $id    = $this->messages->add($text, self::NOW, 'other', mb_substr($text, 0, 60) . '@example.com', mb_substr($text, 0, 200));
        $token = $this->signIn();
        $shown = (string) preg_replace_callback(self::UNSEEN, static fn(array $m): string => sprintf('⟨U+%04X⟩', mb_ord($m[0])), $text);

        foreach (['/inbox', '/inbox/' . $id] as $path) {
            $body = $this->ask('GET', $path, cookies: [Cookies::SESSION => $token])->body;
            self::assertStringNotContainsString('<script>alert', $body);
            self::assertStringNotContainsString('<img src=x', $body);
            self::assertTrue(mb_check_encoding($body, 'UTF-8'));
            self::assertDoesNotMatchRegularExpression(self::UNSEEN, $body, 'A mark no reader sees, or one that reorders the text around it, reached the page.');
        }
        $whole = $this->ask('GET', '/inbox/' . $id, cookies: [Cookies::SESSION => $token])->body;
        self::assertStringContainsString('>' . htmlspecialchars($shown, ENT_QUOTES | ENT_HTML5) . '</div>', $whole);
        self::assertStringContainsString('<bdi>' . htmlspecialchars(mb_substr($shown, 0, 200), ENT_QUOTES | ENT_HTML5) . '</bdi>', $whole);

        // The file holds the text as it was kept.
        $file = $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token]);
        self::assertInstanceOf(Download::class, $file);
        self::assertSame($text, ltrim(self::rows($file->text())[1][4], "'"));
    }

    public function testTheDownloadHoldsEveryMessageOrTheLastDaysAndOpensInExcelWithItsAccents(): void
    {
        $this->messages->add('Ancien, « déjà vu »', self::NOW - 40 * 86_400, 'problem', 'zoë@example.com', 'Tabularr 0.1.0, Debian GNU/Linux 13');
        $this->messages->add("Deux lignes\net une \"citation\"", self::NOW - 86_400 + 1, 'idea');
        $this->messages->add('=HYPERLINK("http://example.com","x")', self::NOW, 'other', '', '-1+2');
        $token = $this->signIn();

        $all = $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token]);
        self::assertInstanceOf(Download::class, $all);
        self::assertSame('text/csv; charset=utf-8', $all->headers['Content-Type']);
        self::assertSame('attachment; filename="feedback-all-2026-12-01.csv"', $all->headers['Content-Disposition']);
        self::assertSame('no-store', $all->headers['Cache-Control']);
        $text = $all->text();
        self::assertStringStartsWith("\u{FEFF}\"Received (UTC)\",", $text);
        self::assertTrue(mb_check_encoding($text, 'UTF-8'));
        self::assertStringEndsWith("\r\n", $text);
        self::assertSame([
            Csv::HEADINGS,
            ['2026-12-01 19:00:00', 'Other', '', "'-1+2", '\'=HYPERLINK("http://example.com","x")'],
            ['2026-11-30 19:00:01', 'Idea', '', '', "Deux lignes\net une \"citation\""],
            ['2026-10-22 19:00:00', 'Problem', 'zoë@example.com', 'Tabularr 0.1.0, Debian GNU/Linux 13', 'Ancien, « déjà vu »'],
        ], self::rows($text));

        $day = $this->ask('GET', '/inbox/download', query: ['days' => '1'], cookies: [Cookies::SESSION => $token]);
        self::assertInstanceOf(Download::class, $day);
        self::assertSame('attachment; filename="feedback-last-1-days-2026-12-01.csv"', $day->headers['Content-Disposition']);
        self::assertSame(['Received (UTC)', '2026-12-01 19:00:00', '2026-11-30 19:00:01'], array_column(self::rows($day->text()), 0));
        self::assertCount(4, self::rows(self::file($this->ask('GET', '/inbox/download', query: ['days' => (string) InboxPages::MOST_DAYS], cookies: [Cookies::SESSION => $token]))));

        foreach (['0', '367', 'abc', '-3', '1.5', '01'] as $wrong) {
            $refused = $this->ask('GET', '/inbox/download', query: ['days' => $wrong], cookies: [Cookies::SESSION => $token]);
            self::assertSame(400, $refused->status, $wrong);
            self::assertStringContainsString('Name a number of days from 1 to 366', $refused->body);
            self::assertStringContainsString('<a class="btn" href="/inbox">Back to the Inbox</a>', $refused->body);
        }
        self::assertSame('', self::file($this->ask('HEAD', '/inbox/download', cookies: [Cookies::SESSION => $token])));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function cells(): iterable
    {
        foreach (['=1+1', '+1', '-1', '@SUM(A1)', ' =1', "\u{00A0}+1", "\u{3000}-1", '＝1', '＋1', '－1', '＠x', "\t1", "\r1", '"=1', "\" \u{00A0}+1"] as $formula) {
            yield 'formula ' . json_encode($formula) => [$formula, true];
        }
        foreach (['', 'a=1', '1-2', 'sam@example.com', "'quoted", 'Ö=', '#1', '%1'] as $text) {
            yield 'text ' . json_encode($text) => [$text, false];
        }
    }

    #[DataProvider('cells')]
    public function testACellThatStartsAFormulaOpensAsText(string $text, bool $isFormula): void
    {
        $cell = Csv::cell($text);

        self::assertSame([$isFormula ? "'" . $text : $text], str_getcsv($cell, ',', '"', ''));
        self::assertStringStartsWith('"', $cell);
    }

    /** @return iterable<string, array{string, string}> */
    public static function splitCells(): iterable
    {
        yield 'after a semicolon' => ['a;=1+1;', "a;'=1+1;"];
        yield 'after a semicolon and spaces' => ["a; \u{00A0}+1;", "a;' \u{00A0}+1;"];
        yield 'after a semicolon and a quotation mark' => ['a;"=1+1&";', "a;'\"=1+1&\";"];
        yield 'full-width after a semicolon' => ['a;＝1;', "a;'＝1;"];
        yield 'after a line break' => ["a\n-1;", "a\n'-1;"];
        yield 'after a carriage return' => ["a\r@x;", "a\r'@x;"];
        yield 'after a carriage return and a line break' => ["a\r\n=1;", "a\r\n'=1;"];
        yield 'at the start and after a line break' => ["\n=1", "'\n'=1"];
        yield 'at the start and after a semicolon' => ['=1;=2', "'=1;'=2"];
        yield 'a semicolon in plain text' => ['first; second', 'first; second'];
        yield 'a mark inside a part' => ['a;b=1', 'a;b=1'];
    }

    /**
     * Excel splits a line at each semicolon, and at each line break even inside quotation marks, when the
     * computer's list separator is a semicolon, as it is in much of Europe. Each part that starts a formula
     * then gets the apostrophe a whole cell gets.
     */
    #[DataProvider('splitCells')]
    public function testAPartOfACellThatASemicolonSpreadsheetSplitsOffOpensAsText(string $text, string $kept): void
    {
        self::assertSame([$kept], str_getcsv(Csv::cell($text), ',', '"', ''));
    }

    /** Hostile texts made at random: no part a spreadsheet can split off starts a formula, and only apostrophes are added. */
    public function testNoPartOfARandomCellStartsAFormula(): void
    {
        $marks = ['a', ';', "\n", "\r", '=', '+', '-', '@', ' ', "\t", "\u{00A0}", "\u{3000}", '＝', '＠', '"', "'", ','];
        mt_srand(20261127);
        for ($i = 0; $i < 5000; $i++) {
            $text = '';
            for ($length = mt_rand(1, 12); $length > 0; $length--) {
                $text .= $marks[mt_rand(0, count($marks) - 1)];
            }
            $cell = str_getcsv(Csv::cell($text), ',', '"', '')[0] ?? '';
            self::assertSame(str_replace("'", '', $text), str_replace("'", '', $cell), json_encode($text) . ' lost more than an apostrophe.');
            foreach ((array) preg_split('/;|\r\n|\r|\n/', $cell) as $part) {
                self::assertDoesNotMatchRegularExpression('/^[\s\x{00A0}\x{3000}"]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', (string) $part, json_encode($text) . ' left a part that starts a formula.');
            }
        }
    }

    /**
     * A host whose PHP keeps all output in a buffer without a limit still gets the file a part at a time,
     * so a download far larger than PHP's memory reaches the browser whole. The script loads only the
     * feedback site's and the website's own classes, because Composer's class map of the whole
     * repository takes most of the 16 MB the test allows, and the test measures the download alone.
     */
    public function testADownloadLargerThanMemoryPassesAnOutputBufferWithoutALimit(): void
    {
        $folders = var_export(['FeedbackSite\\' => self::ROOT . '/feedback/src/', 'Site\\' => self::ROOT . '/site/src/'], true);
        $script = '<?php spl_autoload_register(static function (string $class): void {'
            . '    foreach (' . $folders . ' as $prefix => $folder) {'
            . '        if (str_starts_with($class, $prefix)) { require $folder . str_replace("\\\\", "/", substr($class, strlen($prefix))) . ".php"; }'
            . '    }'
            . '});'
            . 'ob_start();'
            . '(new FeedbackSite\Inbox\Download(200, [], static function (Closure $write): void {'
            . '    for ($i = 0; $i < 32; $i++) { $write(str_repeat("x", 1_048_576)); }'
            . '}))->send();';
        $file = $this->state . '-send.php';
        $sent = $this->state . '-sent.csv';
        file_put_contents($file, $script);
        try {
            $process = proc_open([PHP_BINARY, '-d', 'memory_limit=16M', '-d', 'display_errors=stderr', $file], [1 => ['file', $sent, 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[2]);

            self::assertSame(0, proc_close($process), $errors);
            clearstatcache();
            self::assertSame(32 * 1_048_576, filesize($sent), $errors);
        } finally {
            @unlink($file);
            @unlink($sent);
        }
    }

    /** A full table is read a part at a time, and each message is in the file once. */
    public function testTheDownloadReadsInPartsAndHoldsEachMessageOnce(): void
    {
        for ($i = 1; $i <= 1234; $i++) {
            $this->messages->add("Message {$i}", self::NOW - 1234 + $i);
        }
        $token = $this->signIn();
        $reads = $this->messages->reads;

        $download = $this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token]);
        self::assertSame($reads + 1, $this->messages->reads, 'The download read more than its first part before it was sent.');
        $rows = self::rows(self::file($download));

        self::assertSame($reads + 3, $this->messages->reads);
        self::assertCount(1235, $rows);
        self::assertSame(array_map(static fn(int $i): string => "Message {$i}", range(1234, 1)), array_column(array_slice($rows, 1), 4));
    }

    public function testADatabaseThatStopsAnsweringSaysSoOnEveryPageAndInTheFile(): void
    {
        for ($i = 1; $i <= 600; $i++) {
            $this->messages->add("Message {$i}", self::NOW);
        }
        $token = $this->signIn();
        $this->messages->failsFromRead = $this->messages->reads + 1;
        foreach (['/inbox', '/inbox/3', '/inbox/download'] as $path) {
            $answer = $this->ask('GET', $path, cookies: [Cookies::SESSION => $token]);
            self::assertSame(503, $answer->status, $path);
            self::assertStringContainsString('The database does not answer. The messages are still in it.', $answer->body);
            self::assertStringNotContainsString('2002', $answer->body);
            self::assertStringContainsString('href="/inbox">Back to the Inbox</a>', $answer->body);
        }

        $this->messages->failsFromRead = $this->messages->reads + 2;
        $rows = self::rows(self::file($this->ask('GET', '/inbox/download', cookies: [Cookies::SESSION => $token])));
        self::assertCount(502, $rows);
        self::assertStringStartsWith('The download stopped here', $rows[501][4]);
    }

    public function testHeadSendsNoBodyAndWritesNothing(): void
    {
        $token = $this->signIn();
        [$browser, $answer] = $this->allowed('operator-example');

        $head = $this->ask('HEAD', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser, Cookies::SESSION => $token]);
        self::assertSame(200, $head->status);
        self::assertSame('', $head->body);
        self::assertSame(303, $this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser])->status, 'A HEAD used the state up.');
    }

    public function testAStateFolderThatCannotBeWrittenSignsNobodyIn(): void
    {
        file_put_contents($this->state . '-file', '');
        try {
            $app = $this->inbox(state: $this->state . '-file/state');
            $answer = $app->handle(new FormRequest('POST', '/inbox', [], self::ADDRESS, origin: 'https://' . self::HOST, host: self::HOST, fetchSite: 'same-origin'));
            self::assertSame(503, $answer->status);
            self::assertStringContainsString('cannot write its state folder', $answer->body);
            self::assertSame([], $answer->cookies);
        } finally {
            unlink($this->state . '-file');
        }
    }

    public function testTheFileKeepsFewSignInsAndADamagedOneSignsNobodyIn(): void
    {
        $file = new SessionFile($this->state, self::NOW);
        self::assertNotNull($file->startSignIn(bin2hex(random_bytes(32))));
        $empty = (string) file_get_contents($this->state . '/inbox.json');
        for ($i = 0; $i < 50; $i++) {
            self::assertNotNull($file->startSignIn(bin2hex(random_bytes(32))));
        }
        self::assertSame($empty, (string) file_get_contents($this->state . '/inbox.json'), 'Starting a sign-in wrote to the file.');

        for ($i = 0; $i < SessionFile::MOST_USED + 50; $i++) {
            $browser = bin2hex(random_bytes(32));
            $state   = (string) (new SessionFile($this->state, self::NOW + intdiv($i, 10)))->startSignIn($browser);
            self::assertTrue((new SessionFile($this->state, self::NOW + intdiv($i, 10)))->finishSignIn($browser, $state));
        }
        $kept = json_decode((string) file_get_contents($this->state . '/inbox.json'), true);
        self::assertIsArray($kept);
        self::assertCount(SessionFile::MOST_USED, (array) $kept['used']);

        $token = (string) $file->startSession(self::OPERATOR, '');
        self::assertNotNull($file->sessionEnds($token, self::OPERATOR));
        foreach (['', '{', '[]', '{"sessions":{"' . hash('sha256', $token) . '":{"person":"1001","until":9999999999}}}'] as $damaged) {
            file_put_contents($this->state . '/inbox.json', $damaged);
            self::assertNull($file->sessionEnds($token, self::OPERATOR), $damaged);
        }
    }

    public function testTheVerifierIsTheOneTheChallengeWasMadeOf(): void
    {
        $verifier = InboxPages::verifier(str_repeat('ab', 32), str_repeat('cd', 32));

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $verifier);
        self::assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), InboxPages::challenge($verifier));
        self::assertNotSame($verifier, InboxPages::verifier(str_repeat('ab', 32), str_repeat('ce', 32)));
    }

    /** The website with the Inbox on, for the operator the config names. */
    private function inbox(int $now = self::NOW, int $operator = self::OPERATOR, ?string $state = null): FeedbackApp
    {
        $config = FeedbackConfig::fromJson((string) json_encode([
            'url'                => 'https://' . self::HOST,
            'database'           => ['host' => 'localhost', 'name' => 'f', 'user' => 'f', 'password' => 'f'],
            'operator_github_id' => $operator,
            'github'             => ['client_id' => GitHubStub::CLIENT_ID, 'client_secret' => GitHubStub::CLIENT_SECRET],
        ]));
        self::assertInstanceOf(FeedbackConfig::class, $config);
        $this->transport->now = $now;
        $shell = new Shell(self::ROOT . '/site/templates', self::ROOT . '/feedback/templates', ['sections' => ['guides', 'manual', 'api'], 'presets' => false], new SiteUrls(SiteUrls::FEEDBACK));

        return new FeedbackApp($shell, new Ledger($this->state), $this->messages, $now, new InboxPages($config, new SessionFile($state ?? $this->state, $now), $this->messages, new GitHub($config, $this->transport), $shell, $now));
    }

    /**
     * @param array<string, string> $fields
     * @param array<array-key, mixed> $query
     * @param array<string, string> $cookies
     */
    private function ask(string $method, string $path, array $fields = [], array $query = [], array $cookies = [], int $now = self::NOW, int $operator = self::OPERATOR, string $origin = 'https://' . self::HOST, string $fetchSite = 'same-origin'): Response|Download
    {
        $parts = explode('?', $path, 2);
        if (isset($parts[1])) {
            parse_str($parts[1], $more);
            $query += $more;
        }
        $kept = [];
        foreach ($query as $key => $value) {
            if (is_string($key) && is_string($value) && in_array($key, FormRequest::QUERY_KEYS, true)) {
                $kept[$key] = $value;
            }
        }

        return $this->inbox($now, $operator)->handle(new FormRequest($method, $parts[0], $fields, self::ADDRESS, 'application/x-www-form-urlencoded', strlen(http_build_query($fields)), $origin, self::HOST, '', $fetchSite, $kept, $cookies));
    }

    /**
     * Starts a sign-in and lets GitHub's account allow it.
     *
     * @return array{string, array<array-key, mixed>} The browser's cookie and GitHub's answer.
     */
    private function allowed(string $login): array
    {
        $start = $this->ask('POST', '/inbox');
        parse_str((string) parse_url($start->headers['Location'] ?? '', PHP_URL_QUERY), $query);
        parse_str((string) parse_url($this->github->authorize($query, $login, self::NOW), PHP_URL_QUERY), $answer);
        $this->github->calls = [];

        return [self::cookie($start, Cookies::SIGN_IN), $answer];
    }

    /** Signs the operator in and answers the session's cookie. */
    private function signIn(): string
    {
        [$browser, $answer] = $this->allowed('operator-example');

        return self::cookie($this->ask('GET', '/inbox', query: $answer, cookies: [Cookies::SIGN_IN => $browser]), Cookies::SESSION);
    }

    /** The whole file of a download. */
    private static function file(Response|Download $answer): string
    {
        self::assertInstanceOf(Download::class, $answer);

        return $answer->text();
    }

    private static function cookie(Response|Download $answer, string $name): string
    {
        foreach ($answer->cookies as $line) {
            if (str_starts_with($line, $name . '=')) {
                return explode(';', substr($line, strlen($name) + 1))[0];
            }
        }

        return '';
    }

    /**
     * The rows of a CSV file as a spreadsheet reads them.
     *
     * @return list<list<string>>
     */
    private static function rows(string $text): array
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, substr($text, strlen(Csv::BOM)));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = array_map(strval(...), $row);
        }

        return $rows;
    }
}
