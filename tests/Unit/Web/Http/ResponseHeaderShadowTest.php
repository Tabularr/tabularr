<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use PHPUnit\Framework\TestCase;

/**
 * The parent process does NOT get the `header()` seam.
 *
 * {@see ResponseHeaderGuardTest} needs namespaced `App\Web\Http\header()`,
 * `http_response_code()` and `headers_sent()` to see what `Response::send()` does and does not
 * write. Those three must exist only inside that class's isolated children: `Response::send()` is
 * called by two other test files in this directory and, through `WebKernel`, by several more, and
 * a shadow that lived in the parent would sit under all of them for the rest of the run. It would
 * break nothing. Under the CLI SAPI the real three are a no-op, false, and unreachable. But a
 * seam whose scope is described wrongly is a seam nobody can reason about. Same reasoning, and
 * the same file layout, as `SessionAuthenticatorSetcookieShadowTest`, which is where the trap was
 * measured.
 *
 * This case is deliberately NOT process-isolated: it is an assertion about the parent, and in a
 * child it would prove nothing.
 */
final class ResponseHeaderShadowTest extends TestCase
{
    public function testTheGuardTestFileDoesNotDeclareTheSeamInTheParentProcess(): void
    {
        // A no-op when PHPUnit has already included it, which is the normal case in a full run;
        // an include when this file is run on its own. Either way the question below is asked of
        // a parent process that HAS loaded the guard test file.
        require_once __DIR__ . '/ResponseHeaderGuardTest.php';

        self::assertTrue(
            class_exists(ResponseHeaderGuardTest::class, false),
            'the guard test file was not loaded, so this case would prove nothing',
        );

        foreach (['header', 'http_response_code', 'headers_sent'] as $name) {
            self::assertFalse(
                function_exists('App\Web\Http\\' . $name),
                "the {$name}() seam leaked into the parent process — it belongs to the isolated children only",
            );
        }
    }

    /** The seam itself still exists, in the one file that is allowed to declare it. */
    public function testTheSeamLivesInItsOwnSupportFile(): void
    {
        $seam = dirname(__DIR__, 3) . '/Support/Web/Http/response_header_functions.php';

        self::assertFileExists($seam);

        $source = (string) file_get_contents($seam);
        foreach (['function header(', 'function http_response_code(', 'function headers_sent('] as $declaration) {
            self::assertStringContainsString($declaration, $source);
        }
    }
}
