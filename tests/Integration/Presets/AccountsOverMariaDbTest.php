<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\Sessions;
use PresetSite\Database\Database;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Database\Schema;
use PresetSite\GitHub\GitHub;
use PresetSite\Host\Nightly;
use PresetSite\Host\Switches;
use PresetSite\Http\Cookies;
use Tests\Support\Presets\GitHubStub;
use Tests\Support\Presets\MariaDbTestCase;

/**
 * Holds the accounts of the preset website over MariaDB, with a stub of GitHub: who may sign in, what
 * is kept, what ends a session, and what the site's own user may do.
 */
final class AccountsOverMariaDbTest extends MariaDbTestCase
{
    public function testTheOperatorSignsInWhileTheSiteIsClosed(): void
    {
        $answer = $this->host->signIn('operator-example');

        self::assertSame(303, $answer->status);
        self::assertSame('/account', $answer->headers['Location']);
        self::assertSame(['1001 operator-example 2015-03-04 2026-12-01 2026-12-01'], $this->column("SELECT CONCAT_WS(' ', github_id, login, github_since, first_day, last_day) FROM people"));
        self::assertSame(['2026-12-02 07:00:00'], $this->column('SELECT expires_at FROM sessions'), 'The operator\'s session lasts 12 hours.');

        $page = $this->host->get('/account');
        self::assertSame(200, $page->status);
        self::assertSame('no-store', $page->headers['Cache-Control']);
        self::assertStringContainsString('operator-example', $page->body);
        self::assertStringContainsString('class="ps-bar"', $this->host->get('/')->body);

        $this->host->wait(Sessions::OPERATOR_SECONDS + 1);
        self::assertSame('/sign-in', $this->host->get('/account')->headers['Location'] ?? '');
    }

    public function testNobodyElseSignsInWhileTheSiteIsClosed(): void
    {
        $answer = $this->host->signIn('stranger');

        self::assertSame(403, $answer->status);
        self::assertStringContainsString('Accounts are not open yet', $answer->body);
        self::assertSame(0, $this->rowsIn('people'));
        self::assertSame(0, $this->rowsIn('sessions'));
        self::assertSame([], $this->host->github->tokens, 'The token still counts.');
        self::assertStringNotContainsString('class="ps-bar"', $this->host->get('/')->body);
        self::assertStringNotContainsString('href="/sign-in"', $this->host->get('/')->body);
    }

    public function testAnyoneSignsInOnceTheSiteIsOpen(): void
    {
        $this->host->open = true;
        self::assertStringContainsString('href="/sign-in"', $this->host->get('/')->body);

        self::assertSame(303, $this->host->signIn('stranger')->status);
        self::assertSame(['2026-12-31 19:00:00'], $this->column('SELECT expires_at FROM sessions'));
        self::assertStringContainsString('>stranger</a>', $this->host->get('/')->body);

        // Closing the site signs everyone but the operator out at once.
        $this->host->open = false;
        self::assertSame('/sign-in', $this->host->get('/account')->headers['Location'] ?? '');
        self::assertStringNotContainsString('stranger', $this->host->get('/')->body);
    }

    public function testTheTokenIsRevokedAndNothingOfASignInIsKept(): void
    {
        $this->host->open = true;
        $callback = $this->host->allow($this->host->startSignIn(), 'stranger');
        $before   = $this->everything();
        $this->host->get($callback);

        self::assertCount(1, $this->host->github->given);
        self::assertSame([], $this->host->github->tokens);
        self::assertSame([], $this->host->github->refreshTokens);
        self::assertSame(['POST /login/oauth/access_token', 'GET /user', 'DELETE /applications/' . GitHubStub::CLIENT_ID . '/grant'], $this->host->github->calls);

        parse_str((string) parse_url($callback, PHP_URL_QUERY), $query);
        $kept = $before . $this->everything() . $this->host->log();
        foreach ([$this->host->github->given[0], $query['code'] ?? 'x', $query['state'] ?? 'x', $this->host->cookies[Cookies::SESSION], 'person@example.com', 'A Real Name', $this->host->address] as $secret) {
            self::assertIsString($secret);
            self::assertStringNotContainsString($secret, $kept);
        }
    }

    public function testATokenThatCannotBeRevokedIsWrittenDownWithoutIt(): void
    {
        $this->host->github->expiresTokens = false;
        $this->host->github->refusesToRevoke = true;

        self::assertSame(303, $this->host->signIn('operator-example')->status);
        self::assertStringContainsString('GitHub did not revoke a token: 422.', $this->host->log());
        self::assertStringNotContainsString('ghu_', $this->host->log() . $this->everything());
    }

