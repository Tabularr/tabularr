<?php

declare(strict_types=1);

namespace App\Web\Security;

/**
 * Declares `setcookie()` in the `App\Web\Security` namespace, so
 * {@see \App\Web\Security\SessionAuthenticator} records a cookie instead of writing it and
 * `extendSessionCookie()` becomes observable.
 *
 * PHP resolves an unqualified call to an internal function against the calling file's namespace
 * first, so this declaration intercepts `App\Web\Security\SessionAuthenticator`'s call and
 * nothing else in the app. `App\Web\Security\MercureSubscriberCookie` is in another
 * namespace and is not affected by this file.
 *
 * The declaration lives in its own file, outside any test class's file. PHPUnit includes every
 * test file up front to enumerate its cases, so a declaration at the file scope of a test file is
 * loaded by the parent process too and would shadow `setcookie()` for the rest of the run.
 * Nothing requires this file except {@see \Tests\Unit\Web\Security\SessionAuthenticatorCookieTest}'s
 * `setUp()`, which runs only inside that class's isolated child processes.
 * `SessionAuthenticatorSetcookieShadowTest` asserts the parent never gets it.
 *
 * A re-issued cookie has no other observer under the CLI SAPI. The `cli` header handler discards
 * everything, `headers_list()` is always `[]`, and PHPUnit's process isolation runs its children
 * with `xdebug.mode` empty, so `xdebug_get_headers()` returns nothing here even though it
 * captures the cookie in a plain `php` script.
 *
 * The recorder it writes into is declared in the test file, which PHPUnit has already loaded in
 * the child by the time `setUp()` requires this one.
 *
 * @param array<string, mixed>|int $expiresOrOptions
 */
function setcookie(string $name, string $value = '', array|int $expiresOrOptions = 0): bool
{
    \Tests\Unit\Web\Security\RecordedCookies::$calls[] = [
        'name'    => $name,
        'value'   => $value,
        'options' => is_array($expiresOrOptions) ? $expiresOrOptions : ['expires' => $expiresOrOptions],
    ];

    return true;
}
