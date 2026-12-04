<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Where the seam in `tests/Support/Web/Http/response_header_functions.php` records. */
final class SentHeaders
{
    /** @var list<string> */
    public static array $headers = [];

    /** @var list<int> */
    public static array $statusCodes = [];

    public static bool $alreadySent = false;

    public static function reset(): void
    {
        self::$headers = [];
        self::$statusCodes = [];
        self::$alreadySent = false;
    }
}

/**
 * `Response::send()`'s header guard. The two cases that need the recording seam.
 *
 * Kept apart from {@see ResponseSendTest}, which is the rest of `send()` and needs no seam at
 * all. The split is not tidiness: this class is process-isolated so the seam cannot outlive it,
 * and a fork per case is expensive enough to matter. Isolating all sixteen cases of the original
 * single file put `src/Web/{Models,Http,Runtime}`'s mutation run at a 1.4–2.8% timeout ratio,
 * and by the audit doc's trap 1 that makes every score in it unreadable, because Infection counts
 * a timed-out mutant as killed. Two isolated cases instead of sixteen brings it back to 0.0%.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ResponseHeaderGuardTest extends TestCase
{
    protected function setUp(): void
    {
        // Required HERE, not at file scope. PHPUnit's parent process includes every test file
        //   up front to enumerate its cases, so a declaration written beside this class would
        //   shadow header()/headers_sent()/http_response_code() for the whole run.
        //   `ResponseHeaderShadowTest` proves the parent stays clean.
        require_once dirname(__DIR__, 3) . '/Support/Web/Http/response_header_functions.php';

        SentHeaders::reset();
    }

    protected function tearDown(): void
    {
        SentHeaders::reset();
    }

    /**
     * Under the CLI SAPI the guard must refuse: no status line, no headers, body only.
     *
     * That is not a curiosity of the test environment. It is the branch that keeps a response
     * object usable from `bin/*` and from a test at all, and it is the ONLY answer this guard
     * gives here, because `PHP_SAPI` is fixed at compile time. Every way of getting the guard
     * wrong shows up as headers appearing in the recorder: `||` instead of `&&` writes them
     * (false-or-true), and so does negating either operand or the pair.
     */
    public function testSendWritesNoHeadersUnderTheCliSapiButStillWritesTheBody(): void
    {
        ob_start();
        (new Response('<p>hi</p>', 201, ['Content-Type' => 'text/html', 'X-Trace' => 'abc']))->send();
        $body = (string) ob_get_clean();

        self::assertSame([], SentHeaders::$statusCodes, 'The CLI SAPI discards headers; send() must not write any.');
        self::assertSame([], SentHeaders::$headers);
        self::assertSame('<p>hi</p>', $body);
    }

    /**
     * The other operand of the guard, driven to its other value. Once the headers are out,
     * writing them again is a PHP warning that changes nothing. But the body must still be
     * delivered, or a response that raced an earlier `echo` arrives empty. Both operands now say
     * "do not write", and the pair still must not.
     */
    public function testSendSkipsTheHeadersOnceTheyAreAlreadyOutButStillSendsTheBody(): void
    {
        SentHeaders::$alreadySent = true;

        ob_start();
        (new Response('late', 500, ['X-Trace' => 'abc']))->send();
        $body = (string) ob_get_clean();

        self::assertSame([], SentHeaders::$statusCodes);
        self::assertSame([], SentHeaders::$headers);
        self::assertSame('late', $body);
    }
}
