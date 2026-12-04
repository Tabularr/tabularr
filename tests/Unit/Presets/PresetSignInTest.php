<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Accounts\SignInAttempts;
use PresetSite\Accounts\SignInTrouble;
use PresetSite\GitHub\GitHub;
use PresetSite\GitHub\GitHubUser;
use PresetSite\GitHub\Webhook;
use PresetSite\Host\SiteLog;
use PresetSite\Http\Cookies;
use PresetSite\Http\WebRequest;
use Site\Http\Request;
use Tests\Support\Presets\GitHubStub;
use Tests\Support\Presets\PresetHost;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds what the preset website asks GitHub, what it makes of the answers, and what its sign-in pages
 * do before any database is asked. `AccountsOverMariaDbTest` holds the rest over MariaDB.
 */
final class PresetSignInTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private PresetHost $host;

    private GitHub $github;

    protected function setUp(): void
    {
        $tree = $this->createTemporaryDirectory('presets-host');
        mkdir($tree . '/private');
        // No server answers here, so every statement fails.
        $this->host   = new PresetHost($tree, ['host' => '127.0.0.1;port=1', 'name' => 'none', 'user' => 'none', 'password' => 'none']);
        $this->github = new GitHub($this->host->config(), $this->host->http, new SiteLog($tree, PresetHost::NOW));
    }

    public function testTheChallengeIsTheOneOfTheStandard(): void
    {
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', SignInAttempts::challenge(self::VERIFIER), 'RFC 7636, appendix B.');

        $verifier = SignInAttempts::verifier(str_repeat('a', 64), str_repeat('b', 64));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $verifier);
        self::assertNotSame($verifier, SignInAttempts::verifier(str_repeat('a', 64), str_repeat('c', 64)));
        self::assertNotSame($verifier, SignInAttempts::verifier(str_repeat('c', 64), str_repeat('b', 64)));
    }

    public function testGitHubIsAskedForNothingButWhoThePersonIs(): void
    {
        $url = $this->github->authorizeUrl('the-state', SignInAttempts::challenge(self::VERIFIER));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertStringStartsWith('https://github.com/login/oauth/authorize?', $url);
        self::assertSame([
            'client_id'             => GitHubStub::CLIENT_ID,
            'redirect_uri'          => 'https://presets.tabularr.com/sign-in/callback',
            'state'                 => 'the-state',
            'code_challenge'        => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256',
        ], $query);
    }

    /**
     * A GitHub App whose user tokens expire, GitHub's default for a new App, gives a refresh token
     * beside the access token, and revoking the access token leaves the refresh token counting for
     * six months. The sign-in therefore deletes the account's grant of the App, which ends both.
     */
    public function testATokenIsAskedWithOnceAndEveryTokenOfTheSignInEnds(): void
    {
        $user = $this->github->identify($this->code('stranger'), self::VERIFIER);

        self::assertInstanceOf(GitHubUser::class, $user);
        self::assertSame([2002, 'stranger', '2019-11-12'], [$user->id, $user->login, $user->since]);
        self::assertSame(['POST /login/oauth/access_token', 'GET /user', 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/grant'], $this->host->github->calls);
        self::assertSame([], $this->host->github->tokens, 'The access token still counts at GitHub.');
        self::assertSame([], $this->host->github->refreshTokens, 'The refresh token GitHub gave with it still counts.');
        self::assertSame('', $this->host->log());
    }

    public function testEveryTokenEndsWhenThePersonCannotSignIn(): void
    {
        self::assertSame(SignInTrouble::NotAPerson, $this->github->identify($this->code('a-bot'), self::VERIFIER));
        self::assertCount(1, $this->host->github->given);
        self::assertSame([], $this->host->github->tokens);
        self::assertSame([], $this->host->github->refreshTokens);
    }

    /**
     * An App whose tokens do not expire gives no refresh token, so the sign-in revokes the one
     * token and leaves the grant, and GitHub does not ask the person to allow the App again.
     */
    public function testAnAppWhoseTokensDoNotExpireKeepsItsGrantAndLosesTheToken(): void
    {
        $this->host->github->expiresTokens = false;

        self::assertInstanceOf(GitHubUser::class, $this->github->identify($this->code('stranger'), self::VERIFIER));
        self::assertSame([], $this->host->github->tokens);
        self::assertSame([], $this->host->github->refreshTokens);
        self::assertSame(['POST /login/oauth/access_token', 'GET /user', 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/token'], $this->host->github->calls);
    }

    /** A grant GitHub does not delete is asked twice, written down, and the access token is still revoked. */
    public function testAGrantThatCannotBeDeletedStillLosesItsAccessToken(): void
    {
        $this->host->github->refusesToDeleteGrant = true;

        self::assertInstanceOf(GitHubUser::class, $this->github->identify($this->code('stranger'), self::VERIFIER));
        $grant = 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/grant';
        self::assertSame(['POST /login/oauth/access_token', 'GET /user', $grant, $grant, 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/token'], $this->host->github->calls);
        self::assertSame([], $this->host->github->tokens);
        self::assertMatchesRegularExpression('/^2026-12-01 19:00:00 GitHub did not delete the grant of a sign-in: 422\.\n$/D', $this->host->log());
    }

    public function testARevocationIsTriedTwiceAndThenWrittenDown(): void
    {
        $this->host->github->expiresTokens = false;
        $this->host->github->refusesToRevoke = true;

        self::assertInstanceOf(GitHubUser::class, $this->github->identify($this->code('stranger'), self::VERIFIER));
        self::assertCount(2, array_filter($this->host->github->calls, static fn(string $call): bool => str_starts_with($call, 'DELETE')));
        self::assertMatchesRegularExpression('/^2026-12-01 19:00:00 GitHub did not revoke a token: 422\.\n$/D', $this->host->log());
    }

    public function testACodeNeedsItsOwnVerifierAndCountsOnce(): void
    {
        $code = $this->code('stranger');
        self::assertSame(SignInTrouble::Expired, $this->github->identify($code, 'another-verifier'));
        self::assertSame(SignInTrouble::Expired, $this->github->identify($code, self::VERIFIER), 'GitHub takes a code once.');
        self::assertSame([], $this->host->github->given);
    }

    public function testEachRefusalOfGitHubHasItsOwnWords(): void
    {
        self::assertSame(SignInTrouble::NoEmail, $this->github->identify($this->code('no-email'), self::VERIFIER));

        $this->host->githubConfig = ['client_secret' => 'not-the-secret-of-the-app'];
        $tree  = $this->createTemporaryDirectory('presets-host');
        mkdir($tree . '/private');
        $wrong = new GitHub($this->host->config(), $this->host->http, new SiteLog($tree, PresetHost::NOW));
        self::assertSame(SignInTrouble::GitHubRefused, $wrong->identify('code', self::VERIFIER));
        self::assertStringNotContainsString('not-the-secret', (string) file_get_contents($tree . '/private/log/2026-12.log'));

        $this->host->github->isDown = true;
        self::assertSame(SignInTrouble::GitHubDown, $this->github->identify('code', self::VERIFIER));
        $this->host->http->isSilent = true;
        self::assertSame(SignInTrouble::GitHubDown, $this->github->identify('code', self::VERIFIER));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function notPeople(): iterable
    {
        $person = ['id' => 7, 'login' => 'a', 'type' => 'User', 'created_at' => '2020-01-01T00:00:00Z'];
        yield 'no number' => [['id' => '7'] + $person];
        yield 'a number below one' => [['id' => 0] + $person];
        yield 'an organization' => [['type' => 'Organization'] + $person];
        yield 'a login with markup' => [['login' => '<b>'] + $person];
        yield 'a login with a line break' => [['login' => "a\n"] + $person];
        yield 'a long login' => [['login' => str_repeat('a', 101)] + $person];
        yield 'no day' => [['created_at' => null] + $person];
        yield 'a day that never was' => [['created_at' => '2020-02-30T00:00:00Z'] + $person];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('notPeople')]
    public function testAnAccountThatIsNotDescribedAsGitHubDoesIsNotRead(array $data): void
    {
        self::assertNull(GitHubUser::fromArray($data));
    }

    public function testAMessageOfGitHubsIsReadOnlyWithItsSignature(): void
    {
        $webhook = new Webhook("It's a Secret to Everybody");
        $message = static fn(string $body, string $signature, string $event = 'github_app_authorization'): WebRequest => new WebRequest(new Request('POST', '/github/webhook'), headers: ['x-github-event' => $event, 'x-hub-signature-256' => $signature], body: $body);

        self::assertTrue($webhook->isSigned($message('Hello, World!', 'sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17')), 'The example of GitHub\'s own page.');
        self::assertFalse($webhook->isSigned($message('Hello, World?', 'sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17')));
        self::assertFalse($webhook->isSigned($message('', 'sha256=' . hash_hmac('sha256', '', "It's a Secret to Everybody"))));

        self::assertSame(7, $webhook->revoked($message('{"action":"revoked","sender":{"id":7}}', '')));
        foreach (['{"action":"created","sender":{"id":7}}', '{"action":"revoked","sender":{"id":"7"}}', '{"action":"revoked"}', '[]', 'x'] as $body) {
            self::assertNull($webhook->revoked($message($body, '')), $body);
        }
        self::assertNull($webhook->revoked($message('{"action":"revoked","sender":{"id":7}}', '', 'installation')));
    }

    public function testTheSignInPageSaysWhatIsKeptAndMayLeadToGitHub(): void
    {
        $page = $this->host->get('/sign-in');

        self::assertSame(200, $page->status);
        self::assertStringContainsString('Only the operator of this website can sign in.', $page->body);
        self::assertStringContainsString("form-action 'self' https://github.com", $page->headers['Content-Security-Policy']);
        self::assertStringNotContainsString('class="ps-bar"', $page->body);
        $this->host->open = true;
        self::assertStringContainsString('An account is only needed to send or rate a preset.', $this->host->get('/sign-in')->body);
        self::assertStringContainsString('class="ps-bar"', $this->host->get('/sign-in')->body);
        self::assertStringNotContainsString('github.com', $this->host->get('/')->headers['Content-Security-Policy']);
    }

    public function testASignInStartsOnlyOnAPageOfThisSite(): void
    {
        foreach ([['origin' => 'https://evil.example'], ['origin' => ''], ['origin' => 'https://tabularr.com'], ['sec-fetch-site' => 'cross-site'], ['sec-fetch-site' => 'same-site'], ['content-type' => 'multipart/form-data']] as $headers) {
            $answer = $this->host->post('/sign-in', [], $headers);
            self::assertSame(403, $answer->status, (string) json_encode($headers));
            self::assertSame([], $answer->cookies);
        }
    }

    public function testAnAnswerOfGitHubWithoutASignInIsRefused(): void
    {
        self::assertSame(400, $this->host->get('/sign-in/callback?code=x&state=' . str_repeat('a', 64))->status);
        $this->host->cookies = [Cookies::SIGN_IN => "not\nours"];
        self::assertSame(400, $this->host->get('/sign-in/callback?code=x&state=' . str_repeat('a', 64))->status);
        $this->host->cookies = [Cookies::SIGN_IN => str_repeat('a', 64)];
        self::assertSame(400, $this->host->get('/sign-in/callback?code=x&state=%27')->status);
        self::assertSame([], $this->host->github->calls);
    }

    public function testEachPathAnswersItsOwnMethods(): void
    {
        foreach (['/sign-out' => 'GET', '/account' => 'POST', '/sign-in/callback' => 'POST', '/github/webhook' => 'GET'] as $path => $method) {
            $answer = $method === 'GET' ? $this->host->get($path) : $this->host->post($path);
            self::assertSame(405, $answer->status, $path);
        }
        self::assertSame('POST', $this->host->get('/sign-out')->headers['Allow']);
        self::assertSame('GET, HEAD', $this->host->post('/account')->headers['Allow']);
    }

    public function testTheSiteStillShowsItsPresetsWhenTheDatabaseDoesNotAnswer(): void
    {
        $this->host->cookies = [Cookies::SESSION => str_repeat('a', 64)];

        self::assertSame(200, $this->host->get('/')->status);
        $account = $this->host->get('/account');
        self::assertSame(503, $account->status);
        self::assertStringContainsString('Nothing was changed.', $account->body);
        self::assertStringContainsString('A page under /account could not be answered.', $this->host->log());
        self::assertStringNotContainsString(str_repeat('a', 64), $this->host->log());
    }

    public function testACookieStaysOnThisHostAndAwayFromScripts(): void
    {
        self::assertSame('__Host-presets-session=abc; Path=/; Max-Age=60; Secure; HttpOnly; SameSite=Lax', Cookies::set(Cookies::SESSION, 'abc', 60));
        foreach ([Cookies::SESSION, Cookies::SIGN_IN] as $name) {
            self::assertStringStartsWith('__Host-', $name);
        }
        self::assertStringContainsString('Max-Age=0', Cookies::clear(Cookies::SESSION));
    }

    public function testEveryTroubleHasWordsAndAStatus(): void
    {
        foreach (SignInTrouble::cases() as $trouble) {
            self::assertGreaterThanOrEqual(400, $trouble->status());
            self::assertMatchesRegularExpression('/^[A-Z].+\.$/', $trouble->sentence());
            self::assertNotSame('', $trouble->title());
        }
    }

    private function code(string $login): string
    {
        parse_str((string) parse_url($this->github->authorizeUrl('s', SignInAttempts::challenge(self::VERIFIER)), PHP_URL_QUERY), $query);
        parse_str((string) parse_url($this->host->github->authorize($query, $login, PresetHost::NOW), PHP_URL_QUERY), $answer);

        return is_string($answer['code'] ?? null) ? $answer['code'] : '';
    }
}