    public function testAStateCountsOnceInItsOwnBrowserAndForTenMinutes(): void
    {
        $callback = $this->host->allow($this->host->startSignIn(), 'operator-example');
        $browser  = $this->host->cookies;

        $this->host->cookies = [];
        self::assertSame(400, $this->host->get($callback)->status, 'Another browser used the state.');
        $this->host->cookies = [Cookies::SIGN_IN => str_repeat('a', 64)];
        self::assertSame(400, $this->host->get($callback)->status, 'Another browser used the state.');
        self::assertSame(0, count($this->host->github->calls), 'GitHub was asked with a state that did not count.');

        $this->host->cookies = $browser;
        self::assertSame(303, $this->host->get($callback)->status);
        $this->host->cookies = $browser;
        self::assertSame(400, $this->host->get($callback)->status, 'The state counted twice.');
        self::assertSame(0, $this->rowsIn('sign_ins'));

        $late  = $this->host->allow($this->host->startSignIn(), 'operator-example');
        $asked = count($this->host->github->calls);
        $this->host->wait(601);
        self::assertSame(400, $this->host->get($late)->status);
        self::assertCount($asked, $this->host->github->calls, 'The state counted after ten minutes.');
    }

    public function testACodeOfAnotherSignInIsRefused(): void
    {
        $theirs = $this->host->allow($this->host->startSignIn(), 'operator-example');
        $mine   = $this->host->allow($this->host->startSignIn(), 'operator-example');
        parse_str((string) parse_url($theirs, PHP_URL_QUERY), $stolen);
        parse_str((string) parse_url($mine, PHP_URL_QUERY), $own);

        $answer = $this->host->get('/sign-in/callback?' . http_build_query(['code' => $stolen['code'] ?? '', 'state' => $own['state'] ?? '']));
        self::assertSame(400, $answer->status, 'GitHub takes a code only with the verifier of its own sign-in.');
        self::assertSame(0, $this->rowsIn('sessions'));
    }

    public function testEachRefusalOfGitHubSaysWhy(): void
    {
        $this->host->open = true;
        $refused = $this->host->signIn('stranger', false);
        self::assertSame(403, $refused->status);
        self::assertStringContainsString('you did not allow it', $refused->body);

        self::assertStringContainsString('verify your email address', $this->host->signIn('no-email')->body);
        self::assertStringContainsString('Only a personal GitHub account', $this->host->signIn('a-bot')->body);
        self::assertSame([], $this->host->github->tokens);

        $this->host->http->isSilent = true;
        $silent = $this->host->signIn('stranger');
        self::assertSame(502, $silent->status);
        self::assertStringContainsString('GitHub did not answer', $silent->body);
        $this->host->http->isSilent = false;
        $this->host->github->isDown = true;
        self::assertSame(502, $this->host->signIn('stranger')->status);
        $this->host->github->isDown = false;

        $this->host->githubConfig = ['client_secret' => 'not-the-secret-of-the-app'];
        self::assertStringContainsString('It is a problem of this website', $this->host->signIn('stranger')->body);
        self::assertStringContainsString('GitHub refused the code: incorrect_client_credentials.', $this->host->log());
        self::assertSame(0, $this->rowsIn('people'));
    }

    public function testTenSignInsAnHourForAnAddressAndForAPerson(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->host->signIn('operator-example');
        }
        self::assertSame(429, $this->host->post('/sign-in')->status);
        $this->host->address = '203.0.113.8';
        self::assertSame(429, $this->host->signIn('operator-example')->status, 'The person is counted as well.');
        $this->host->address = '203.0.113.9';
        self::assertSame(303, $this->host->post('/sign-in')->status);

