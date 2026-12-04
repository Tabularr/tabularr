<?php

declare(strict_types=1);

namespace App\Web\Http;

/**
 * Declares `header()`, `http_response_code()` and `headers_sent()` in the `App\Web\Http`
 * namespace, so {@see \App\Web\Http\Response} records its headers instead of writing them.
 *
 * PHP resolves an unqualified call to an internal function against the calling file's namespace
 * first, so these three intercept `App\Web\Http\Response::send()` and nothing else in the app.
 * Every other caller of `header()` in this codebase sits in a different namespace.
 *
 * The declarations live in their own file, outside any test class's file. PHPUnit includes every
 * test file up front to enumerate its cases, so a declaration at the file scope of a test file is
 * loaded by the parent process too and would shadow these three for the rest of the run.
 * `tests/Support/Web/Security/session_authenticator_setcookie.php` records the same reason.
 * Nothing requires this file except {@see \Tests\Unit\Web\Http\ResponseHeaderGuardTest}'s
 * `setUp()`, which runs only inside that class's isolated child processes.
 * `ResponseHeaderShadowTest` asserts the parent never gets it.
 *
 * A sent header has no other observer under the CLI SAPI. The `cli` header handler discards
 * everything, `headers_list()` is always `[]`, and `xdebug_get_headers()` returns nothing under
 * PHPUnit even though it captures headers in a plain `php` script. What the recorder buys is the
 * ability to assert that nothing is written. `PHP_SAPI` is fixed at compile time, so `send()`'s
 * `PHP_SAPI !== 'cli'` is always false here and the header block never runs, which without a
 * recorder is an assumption rather than a fact.
 *
 * The recorder they write into is declared in the test file, which PHPUnit has already loaded in
 * the child by the time `setUp()` requires this one.
 */
function header(string $header, bool $replace = true, int $responseCode = 0): void
{
    \Tests\Unit\Web\Http\SentHeaders::$headers[] = $header;
}

function http_response_code(int|bool $code = false): bool
{
    \Tests\Unit\Web\Http\SentHeaders::$statusCodes[] = (int) $code;

    return true;
}

function headers_sent(?string &$file = null, ?int &$line = null): bool
{
    return \Tests\Unit\Web\Http\SentHeaders::$alreadySent;
}
