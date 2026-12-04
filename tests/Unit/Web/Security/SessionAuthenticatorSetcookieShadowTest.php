<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use PHPUnit\Framework\TestCase;

/**
 * The parent process does not get the `setcookie()` seam.
 *
 * {@see SessionAuthenticatorCookieTest} needs a namespaced `App\Web\Security\setcookie()` to see
 * what `extendSessionCookie()` writes. A file-scope declaration in that test file is not
 * isolated: PHPUnit includes every test file in the parent process to enumerate the cases
 * in it, so the shadow was created there too and stayed for the rest of the run. It broke
 * nothing. Under the CLI SAPI the real `setcookie()` is discarded anyway. A seam whose
 * scope is described wrongly is a seam nobody can reason about, so the declaration lives
 * in `tests/Support/Web/Security/session_authenticator_setcookie.php` and is required from
 * `setUp()`, which runs only in the children.
 *
 * `App\Web\Security\MercureSubscriberCookie` writes its cookie from a different namespace, so
 * it never resolved to this shadow and is unaffected by either arrangement.
 *
 * This case is not process-isolated: it is an assertion about the parent, and in a
 * child it would prove nothing.
 */
final class SessionAuthenticatorSetcookieShadowTest extends TestCase
{
    public function testTheCookieTestFileDoesNotDeclareTheSeamInTheParentProcess(): void
    {
        // A no-op when PHPUnit has already included it, which is the normal case in a full run;
        // an include when this file is run on its own. Either way the question below is asked
        // of a parent process that has loaded the cookie test file.
        require_once __DIR__ . '/SessionAuthenticatorCookieTest.php';

        self::assertTrue(
            class_exists(SessionAuthenticatorCookieTest::class, false),
            'the cookie test file was not loaded, so this case would prove nothing',
        );

        self::assertFalse(
            function_exists('App\Web\Security\setcookie'),
            'the seam leaked into the parent process — it belongs to the isolated children only',
        );
    }

    /** The seam itself still exists, in the one file that is allowed to declare it. */
    public function testTheSeamLivesInItsOwnSupportFile(): void
    {
        $seam = dirname(__DIR__, 3) . '/Support/Web/Security/session_authenticator_setcookie.php';

        self::assertFileExists($seam);
        self::assertStringContainsString(
            'function setcookie(',
            (string) file_get_contents($seam),
        );
    }
}