        $this->host->wait(3_600);
        self::assertSame(303, $this->host->signIn('operator-example')->status);
    }

    public function testTheKeyOfADayIsForgottenWithItsCounts(): void
    {
        $this->host->signIn('operator-example');
        self::assertSame(['2026-12-01'], $this->column('SELECT day FROM limit_keys'));
        $scrambled = $this->column("SELECT who FROM limits WHERE what = 'sign-in'");
        self::assertCount(2, $scrambled, 'One for the address and one for the person.');

        $this->host->wait(86_400);
        $this->host->post('/sign-in');
        self::assertSame(['2026-12-02'], $this->column('SELECT day FROM limit_keys'));
        self::assertCount(1, $this->column("SELECT who FROM limits WHERE what = 'sign-in'"));
        self::assertNotContains($this->column("SELECT who FROM limits WHERE what = 'sign-in'")[0], $scrambled, 'An address is scrambled the same way on two days.');
    }

    public function testARequestOfYesterdayLeavesTheCountsOfToday(): void
    {
        $this->host->wait(86_400);
        for ($i = 0; $i < 10; $i++) {
            $this->host->post('/sign-in');
        }
        $key = $this->column("SELECT secret FROM limit_keys WHERE day = '2026-12-02'");
        // One that began before midnight and is counted after it.
        $this->host->now     -= 86_400;
        $this->host->address = '203.0.113.8';
        $this->host->post('/sign-in');
        $this->host->now     += 86_400;
        $this->host->address = '203.0.113.7';
        self::assertSame($key, $this->column("SELECT secret FROM limit_keys WHERE day = '2026-12-02'"));
        self::assertSame(429, $this->host->post('/sign-in')->status, 'The counts of the day began again.');
    }

    public function testTwoRequestsCountAsTwo(): void
    {
        $one = new Limits(new Database($this->host->config()), $this->host->now);
        $two = new Limits(new Database($this->host->config()), $this->host->now);
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($one->allowsAddress(Limit::SignIn, 'a'));
            self::assertTrue($two->allowsAddress(Limit::SignIn, 'a'));
        }
        self::assertFalse($one->allowsAddress(Limit::SignIn, 'a'));
        self::assertTrue($two->allowsAddress(Limit::SignIn, 'b'));
    }

    public function testAnAccountThatTakesItsPermissionBackIsSignedOutEverywhere(): void
    {
        $this->host->open = true;
        $this->host->github->expiresTokens = false;
        $this->host->signIn('stranger');
        $this->host->wait(GitHub::OWN_GRANT_SECONDS + 1);
        $message = $this->host->github->revoke('stranger');
        $hear    = fn(string $signature, string $event = 'github_app_authorization') => $this->host->post('/github/webhook', [], ['content-type' => 'application/json', 'origin' => '', 'x-github-event' => $event, 'x-hub-signature-256' => $signature], $message['body']);

        self::assertSame(403, $hear('sha256=' . str_repeat('0', 64))->status);
        self::assertSame(403, $hear('')->status);
        self::assertSame("Nothing to do.\n", $hear($message['signature'], 'ping')->body);
        self::assertSame(1, $this->rowsIn('sessions'));

        self::assertSame("Signed out.\n", $hear($message['signature'])->body);
        self::assertSame(0, $this->rowsIn('sessions'));
        self::assertSame(1, $this->rowsIn('people'), 'The account itself stays until the person deletes it.');
    }

    /**
     * The sign-in deletes the person's grant of the App, and GitHub's message about that, which may
     * come seconds later, ends no session the sign-in began. A session older than that still ends.
     */
    public function testTheMessageAboutTheSignInsOwnGrantEndsNoSessionItBegan(): void
    {
        $this->host->open = true;
        self::assertSame(303, $this->host->signIn('stranger')->status);
        self::assertSame(1, $this->rowsIn('sessions'));
        $this->host->wait(5);
        $message = $this->host->github->revoke('stranger');
        $hear    = fn() => $this->host->post('/github/webhook', [], ['content-type' => 'application/json', 'origin' => '', 'x-github-event' => 'github_app_authorization', 'x-hub-signature-256' => $message['signature']], $message['body']);

        self::assertSame("Signed out.\n", $hear()->body);
        self::assertSame(1, $this->rowsIn('sessions'), 'The sign-in that deleted the grant stays signed in.');

        $this->host->wait(GitHub::OWN_GRANT_SECONDS);
        self::assertSame("Signed out.\n", $hear()->body);
        self::assertSame(0, $this->rowsIn('sessions'));
    }

    public function testAFormIsTakenOnlyFromAPageOfItsOwnSession(): void
    {
        $this->host->signIn('operator-example');
        $token = $this->host->formToken();

        self::assertSame(403, $this->host->post('/sign-out')->status);
        self::assertSame(403, $this->host->post('/sign-out', ['form' => str_repeat('0', 64)])->status);
        self::assertSame(403, $this->host->post('/sign-out', ['form' => $token], ['origin' => 'https://evil.example'])->status);
        self::assertSame(403, $this->host->post('/sign-out', ['form' => $token], ['origin' => ''])->status);
        self::assertSame(403, $this->host->post('/sign-out', ['form' => $token], ['sec-fetch-site' => 'same-site'])->status);
        self::assertSame(403, $this->host->post('/sign-out', ['form' => $token], ['content-type' => 'text/plain'])->status);
        self::assertSame(1, $this->rowsIn('sessions'));

        self::assertSame(303, $this->host->post('/sign-out', ['form' => $token])->status);
        self::assertSame(0, $this->rowsIn('sessions'));
        self::assertArrayNotHasKey(Cookies::SESSION, $this->host->cookies);
    }

    public function testSigningInAgainEndsTheSessionBefore(): void
    {
        $this->host->signIn('operator-example');
        $first = $this->host->cookies;
        $this->host->signIn('operator-example');
        self::assertSame(1, $this->rowsIn('sessions'));

        $this->host->cookies = $first;
        self::assertSame('/sign-in', $this->host->get('/account')->headers['Location'] ?? '');
    }

    public function testSigningOutEverywhereEndsEverySession(): void
    {
        $this->host->signIn('operator-example');
        $this->host->cookies = [];
        $this->host->signIn('operator-example');
        self::assertSame(2, $this->rowsIn('sessions'));
        self::assertStringContainsString('2 browsers', $this->host->get('/account')->body);

        $this->host->post('/sign-out', ['form' => $this->host->formToken(), 'everywhere' => '1']);
        self::assertSame(0, $this->rowsIn('sessions'));
    }

    public function testTheExportHoldsEverythingTheTablesHold(): void
    {
        $this->host->signIn('operator-example');
        $answer = $this->host->get('/account/export.json');

        self::assertSame('attachment; filename="presets-account.json"', $answer->headers['Content-Disposition']);
        self::assertSame('no-store', $answer->headers['Cache-Control']);
        $data = json_decode($answer->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'exported_at' => '2026-12-01 19:00:00',
            'times'       => 'UTC',
            'account'     => ['github_id' => 1001, 'github_login' => 'operator-example', 'github_account_made_on' => '2015-03-04', 'first_signed_in_on' => '2026-12-01', 'last_signed_in_on' => '2026-12-01'],
            'sessions'    => [['signed_in_at' => '2026-12-01 19:00:00', 'expires_at' => '2026-12-02 07:00:00']],
            'draft'       => null,
            'presets'     => [],
            'decisions'   => [],
            'ratings'     => [],
            'downloads'   => [],
            'ratings_void_since' => null,
            'rating_bursts' => [],
            'block'       => null,
            'collections' => [],
        ], $data);

        // A column that names a person is in the export, so a new one is not forgotten.
        $named = $this->column("SELECT CONCAT(table_name, '.', column_name) FROM information_schema.columns WHERE table_schema = DATABASE() AND (column_name IN ('person', 'author') OR table_name = 'people') ORDER BY CAST(table_name AS BINARY), ordinal_position");
        self::assertSame(['blocks.person', 'burst_people.person', 'bursts.author', 'collections.author', 'decisions.person', 'draft_drawings.person', 'drafts.person', 'people.github_id', 'people.login', 'people.github_since', 'people.first_day', 'people.last_day', 'person_downloads.person', 'presets.author', 'ratings.person', 'sessions.person', 'voids.person'], $named);
    }

    public function testDeletingTheAccountLeavesNothingOfIt(): void
    {
        $this->host->open = true;
        $this->host->signIn('stranger');
        $token = $this->host->formToken('/account/delete');

        self::assertSame(200, $this->host->post('/account/delete', ['form' => $token])->status, 'Without the box checked, it only asks.');
        self::assertSame(1, $this->rowsIn('people'));

        $answer = $this->host->post('/account/delete', ['form' => $token, 'sure' => '1']);
        self::assertSame('/account/deleted', $answer->headers['Location'] ?? '');
        self::assertStringContainsString('The account is deleted', $this->host->get('/account/deleted')->body);
        self::assertSame(0, $this->rowsIn('people') + $this->rowsIn('sessions'));
        self::assertStringNotContainsString('stranger', $this->everything());
    }

    public function testReadOnlyChangesNothingAndStillShows(): void
    {
        $this->host->signIn('operator-example');
        $token  = $this->host->formToken();
        $before = $this->everything();
        $this->host->switches = new Switches(readOnly: true);

        self::assertSame(200, $this->host->get('/account')->status);
        self::assertSame(200, $this->host->get('/account/export.json')->status);
        self::assertStringNotContainsString('Delete your account', $this->host->get('/account')->body);
        $refused = $this->host->post('/account/delete', ['form' => $token, 'sure' => '1']);
        self::assertSame(503, $refused->status);
        self::assertStringContainsString('The website is read only at the moment.', $refused->body, 'The site left the refusal to the database.');
        self::assertSame(503, $this->host->post('/sign-in')->status);
        $message = $this->host->github->revoke('operator-example');
        self::assertSame(503, $this->host->post('/github/webhook', [], ['content-type' => 'application/json', 'x-github-event' => 'github_app_authorization', 'x-hub-signature-256' => $message['signature']], $message['body'])->status);
        self::assertSame($before, $this->everything());

        $this->expectException(DatabaseFailure::class);
        (new Database($this->host->config(), true))->change('DELETE FROM people');
    }

    public function testNoSignInSignsNobodyInAndNobodyIsSignedIn(): void
    {
        $this->host->signIn('operator-example');
        $late = $this->host->allow($this->host->startSignIn(), 'operator-example');
        $this->host->switches = new Switches(noSignIn: true);

        self::assertSame(503, $this->host->get('/sign-in')->status);
        self::assertSame(503, $this->host->post('/sign-in')->status);
        self::assertSame(503, $this->host->get($late)->status);
        self::assertSame('/sign-in', $this->host->get('/account')->headers['Location'] ?? '');
        self::assertStringNotContainsString('class="ps-bar"', $this->host->get('/')->body);

        $this->host->switches = new Switches();
        self::assertSame(200, $this->host->get('/account')->status, 'The session comes back with the switch.');
    }

    public function testTheSitesUserHasWhatItNeedsAndNoMore(): void
    {
        $database = new Database($this->host->config());

        self::assertSame(Schema::VERSION, Schema::version($database));
        self::assertSame([], Schema::needless($database));
    }

    /** @return iterable<string, array{string}> */
    public static function forbidden(): iterable
    {
        foreach (['CREATE TABLE more (a INT)', 'ALTER TABLE people ADD more INT', 'DROP TABLE sessions', 'TRUNCATE TABLE people', 'CREATE INDEX more ON people (login)', "SELECT 1 INTO OUTFILE '/tmp/x'", 'GRANT ALL ON *.* TO CURRENT_USER()', 'SELECT * FROM mysql.user'] as $statement) {
            yield $statement => [$statement];
        }
    }

    #[DataProvider('forbidden')]
    public function testTheSitesUserCanChangeNoTable(string $statement): void
    {
        $this->expectException(DatabaseFailure::class);
        $this->expectExceptionMessageMatches('/ error (?:1044|1045|1142|1227|1290)\.$/D');
        (new Database($this->host->config()))->change($statement);
    }

    public function testAValueThatDoesNotFitIsRefusedAndNeverNamed(): void
    {
        $this->expectExceptionObject(new DatabaseFailure('The database answered error 1406.', 1406));
        (new Database($this->host->config()))->change('INSERT INTO people (github_id, login, github_since, first_day, last_day) VALUES (1, ?, ?, ?, ?)', [str_repeat('very-long-', 20), '2026-01-01', '2026-01-01', '2026-01-01']);
    }

    public function testTheNightDeletesWhatIsKeptNoLonger(): void
    {
        $this->host->open = true;
        $this->host->signIn('stranger');
        $this->host->cookies = [];
        $this->host->signIn('operator-example');
        $this->host->startSignIn();
        $this->admin->exec("UPDATE people SET last_day = '2024-11-30' WHERE login = 'stranger'");
        $this->writeHost();

        self::assertSame(0, Nightly::run($this->tree, $this->host->now + Sessions::OPERATOR_SECONDS + 1));
        self::expectOutputRegex('/^Deleted 1 ended sessions, 1 unused accounts, and 0 old reports\. Bursts of ratings: 0\.\nBackup: presets-2026-12-02\.sql\.gz, [\d,]+ bytes\.\n$/');
        self::assertSame(['operator-example'], $this->column('SELECT login FROM people'));
        self::assertSame(0, $this->rowsIn('sessions') + $this->rowsIn('sign_ins') + $this->rowsIn('limits') + $this->rowsIn('limit_keys'));
    }
}
