<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security {

    use App\Auth\User;
    use App\Auth\UserRepository;
    use App\Core\Logging\LoggerInterface;
    use App\Core\Utils\ResultHandler;
    use App\Web\Security\SessionAuthenticator;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * Where the namespaced `setcookie()` in
     * `tests/Support/Web/Security/session_authenticator_setcookie.php` puts what it was
     * asked to write.
     */
    final class RecordedCookies
    {
        /** @var list<array{name: string, value: string, options: array<string, mixed>}> */
        public static array $calls = [];
    }

    /**
     * "Remember me" re-issues the session cookie with a lifetime. The half of
     * {@see SessionAuthenticator::establish()} that needs a REAL session to observe.
     *
     * PHP reads the session cookie's parameters at `session_start()`, which on this app
     * happens in `WebKernel` before the container exists and long before anyone has proved
     * who they are. Re-issuing after a successful sign-in is the only moment both facts are
     * known, so this method is the entire implementation of "keep me signed in": without
     * it the browser gets a session cookie that dies when the browser does, and the
     * server-side deadline `authenticate()` enforces is never reached because the cookie
     * is gone first.
     *
     * Nothing in `SessionAuthenticatorTest` could see any of that. Its cases run without a
     * session, so `session_status()` is `PHP_SESSION_NONE` and the guard here returns on
     * every one of them. The method's whole body was unexecuted, and seven mutants sat in
     * it: the call deleted, the guard inverted five ways, and the early `return` removed.
     *
     * Separate processes, and a real `session_start()` in each: a started session cannot be
     * unstarted, and its cookie params are process-global.
     *
     * Named `SessionAuthenticator*Test` deliberately: `tools/mutate.php` resolves a file
     * target's initial test scope by globbing that prefix, so a name this glob misses would
     * leave these cases out of the coverage the mutation run reads and every mutant below
     * would report as escaped again.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class SessionAuthenticatorCookieTest extends TestCase
    {
        private const int REMEMBER_DAYS = 30;

        protected function setUp(): void
        {
            // Required HERE, not at file scope. PHPUnit's parent process includes every test
            //   file up front to enumerate its cases, so a `function App\Web\Security\setcookie()`
            //   written beside this class would exist in the parent for the whole run. The
            //   docblock that claimed otherwise was simply wrong. `setUp()` runs only in the
            //   isolated children this class declares, so the shadow lives exactly as long as
            //   the cases that need it. `SessionAuthenticatorSetcookieShadowTest` proves the
            //   parent stays clean. `MercureSubscriberCookie` is in another namespace and was
            //   never in reach of this seam either way.
            require_once dirname(__DIR__, 3) . '/Support/Web/Security/session_authenticator_setcookie.php';

            $_SESSION = [];
            RecordedCookies::$calls = [];
            // Never the machine's configured save path: a unit test must not write into
            // whatever directory this host happens to keep real sessions in.
            session_save_path(sys_get_temp_dir());
        }

        private function authenticator(): SessionAuthenticator
        {
            return new SessionAuthenticator(
                self::createStub(UserRepository::class),
                self::createStub(ResultHandler::class),
                self::createStub(LoggerInterface::class),
            );
        }

        private function owner(): User
        {
            return new User(7, 'owner', 'hash', 3, null, '', '');
        }

        /**
         * With a live session and nothing sent yet, the cookie is re-issued with the
         * remembered lifetime.
         *
         * Kills `SessionAuthenticator:124:MethodCallRemoval` (the call itself),
         * `:138:NotIdentical` (`!==` to `===`, which makes an ACTIVE session the one state
         * that refuses), `:138:LogicalOrNegation`, `:138:LogicalOrAllSubExprNegation` and
         * `:138:LogicalOrSingleSubExprNegation`. Every one of which turns the guard's
         * verdict around on exactly this state and leaves "remember me" doing nothing.
         *
         * The session name is deliberately NOT the default. `session_name() ?: 'PHPSESSID'`
         * reads as a fallback and is really a tautology on a default install. The two
         * strings are the same one. So a mutant that returns the literal instead of the
         * configured name is invisible until the name is configured. It would re-issue the
         * cookie under a name the browser is not holding: the real session cookie keeps its
         * original lifetime and "remember me" silently does nothing, while a second,
         * long-lived `PHPSESSID` accumulates beside it. Kills `:146:Ternary`.
         */
        public function testARememberedSignInReissuesTheSessionCookieWithALifetime(): void
        {
            session_name('TABULARRSESSID');
            self::assertTrue(@session_start(), 'this case needs a real session');
            self::assertFalse(headers_sent(), 'this case needs headers not yet sent');

            $this->authenticator()->establish($this->owner(), self::REMEMBER_DAYS);

            self::assertCount(1, RecordedCookies::$calls, 'the session cookie must be re-issued exactly once');
            $cookie = RecordedCookies::$calls[0];

            self::assertSame('TABULARRSESSID', $cookie['name'], 'the cookie carries the CONFIGURED name');
            self::assertSame(session_name(), $cookie['name']);
            self::assertSame(session_id(), $cookie['value'], 'the cookie must carry the id the session actually has');
            self::assertNotSame('', $cookie['value']);

            // The cookie's lifetime and the server-side deadline are one decision, so they
            // are asserted against each other rather than against a second copy of the sum.
            self::assertArrayHasKey('_auth_expires_at', $_SESSION);
            self::assertEqualsWithDelta(
                $_SESSION['_auth_expires_at'],
                $cookie['options']['expires'],
                2.0,
                'the cookie must expire when the session deadline does, not before or after',
            );
            self::assertGreaterThan(time() + (self::REMEMBER_DAYS - 1) * 86400, $cookie['options']['expires']);
        }

        /**
         * Signing in mints a NEW session id, and the re-issued cookie carries that one.
         *
         * Session fixation: an attacker who can plant a session id in the victim's browser
         * A link carrying one, or a cookie written from any other service on this
         * hostname, since cookies are scoped by host and never by port. Holds a live
         * authenticated session the moment the victim signs in, because it is the same id
         * they planted. Regenerating on sign-in is the whole defense, and nothing else in
         * the app does it.
         *
         * Reachable only with a real session, which is why it had no test: the regenerate
         * sits behind `session_status() === PHP_SESSION_ACTIVE`, and every existing case in
         * `SessionAuthenticatorTest` runs with no session at all.
         * Kills `SessionAuthenticator:111:FunctionCallRemoval`.
         */
        public function testSigningInReplacesThePreLoginSessionId(): void
        {
            self::assertTrue(@session_start(), 'this case needs a real session');
            $planted = session_id();
            self::assertNotSame('', $planted);

            $this->authenticator()->establish($this->owner(), self::REMEMBER_DAYS);

            self::assertNotSame($planted, session_id(), 'a pre-login id must not survive the sign-in');
            self::assertCount(1, RecordedCookies::$calls);
            self::assertSame(
                session_id(),
                RecordedCookies::$calls[0]['value'],
                'the re-issued cookie must carry the NEW id, not the one it replaced',
            );
        }

        /**
         * The attributes come from the params the session was started with. Only the
         * lifetime changes.
         *
         * Re-deriving `secure`/`samesite`/`path` here would be a second home for the cookie
         * policy `WebKernel::applySessionCookiePolicy()` owns, and the two would drift: a
         * re-issued cookie that loses `Secure` behind TLS, or lands on a different `path`,
         * is a *new* cookie beside the real one rather than a replacement for it.
         * `httponly` is the exception, pinned `true` rather than reused: this app shares a
         * cookie jar with every other service on the same hostname (cookies are scoped by
         * host and never by port), so a session id readable from `document.cookie` is
         * readable from Sonarr's tab too.
         */
        public function testTheReissuedCookieKeepsTheSessionsOwnAttributes(): void
        {
            self::assertTrue(@session_start(), 'this case needs a real session');
            $params = session_get_cookie_params();

            $this->authenticator()->establish($this->owner(), self::REMEMBER_DAYS);

            self::assertCount(1, RecordedCookies::$calls);
            $options = RecordedCookies::$calls[0]['options'];

            self::assertSame($params['path'], $options['path']);
            self::assertSame($params['domain'], $options['domain']);
            self::assertSame($params['secure'], $options['secure']);
            self::assertSame($params['samesite'], $options['samesite']);
            self::assertTrue($options['httponly'], 'the session id must never be readable from script');
        }

        /**
         * Without a session there is nothing to extend, and no cookie is written.
         *
         * This is the live shape of the guard, not a hypothetical: `establish()` is also
         * reached on a request that never started a session, and writing a `PHPSESSID`
         * cookie with an EMPTY value there would hand the browser a cookie that overwrites
         * a real session id it may already hold. Signing the user out on the request that
         * was meant to sign them in.
         *
         * Kills `SessionAuthenticator:138:LogicalOr` (`||` to `&&`, which is identical to the
         * original in every state except this one) and `:139:ReturnRemoval` (the guard
         * decides nothing and the body always runs).
         */
        public function testNoCookieIsWrittenWhenThereIsNoSessionToExtend(): void
        {
            self::assertSame(PHP_SESSION_NONE, session_status(), 'this case needs NO session');

            $this->authenticator()->establish($this->owner(), self::REMEMBER_DAYS);

            self::assertSame([], RecordedCookies::$calls, 'nothing to extend means nothing to write');
        }

        /** A sign-in that was not "remember me" leaves the cookie session-scoped. */
        public function testAnUnrememberedSignInDoesNotReissueTheCookie(): void
        {
            self::assertTrue(@session_start(), 'this case needs a real session');

            $this->authenticator()->establish($this->owner(), 0);

            self::assertSame([], RecordedCookies::$calls);
            self::assertArrayNotHasKey('_auth_expires_at', $_SESSION, 'no deadline without remember-me');
        }
    }
}
