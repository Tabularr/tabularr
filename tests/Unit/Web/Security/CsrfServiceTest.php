<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The token lives in the session, so these run against a real one.
 *
 * Setting `$_SESSION` without starting a session used to be enough, and it was enough for
 * the wrong reason: `$_SESSION` is an ordinary array until `session_start()`, so the
 * service wrote a token into something no later request could read back. A path served
 * without a session now gets `''` instead, which is the first case below, and every case
 * after it needs somewhere real to keep a token.
 *
 * A separate process per test, because the session is process-wide and would otherwise
 * outlive this class.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CsrfServiceTest extends TestCase
{
    private CsrfService $csrfService;

    protected function setUp(): void
    {
        $this->csrfService = new CsrfService();
        session_start();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * A path answered without a session gets no token rather than one nothing can match.
     *
     * `/api/health`, `/migration-status` and `/api/v1/*` start no session at all, and
     * `WebRuntimeBootstrapper::beginRequest()` calls this on every request regardless.
     */
    public function testNoSessionMeansNoToken(): void
    {
        session_destroy();

        self::assertSame('', $this->csrfService->ensureSessionToken());
    }

    // ensureSessionToken()

    public function testEnsureSessionTokenGeneratesWhenNotSet(): void
    {
        unset($_SESSION['_csrf_token']);
        $token = $this->csrfService->ensureSessionToken();

        self::assertNotEmpty($token);
        /** @phpstan-ignore staticMethod.alreadyNarrowedType */
        self::assertIsString($token);
        self::assertSame(64, strlen($token)); // 32 bytes to 64 hex chars
        self::assertSame($token, $_SESSION['_csrf_token']);
    }

    public function testEnsureSessionTokenReturnsExistingToken(): void
    {
        $_SESSION['_csrf_token'] = 'abc123def456';
        $token = $this->csrfService->ensureSessionToken();

        self::assertSame('abc123def456', $token);
    }

    public function testEnsureSessionTokenRegeneratesWhenEmpty(): void
    {
        $_SESSION['_csrf_token'] = '';
        $token = $this->csrfService->ensureSessionToken();

        self::assertNotEmpty($token);
        self::assertNotSame('', $token);
    }

    /**
     * A closed session still hands back the token it holds, which is what every page needs.
     *
     * `WebKernel::releaseSessionLockForSafeMethod()` calls `session_write_close()` on every
     * GET before the router runs, so each controller renders its page with the session
     * closed and asks for the token there. Refusing to answer emptied the `csrf-token` meta
     * and every `_csrf` field in the app, and the kernel guard then refused every POST,
     * sign-in included.
     */
    public function testEnsureSessionTokenReturnsTheTokenAfterTheSessionIsClosed(): void
    {
        $minted = $this->csrfService->ensureSessionToken();
        session_write_close();

        self::assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'the session has to be closed for this to test anything');
        self::assertSame($minted, $this->csrfService->ensureSessionToken());
    }

    /**
     * Minting still needs the session, so a closed one with nothing in it answers `''`.
     *
     * A token written into `$_SESSION` while it is a plain array is discarded at the end of
     * the request, and no later request could match it.
     */
    public function testEnsureSessionTokenMintsNothingIntoAClosedSession(): void
    {
        session_write_close();
        $_SESSION = [];

        self::assertSame('', $this->csrfService->ensureSessionToken());
    }

    /**
     * The token a GET renders is one the POST after it can spend.
     *
     * This is the round trip the app is, and the one a test per method cannot see: the two
     * halves each looked right while the pair was broken. The GET renders its page after
     * `WebKernel::releaseSessionLockForSafeMethod()` has closed the session, the POST
     * arrives on a reopened one, and {@see CsrfGuard} compares what the page carried
     * against what the session kept. A page rendering `''` refused every POST in the app,
     * sign-in included, with both halves of the pair still passing their own tests.
     */
    public function testTheTokenAGetRendersIsAcceptedByThePostAfterIt(): void
    {
        $sessionId = session_id();
        self::assertIsString($sessionId);
        $this->csrfService->ensureSessionToken();

        // The GET: the kernel closes the session, then the controller renders the page.
        session_write_close();
        $rendered = $this->csrfService->ensureSessionToken();

        self::assertNotSame('', $rendered, 'the page would carry an empty token');

        // The POST: a new request on the same session, checked against what it carried.
        session_id($sessionId);
        session_start();

        $request = self::createStub(Request::class);
        $request->method('getHeader')->willReturn($rendered);

        self::assertTrue($this->csrfService->validateRequest($request));
    }

    // validateRequest()

    public function testValidateRequestReturnsFalseWhenNoSessionToken(): void
    {
        unset($_SESSION['_csrf_token']);
        $request = self::createStub(Request::class);

        self::assertFalse($this->csrfService->validateRequest($request));
    }

    public function testValidateRequestReturnsFalseWhenSessionTokenEmpty(): void
    {
        $_SESSION['_csrf_token'] = '';
        $request = self::createStub(Request::class);

        self::assertFalse($this->csrfService->validateRequest($request));
    }

    public function testValidateRequestReturnsFalseWhenNoTokenProvided(): void
    {
        $_SESSION['_csrf_token'] = 'valid-token';
        $request = self::createStub(Request::class);
        $request->method('getHeader')->willReturn('');
        $request->method('getStringInput')->willReturn('');

        self::assertFalse($this->csrfService->validateRequest($request));
    }

    public function testValidateRequestAcceptsTokenFromHeader(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $request = $this->createMock(Request::class);
        $request->expects($this->atLeastOnce())->method('getHeader')
            ->with('X-CSRF-Token', '')
            ->willReturn($token);

        self::assertTrue($this->csrfService->validateRequest($request));
    }

    public function testValidateRequestAcceptsTokenFromInput(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $request = $this->createMock(Request::class);
        $request->method('getHeader')->willReturn('');
        $request->expects($this->atLeastOnce())->method('getStringInput')
            ->with('_csrf', '')
            ->willReturn($token);

        self::assertTrue($this->csrfService->validateRequest($request));
    }

    public function testValidateRequestReturnsFalseForMismatchedToken(): void
    {
        $_SESSION['_csrf_token'] = 'correct-token';
        $request = $this->createMock(Request::class);
        $request->expects($this->atLeastOnce())->method('getHeader')
            ->with('X-CSRF-Token', '')
            ->willReturn('wrong-token');

        self::assertFalse($this->csrfService->validateRequest($request));
    }

    public function testValidateRequestHeaderTakesPrecedenceOverInput(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $request = $this->createMock(Request::class);
        $request->expects($this->atLeastOnce())->method('getHeader')
            ->with('X-CSRF-Token', '')
            ->willReturn($token);
        // Input is never checked because header is present
        $request->expects($this->never())->method('getStringInput');

        self::assertTrue($this->csrfService->validateRequest($request));
    }

    // rotate(). Privilege elevation

    /**
     * The token a browser holds before signing in was issued to an anonymous visitor,
     * and may have been planted. It must not survive the elevation, so rotate() is
     * unconditional where ensureSessionToken() is create-if-missing.
     */
    public function testRotateAlwaysReplacesAnExistingToken(): void
    {
        $_SESSION['_csrf_token'] = 'pre-login-token';

        $rotated = $this->csrfService->rotate();

        self::assertNotSame('pre-login-token', $rotated);
        self::assertSame($rotated, $_SESSION['_csrf_token']);
        self::assertSame(64, strlen($rotated), 'Expected 32 random bytes as hex.');
    }

    public function testRotateMintsATokenWhenNoneExists(): void
    {
        unset($_SESSION['_csrf_token']);

        $rotated = $this->csrfService->rotate();

        self::assertNotSame('', $rotated);
        // Read back through the service rather than poking $_SESSION directly: it is
        // the same assertion, and it does not depend on the storage key's shape.
        self::assertSame($rotated, $this->csrfService->ensureSessionToken());
    }

    public function testConsecutiveRotationsDiffer(): void
    {
        self::assertNotSame($this->csrfService->rotate(), $this->csrfService->rotate());
    }

    /** The contrast that makes rotate() necessary: ensureSessionToken() preserves. */
    public function testEnsureSessionTokenStillDoesNotRotate(): void
    {
        $_SESSION['_csrf_token'] = 'existing-token';

        self::assertSame('existing-token', $this->csrfService->ensureSessionToken());
    }

    /** A rotated token must validate immediately. The login response uses it. */
    public function testARotatedTokenValidates(): void
    {
        $rotated = $this->csrfService->rotate();

        $request = $this->createMock(Request::class);
        $request->expects($this->atLeastOnce())->method('getHeader')->with('X-CSRF-Token', '')->willReturn($rotated);

        self::assertTrue($this->csrfService->validateRequest($request));
    }
    /**
     * Tokens arrive padded. From a proxy that rewrites headers, and from a form field
     * whose template put the value on its own line. `hash_equals()` is length-sensitive,
     * so one stray space is a failed POST with a 403 and no explanation.
     *
     * Kills `CsrfService.php:44:UnwrapTrim` (header) and `:46:UnwrapTrim` (form field).
     */
    public function testAPaddedTokenValidatesFromEitherTheHeaderOrTheFormField(): void
    {
        $token = $this->csrfService->ensureSessionToken();

        $viaHeader = $this->createMock(Request::class);
        $viaHeader->expects($this->atLeastOnce())->method('getHeader')->with('X-CSRF-Token', '')->willReturn('  ' . $token . "
");
        self::assertTrue($this->csrfService->validateRequest($viaHeader), 'padded header token');

        $viaField = $this->createMock(Request::class);
        $viaField->expects($this->atLeastOnce())->method('getHeader')->with('X-CSRF-Token', '')->willReturn('');
        $viaField->expects($this->atLeastOnce())->method('getStringInput')->with('_csrf', '')->willReturn("	" . $token . ' ');
        self::assertTrue($this->csrfService->validateRequest($viaField), 'padded form field');
    }

}
