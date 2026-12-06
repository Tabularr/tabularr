<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Security\SignInWithoutAccount;
use App\Web\Services\NoAccountPage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The page every browser gets while sign-in is on and no account exists gives the steps itself.
 */
final class NoAccountPageTest extends TestCase
{
    public function testGivesTheStepsAndTheGuideRatherThanPointingAtTheLog(): void
    {
        $response = (new NoAccountPage(new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views')))->response('n0nce');
        $html = $response->getBody();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        self::assertStringContainsString('Nobody Can Sign In', $html);
        self::assertStringContainsString('What to Do', $html);
        self::assertStringContainsString('set <code>security_authentication_method</code> to <code>none</code>.', $html);
        self::assertStringContainsString('Restart Tabularr', $html);
        self::assertStringContainsString('href="/settings/security"', $html);
        self::assertStringContainsString('href="' . SignInWithoutAccount::GUIDE_URL . '"', $html);
        self::assertStringContainsString('nonce="n0nce"', $html);
        self::assertStringNotContainsString('The log on the server', $html);
        self::assertStringNotContainsString(SignInWithoutAccount::SECURITY_PAGE, $html);
    }
}
