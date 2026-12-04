<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Config\Deployment\ListenScopeNotice;
use App\Core\Lifecycle\InstallShape;
use App\Web\Security\ListenScopeMovedHealthCheck;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The app's notice of a move to this computer, shown while the move stands.
 */
final class ListenScopeMovedHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ListenScopeNotice $notice;

    protected function setUp(): void
    {
        $this->notice = new ListenScopeNotice($this->createTemporaryDirectory('listen-moved') . '/' . ListenScopeNotice::FILE_NAME);
        putenv(InstallShape::ENV . '=desktop');
    }

    protected function tearDown(): void
    {
        putenv(InstallShape::ENV);
    }

    public function testNoMoveShowsNothing(): void
    {
        self::assertSame([], $this->check('this_computer')->issues());
    }

    /** The notice is dismissable once per move, and names where access is given back. */
    public function testAMoveShowsADismissableNoticeKeyedToItsTime(): void
    {
        self::assertTrue($this->notice->record(new DateTimeImmutable('2026-11-20T03:00:00+00:00'))->isSuccess());

        $issues = $this->check('this_computer')->issues();

        self::assertCount(1, $issues);
        self::assertSame(ListenScopeMovedHealthCheck::KEY, $issues[0]->key);
        self::assertTrue($issues[0]->dismissable);
        self::assertSame('2026-11-20T03:00:00+00:00', $issues[0]->fingerprint);
        self::assertStringContainsString('Reachable From to Any Device on the Network', $issues[0]->message);
    }

    public function testTheNoticeEndsOnceTheNetworkIsServedAgain(): void
    {
        self::assertTrue($this->notice->record(new DateTimeImmutable('2026-11-20T03:00:00+00:00'))->isSuccess());

        self::assertSame([], $this->check('network')->issues());
    }

    public function testAnInstallThatIsNotADesktopServerShowsNothing(): void
    {
        self::assertTrue($this->notice->record(new DateTimeImmutable('2026-11-20T03:00:00+00:00'))->isSuccess());
        putenv(InstallShape::ENV . '=service');

        self::assertSame([], $this->check('this_computer')->issues());
    }

    private function check(string $listen): ListenScopeMovedHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn($listen);

        return new ListenScopeMovedHealthCheck($config, $this->notice);
    }
}
