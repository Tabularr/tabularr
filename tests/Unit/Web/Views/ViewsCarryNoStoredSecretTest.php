<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Web\ViewSecretScanner;

/**
 * No server-rendered view prints a stored credential.
 *
 * The connections page used to write every connection's API key into a `data-conn-api-key`
 * attribute so the edit dialog could prefill the field, and the Security page wrote every
 * bearer token into a `data-secret` attribute so the Show button had something to show.
 * Both were escaped, both looked correct, and both put a credential in the page source
 * where anything running on that page could read the whole set at once.
 *
 * The keys are gone: the card says only whether a key exists, and blank on save means keep.
 * The tokens are fetched one at a time from `/ui/settings/api-tokens/{id}/reveal` when the
 * owner presses Show or Copy. This is what stops the next one arriving, because the mistake
 * is not an oversight anyone would repeat knowingly: it is what prefilling a form looks
 * like.
 *
 * {@see ViewSecretScannerTest} is the other half, proving the checker still reports.
 */
#[ReadsFolders('src/Web/Views')]
final class ViewsCarryNoStoredSecretTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /**
     * Fix a failure by not sending the value: render a flag saying the secret exists, or an
     * endpoint that returns one on request. Adding the name to
     * {@see ViewSecretScanner::ALLOWED} is for a name that is not a credential, and the
     * reason has to say why.
     */
    public function testNoViewPrintsAStoredSecret(): void
    {
        $findings = ViewSecretScanner::scan(self::VIEWS_DIR);

        $lines = array_map(
            static fn(array $f): string => $f['file'] . ':' . $f['line'] . ' [' . $f['name'] . '] ' . $f['expression'],
            $findings,
        );

        self::assertSame([], $lines, "A view prints a value named after a stored credential:\n" . implode("\n", $lines));
    }
}
