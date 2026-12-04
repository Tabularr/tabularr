<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\ListenScopeProvisioner;
use PHPUnit\Framework\TestCase;

/**
 * The once-per-install decision of a Desktop Server's reach, before its first render.
 */
final class ListenScopeProvisionerTest extends TestCase
{
    /** @var array<string, mixed> */
    private const array UPGRADED = ['global_config' => ['server.port' => 7676]];

    public function testAFreshDesktopServerAnswersThisComputerWithNoMove(): void
    {
        $decision = (new ListenScopeProvisioner())->provision(self::UPGRADED, true, true, true);

        self::assertTrue($decision->changed);
        self::assertFalse($decision->movedToThisComputer);
        self::assertSame('this_computer', $this->listen($decision->document));
    }

    public function testAnUpgradeWhoseNetworkVisitorsSignInKeepsTheNetwork(): void
    {
        $decision = (new ListenScopeProvisioner())->provision(self::UPGRADED, false, true, true);

        self::assertTrue($decision->changed);
        self::assertFalse($decision->movedToThisComputer);
        self::assertSame('network', $this->listen($decision->document));
    }

    public function testAnUpgradeANetworkVisitorCouldUseUnsignedMovesToThisComputer(): void
    {
        $decision = (new ListenScopeProvisioner())->provision(self::UPGRADED, false, true, false);

        self::assertTrue($decision->changed);
        self::assertTrue($decision->movedToThisComputer);
        self::assertSame('this_computer', $this->listen($decision->document));
    }

    /** A stored value, a typo included, is a decision already made. */
    public function testAStoredValueIsNeverReplaced(): void
    {
        foreach (['network', 'this_computer', 'Netwrok'] as $stored) {
            $document = ['global_config' => ['server.listen' => $stored]];

            $decision = (new ListenScopeProvisioner())->provision($document, false, true, false);

            self::assertFalse($decision->changed, $stored);
            self::assertFalse($decision->movedToThisComputer, $stored);
            self::assertSame($document, $decision->document, $stored);
        }
    }

    public function testAnInstallThatIsNotADesktopServerIsLeftAlone(): void
    {
        $decision = (new ListenScopeProvisioner())->provision(self::UPGRADED, false, false, false);

        self::assertFalse($decision->changed);
        self::assertSame(self::UPGRADED, $decision->document);
    }

    /** @param array<string, mixed> $document */
    private function listen(array $document): mixed
    {
        $global = $document['global_config'] ?? null;
        self::assertIsArray($global);

        return $global['server.listen'] ?? null;
    }
}
